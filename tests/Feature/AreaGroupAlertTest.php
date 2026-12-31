<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Services\AreaOutageMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AreaGroupAlertTest extends TestCase
{
    use RefreshDatabase;

    private const GROUP = ['id' => '123456789@g.us', 'name' => 'INFORMASI GANGUAN RUMAH KITA NET'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.noc_owner_whatsapp' => '']);
        SiteSetting::set(AreaOutageMonitorService::SETTING_GROUP_ID, self::GROUP['id']);
        SiteSetting::set(AreaOutageMonitorService::SETTING_GROUP_NAME, self::GROUP['name']);
    }

    private function scan(int $offline = 4): array
    {
        $monitor = new class extends AreaOutageMonitorService {
            public function detect(int $offline): array
            {
                $this->ensureTableExists();
                $customer = ['id' => 1, 'name' => 'Rahasia', 'phone' => '08123456', 'odp' => 'ODP-A'];
                return $this->processAreas(['DUSUN' => [
                    'total' => 8, 'inactive_count' => $offline, 'active_count' => 8 - $offline,
                    'inactive_customers' => array_fill(0, $offline, $customer),
                    'active_customers' => array_fill(0, 8 - $offline, $customer),
                ]], $this->getSettings(), 8, false);
            }
        };

        return $monitor->detect($offline);
    }

    private function enable(): void
    {
        $this->artisan('network:check-area-outages', ['--enable-group' => self::GROUP['name']])->assertSuccessful();
    }

    public function test_confirmed_group_is_independent_of_manual_selection_and_owner(): void
    {
        Http::fake([
            '*/groups/lookup' => Http::response(['success' => true, 'groups' => [self::GROUP]]),
            '*/send' => Http::response(['success' => true]),
        ]);
        $this->enable();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->data() === ['id' => self::GROUP['id']]);
        SiteSetting::set(AreaOutageMonitorService::SETTING_GROUP_ID, '999@g.us');
        $this->assertSame(0, $this->scan(3)['group_alerts_sent']);
        $this->assertSame(1, $this->scan()['group_alerts_sent']);
        $this->assertSame(0, $this->scan()['group_alerts_sent']);
        Http::assertSent(function ($request) {
            if (($request['phone'] ?? null) !== self::GROUP['id']) {
                return false;
            }
            foreach (['DUSUN', '50%', 'Saran Tindakan', '/monitoring-maps'] as $text) {
                $this->assertStringContainsString($text, $request['message']);
            }
            foreach (['Rahasia', '08123456', '/area-incident/', 'alert='] as $text) {
                $this->assertStringNotContainsString($text, $request['message']);
            }
            return true;
        });
        $this->artisan('network:check-area-outages', ['--disable-group' => true])->assertSuccessful();
        $this->travel(61)->minutes();
        $this->assertSame(0, $this->scan()['group_alerts_sent']);
        Http::assertSentCount(2);
    }

    public function test_only_failed_group_delivery_retries_during_ongoing_outage(): void
    {
        config(['services.noc_owner_whatsapp' => '081123456789']);
        Http::fake([
            '*/groups/lookup' => Http::response(['success' => true, 'groups' => [self::GROUP]]),
            '*/send' => Http::sequence()->push(['success' => false])->push(['success' => true])->push(['success' => true]),
        ]);
        $this->enable();
        $first = $this->scan();
        $this->assertSame(1, $first['group_alerts_failed']);
        $this->assertSame(1, $first['owner_alerts_sent']);
        $this->travel(5)->minutes();
        $this->assertSame(0, $this->scan(2)['alerts_sent']);
        $retry = $this->scan();
        $this->assertSame(1, $retry['group_alerts_sent']);
        $this->assertSame(0, $retry['new_incidents_created']);
        $this->assertSame(0, $this->scan()['alerts_sent']);
        Http::assertSentCount(4);
    }

    public function test_same_name_with_wrong_id_does_not_enable_delivery(): void
    {
        Http::fake(['*/groups/lookup' => Http::response(['success' => true, 'groups' => [['id' => '999@g.us'] + self::GROUP]])]);
        $this->artisan('network:check-area-outages', ['--enable-group' => self::GROUP['name']])
            ->expectsOutputToContain('Nama ditemukan dengan ID berbeda')->assertFailed();
        $this->assertSame(0, $this->scan()['alerts_sent']);
        Http::assertSentCount(1);
    }

    public function test_legacy_gateway_can_still_verify_by_list(): void
    {
        Http::fake([
            '*/groups/lookup' => Http::response([], 404),
            '*/groups' => Http::response(['success' => true, 'groups' => [self::GROUP]]),
        ]);
        $this->enable();
        Http::assertSentCount(2);
    }

    public function test_gateway_errors_leave_existing_destination_intact(): void
    {
        Http::fake(['*/groups/lookup' => Http::sequence()->push([], 401)->push([], 503)->push([], 500)]);
        $saved = json_encode(self::GROUP);
        SiteSetting::set(AreaOutageMonitorService::SETTING_AUTO_GROUP, $saved);
        foreach (['Akses ditolak', 'WhatsApp belum siap', 'gagal memuat daftar grup'] as $reason) {
            $this->artisan('network:check-area-outages', ['--enable-group' => self::GROUP['name']])
                ->expectsOutputToContain($reason)->assertFailed();
            $this->assertSame($saved, SiteSetting::get(AreaOutageMonitorService::SETTING_AUTO_GROUP));
        }
        Http::assertSentCount(3);
    }
}
