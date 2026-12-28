<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Odp;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\GenieAcsService;
use App\Services\MikroTikService;
use App\Services\NocUplinkService;
use App\Services\ProactiveNocMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NocOwnerAlertTest extends TestCase
{
    use RefreshDatabase;

    private array $devices = [];
    private array $sessions = [];
    private Odp $odp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['services.noc_owner_whatsapp' => '+6281123456789', 'mikrotik.noc_interface' => '', 'mikrotik.noc_ping_ip' => '']);
        Http::preventStrayRequests();
        $this->mock(GenieAcsService::class)->shouldReceive('getAllDevicesSummary')->andReturnUsing(
            fn () => ['stats' => ['total_customers' => 4], 'devices' => $this->devices, 'packages' => []]
        );
        $this->mock(MikroTikService::class)->shouldReceive('getActivePPPoEConnections')->andReturnUsing(fn () => $this->sessions);
        $this->odp = Odp::create(['nama' => 'ODP-CNS-01', 'latitude' => -5.63, 'longitude' => 105.56,
            'rasio_distribusi' => '1:8', 'total_ports' => 8]);
        for ($i = 1; $i <= 4; $i++) {
            $c = Customer::create(['name' => "Rumah-$i", 'phone' => "08120000000$i", 'pppoe_username' => "user-$i",
                'is_active' => true, 'is_service_isolated' => $i === 4, 'odp_id' => $this->odp->id]);
            $this->devices[$i] = ['customer' => ['id' => $c->id], 'device_id' => "D$i", 'has_genieacs' => true,
                'is_online' => true, 'rx_power' => $i === 4 ? -31 : -20, 'wifi_password' => 'never-show-this'];
            $this->sessions[$i] = ['name' => "USER-$i", 'total_bytes' => 1000, 'session_id' => "S$i"];
        }
    }

    public function test_only_owner_gets_location_diagnosis_and_checks_before_a_complaint(): void
    {
        SiteSetting::set('executive_report_recipients', '081999999999,081888888888');
        User::factory()->create(['role' => User::ROLE_TEKNISI, 'phone' => '081333333333']);
        Http::fake(['*/send' => Http::response(['success' => true])]);
        $noc = app(ProactiveNocMonitorService::class);
        $this->devices[2]['has_genieacs'] = false;
        $this->devices[2]['is_online'] = false;
        $this->devices[1]['is_online'] = false;
        $this->assertSame('healthy', $noc->scanAndAlert()['status']);
        $this->travel(5)->minutes();
        unset($this->sessions[1], $this->sessions[2]);
        $this->sessions[3]['total_bytes'] += 37500000;
        $result = $noc->scanAndAlert();
        $this->assertSame(1.0, $result['traffic_mbps']);
        $this->assertSame(1, $result['alerts_sent']);
        foreach (['ODP-CNS-01', 'maps.google.com', 'Dugaan', 'Rekomendasi', '2 dari 3', 'WIB'] as $expected) {
            $this->assertStringContainsString($expected, $result['message']);
        }
        $this->assertStringNotContainsString('never-show-this', $result['message']);
        $this->assertStringNotContainsString('Rumah-4', $result['message']);
        $this->assertSame(1, preg_match('~/monitoring-maps\?alert=([A-Za-z0-9]{32})~', $result['message'], $match));
        $this->get($match[0])->assertRedirect('/login');
        $user = User::factory()->create(['role' => User::ROLE_SUPERADMIN]);
        $this->postJson('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('redirect', $match[0]);
        Cache::put('mikrotik:maps_active_pppoe_connections', array_values($this->sessions), 60);
        Cache::put('mikrotik:maps_isolated_secrets', [], 60);
        $this->getJson('/api'.$match[0])->assertOk()->assertJsonCount(2, 'data.customers')
            ->assertJsonPath('data.odps.0.nama', 'ODP-CNS-01')
            ->assertJsonPath('data.incident.customer_count', 2);
        $this->getJson('/api/monitoring-maps?alert='.str_repeat('z', 32))->assertNotFound();
        $this->assertSame('cooldown_active', $noc->scanAndAlert()['status']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['phone'] === '6281123456789' && str_ends_with($request->url(), '/send'));
        $this->assertDatabaseCount('complaints', 0);
        $this->assertDatabaseCount('network_notices', 0);
    }

    public function test_area_link_includes_multiple_odps_and_expires_without_opening_the_full_map(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $other = Odp::create(['nama' => 'ODP-CNS-02', 'rasio_distribusi' => '1:8']);
        Customer::where('name', 'Rumah-2')->update(['odp_id' => null, 'odp' => $other->nama]);
        $points = Customer::whereIn('name', ['Rumah-1', 'Rumah-2'])->get(['id', 'odp_id', 'odp'])->toArray();
        $link = \App\Services\NocMapLink::create('Gangguan wilayah CNS', $points);
        $this->assertSame(1, preg_match('~/monitoring-maps\?alert=[A-Za-z0-9]{32}$~', $link, $match));
        Cache::put('mikrotik:maps_active_pppoe_connections', [], 60);
        Cache::put('mikrotik:maps_isolated_secrets', [], 60);
        $this->getJson('/api'.$match[0])->assertOk()->assertJsonCount(2, 'data.odps')
            ->assertJsonCount(2, 'data.customers')->assertJsonPath('data.incident.title', 'Gangguan wilayah CNS');
        $this->travel(31)->days();
        $this->getJson('/api'.$match[0])->assertNotFound();
    }

    public function test_three_optical_readings_detect_decline_before_critical_threshold(): void
    {
        Http::fake(['*/send' => Http::response(['success' => true])]);
        $noc = app(ProactiveNocMonitorService::class);
        foreach ([-21, -23, -25] as $rx) {
            $this->travel(5)->minutes();
            $this->devices[1]['last_inform_at'] = now()->toIso8601String();
            $this->devices[1]['rx_power'] = $rx;
            $result = $noc->scanAndAlert();
        }
        $this->assertSame(0, $result['critical_rx_count']);
        $this->assertSame(1, $result['declining_rx_count']);
        $this->assertStringContainsString('turun 4 dB', $result['message']);
        $this->assertStringContainsString('/monitoring-maps?alert=', $result['message']);
        Http::assertSentCount(1);
    }

    public function test_invalid_owner_never_falls_back_to_executive_or_technician(): void
    {
        SiteSetting::set('executive_report_recipients', '08123456789');
        $this->devices[1]['rx_power'] = -29;
        foreach (['', '08123456789,08123456780', '120123456789@g.us'] as $phone) {
            config(['services.noc_owner_whatsapp' => $phone]);
            $this->assertSame('owner_not_configured', app(ProactiveNocMonitorService::class)->scanAndAlert()['status']);
        }
        Http::assertNothingSent();
    }

    public function test_dry_run_and_failed_message_do_not_suppress_next_attempt(): void
    {
        $this->devices[1]['rx_power'] = -28;
        Http::fake(['*/send' => Http::sequence()->push(['success' => false])->push(['success' => true])]);
        $noc = app(ProactiveNocMonitorService::class);
        $this->assertSame('dry_run', $noc->scanAndAlert(false)['status']);
        Http::assertNothingSent();
        $this->assertSame('send_failed', $noc->scanAndAlert()['status']);
        $this->assertSame('alert_generated', $noc->scanAndAlert()['status']);
        Http::assertSentCount(2);
    }

    public function test_empty_sources_do_not_claim_customers_are_offline(): void
    {
        $this->sessions = $this->devices = [];
        $result = app(ProactiveNocMonitorService::class)->scanAndAlert(false);
        $this->assertSame(0, $result['cluster_anomalies_count']);
        $this->assertStringContainsString('belum terverifikasi', $result['message']);
        Http::assertNothingSent();
    }

    public function test_interface_bytes_are_used_when_ppp_active_counters_are_missing(): void
    {
        $this->sessions = [['name' => 'user-1', 'service' => 'pppoe']];
        app(MikroTikService::class)->shouldReceive('getInterfaces')->with(true)->andReturn(
            [['name' => '<pppoe-user-1>', 'running' => true, 'rx_bytes' => 1000, 'tx_bytes' => 100]],
            [['name' => '<pppoe-user-1>', 'running' => true, 'rx_bytes' => 37501000, 'tx_bytes' => 100]],
        );
        $noc = app(ProactiveNocMonitorService::class);
        $this->assertNull($noc->scanAndAlert()['traffic_mbps']);
        $this->travel(5)->minutes();
        $this->assertSame(1.0, $noc->scanAndAlert()['traffic_mbps']);
        $this->sessions = [];
        $this->travel(5)->minutes();
        $result = $noc->scanAndAlert(false);
        $this->assertStringContainsString('PPPoE kosong', $result['message']);
        $this->assertSame(0, $result['cluster_anomalies_count']);
        Http::assertNothingSent();
    }

    public function test_area_recipient_setting_cannot_redirect_private_alerts_to_group(): void
    {
        SiteSetting::set('area_outage_alert_group_id', '123456789@g.us');
        $settings = app(\App\Services\AreaOutageMonitorService::class)->getSettings();
        $this->assertTrue($settings['owner_configured']);
        $this->assertArrayNotHasKey('owner_phone', $settings);
        Http::fake(['*/send' => Http::response(['success' => true])]);
        $channel = app(\App\Services\NocOwnerChannel::class);
        $this->assertTrue($channel->send('Peringatan area'));
        Http::assertSent(fn ($request) => $request['phone'] === '6281123456789');
        config(['services.noc_owner_whatsapp' => '']);
        $this->assertFalse($channel->send('Peringatan area'));
        Http::assertSentCount(1);
    }

    public function test_optional_uplink_requires_repeat_readings_for_high_usage_and_loss(): void
    {
        config(['mikrotik.noc_interface' => 'wan-test', 'mikrotik.noc_rx_mbps' => 100, 'mikrotik.noc_ping_ip' => '192.0.2.1']);
        $router = app(MikroTikService::class);
        $router->shouldReceive('getInterfaces')->andReturn(
            [['name' => 'wan-test', 'rx_bytes' => 0, 'tx_bytes' => 0]],
            [['name' => 'wan-test', 'rx_bytes' => 3600000000, 'tx_bytes' => 0]],
            [['name' => 'wan-test', 'rx_bytes' => 7200000000, 'tx_bytes' => 0]],
        );
        $router->shouldReceive('command')->with('/ping', ['address' => '192.0.2.1', 'count' => '5', 'interval' => '300ms'])
            ->andReturn([['sent' => 5, 'received' => 4, 'avg-rtt' => '110ms500us']]);
        $service = app(NocUplinkService::class);
        $this->assertNull($service->sample(true)['alert']);
        $this->travel(5)->minutes();
        $this->assertStringContainsString('loss 20%', $service->sample(true)['alert']['body']);
        $this->travel(5)->minutes();
        $alert = $service->sample(true)['alert']['body'];
        $this->assertStringContainsString('96 Mbps', $alert);
        $this->assertStringContainsString('110.5 ms', $alert);
    }
}
