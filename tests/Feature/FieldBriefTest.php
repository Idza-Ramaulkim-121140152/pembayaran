<?php

namespace Tests\Feature;

use App\Models\Complaint;
use App\Models\Customer;
use App\Models\MasterWilayahDesa;
use App\Models\MasterWilayahKecamatan;
use App\Models\Odp;
use App\Models\OdpHealthSnapshot;
use App\Models\User;
use App\Services\AiWaCopilotService;
use App\Services\FieldBriefService;
use App\Services\FieldWeatherService;
use App\Services\MikroTikService;
use App\Services\OdpIncidentEngineService;
use App\Services\OpenRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FieldBriefTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function point(): Odp
    {
        $kec = MasterWilayahKecamatan::create(['name' => 'Kalianda', 'code' => 'KAL']);
        $desa = MasterWilayahDesa::create(['name' => 'Tamanagung', 'code' => 'TAM', 'kecamatan_id' => $kec->id]);

        return Odp::create(['nama' => 'ODP-TEST-1', 'latitude' => -5.63, 'longitude' => 105.56,
            'desa_id' => $desa->id, 'kecamatan_id' => $kec->id, 'rasio_distribusi' => '1:8', 'total_ports' => 8]);
    }

    public function test_weather_uses_map_coverage_and_only_public_village_code(): void
    {
        $this->point();
        Customer::create(['name' => 'Test', 'phone' => '080123456', 'latitude' => -5.62, 'longitude' => 105.55]);
        $url = 'https://www.bmkg.go.id/publik/cuaca/18.01.06.2027';
        Http::fake([$url => Http::response([
            'lokasi' => ['adm4' => '18.01.06.2027'],
            'data' => [['cuaca' => [[
                ['utc_datetime' => now('UTC')->addHours(2)->toDateTimeString(), 'weather_desc' => 'Hujan Petir'],
                ['utc_datetime' => now('UTC')->addHours(15)->toDateTimeString(), 'weather_desc' => 'Cerah'],
            ]]]],
        ])]);
        $this->artisan('noc:weather')->assertSuccessful();
        $service = app(FieldWeatherService::class);
        $this->assertSame(0, $service->refresh());
        $forecast = $service->outlook();
        $this->assertSame(1, $forecast['unmatched']);
        $this->assertSame('Taman Agung', $forecast['areas'][0]['village']);
        $this->assertCount(1, $forecast['areas'][0]['forecast']);
        $this->assertTrue($forecast['areas'][0]['forecast'][0]['attention']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === $url);
        $this->travel(4)->hours();
        $this->assertSame('Cerah', $service->outlook()['areas'][0]['forecast'][0]['description']);
        $this->travel(12)->hours();
        $this->assertEmpty($service->outlook()['areas'][0]['forecast']);
    }

    public function test_map_keeps_unmatched_gps_and_excludes_private_fields_and_invalid_coordinates(): void
    {
        $odp = $this->point();
        Customer::create(['name' => 'Rumah A', 'phone' => '08123456789', 'pppoe_username' => 'private-user',
            'is_active' => true, 'latitude' => -5.61, 'longitude' => 105.55, 'odp_id' => $odp->id]);
        Customer::create(['name' => 'Invalid', 'phone' => '08123456780', 'latitude' => 0, 'longitude' => 0]);
        $this->assertArrayNotHasKey('points', app(FieldBriefService::class)->summary()['weather']);
        cache()->put('field:active_sessions', ['private-user' => true], 900);
        $response = $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]))
            ->getJson('/api/monitoring/field-brief')->assertOk()->assertJsonCount(2, 'weather.points')
            ->assertJsonPath('weather.points.0.code', '18.01.06.2027')
            ->assertJsonPath('weather.points.1.code', null)
            ->assertJsonPath('weather.points.1.odp_id', $odp->id)
            ->assertJsonPath('weather.points.1.online', true)
            ->assertJsonPath('weather.unmatched', 1)
            ->assertDontSee('private-user')->assertDontSee('08123456789');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        cache()->put('field:pppoe_warning', 'Router tidak terbaca', 60);
        $this->assertNull(app(FieldWeatherService::class)->coverage(true)['points'][1]['online']);
    }

    public function test_weather_failure_is_not_a_clear_forecast_and_is_rate_limited(): void
    {
        $this->point();
        Http::fake(['*' => Http::response([], 503)]);
        $weather = app(FieldWeatherService::class);
        $this->assertSame(1, $weather->refresh());
        $this->assertSame(0, $weather->refresh());
        $this->assertEmpty($weather->outlook()['areas'][0]['forecast']);
        Http::assertSentCount(1);
    }

    public function test_web_and_staff_brief_include_priorities_without_personal_data_or_network_changes(): void
    {
        $point = $this->point();
        OdpHealthSnapshot::create(['odp_id' => $point->id, 'customer_count' => 8, 'offline_count' => 6,
            'online_count' => 2, 'offline_ratio' => 75, 'checked_at' => now()]);
        $customer = Customer::create(['name' => 'Private Name', 'phone' => '080000000', 'odp_id' => $point->id]);
        Complaint::create(['customer_id' => $customer->id, 'subject' => 'Internet lambat', 'message' => 'Data privat',
            'category' => 'gangguan', 'status' => 'pending', 'priority' => 'medium', 'sla_first_response_due_at' => now()->subHour()]);
        $this->getJson('/api/monitoring/field-brief')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]))
            ->getJson('/api/monitoring/field-brief')->assertOk()
            ->assertJsonPath('priorities.0.odp_id', $point->id)->assertJsonPath('tickets.late', 1)->assertJsonPath('priorities.0.reports', 1)
            ->assertJsonPath('priorities.0.offline', 6)->assertDontSee('Private Name');
        $ai = $this->mock(OpenRouterService::class);
        $ai->shouldReceive('isConfigured')->andReturn(true);
        $ai->shouldReceive('chatJson')->once()->withArgs(fn ($prompt) =>
            !preg_match('/Private Name|Data privat|ODP-TEST|080000000|Kalianda/', $prompt)
        )->andReturn(['ok' => true, 'data' => ['advice' => 'Verifikasi alarm OLT.']]);
        $this->artisan('noc:field-brief')->assertSuccessful();
        $this->artisan('noc:field-brief')->assertSuccessful();
        $bot = app(AiWaCopilotService::class);
        $result = $bot->handleMessage('', '/ai prioritas', ['role' => User::ROLE_TEKNISI], false);
        $this->assertStringContainsString('Verifikasi alarm OLT.', $result['reply_text']);
        $this->assertSame('forbidden', $bot->handleMessage('', '/ai prioritas', ['role' => 'finance'], false)['status']);
        $this->assertDatabaseCount('network_notices', 0);
        Http::assertNothingSent();
        $this->travel(16)->minutes();
        $data = app(FieldBriefService::class)->summary();
        $this->assertNotEmpty($data['warning']);
        $this->assertEmpty($data['priorities']);
        $this->assertNull($data['advice']);
    }

    public function test_two_odps_on_the_same_pon_take_priority_over_a_single_outage(): void
    {
        $this->freezeTime();
        $olt = \App\Models\MasterOlt::create(['name' => 'OLT Core', 'host' => '192.0.2.1', 'brand' => 'Hioso', 'total_pon_ports' => 4]);
        $port = \App\Models\OltPonPort::create(['olt_id' => $olt->id, 'pon_index' => 1, 'name' => 'PON 1']);
        foreach ([null, $port->id, $port->id] as $index => $ponId) {
            $odp = Odp::create(['nama' => 'ODP-'.$index, 'olt_id' => $olt->id, 'pon_port_id' => $ponId,
                'rasio_distribusi' => '1:8', 'total_ports' => 8]);
            OdpHealthSnapshot::create(['odp_id' => $odp->id, 'customer_count' => 8, 'offline_count' => 6,
                'online_count' => 2, 'offline_ratio' => 75, 'checked_at' => now()->startOfMinute()]);
        }
        $data = app(FieldBriefService::class)->summary();
        $this->assertSame([true, true, false], array_column($data['priorities'], 'shared'));
    }

    public function test_missing_router_reading_never_opens_an_incident(): void
    {
        $this->point();
        $this->mock(MikroTikService::class)->shouldReceive('getActivePPPoEConnections')->once()->andReturn([]);
        $summary = app(OdpIncidentEngineService::class)->run();
        $this->assertNotEmpty($summary['warning']);
        $this->assertDatabaseCount('odp_health_snapshots', 0);
        $this->assertDatabaseCount('network_incidents', 0);
        $this->assertNotEmpty(app(FieldBriefService::class)->summary()['warning']);
    }
}
