<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\GenieAcsService;
use App\Services\MikroTikService;
use App\Services\ProactiveNocMonitorService;
use App\Services\WhatsAppNightSupportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class AiOperationsSuiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.openrouter.api_key' => '', 'services.wa_night_support_webhook.provider' => 'openrouter']);
        Http::fake([
            '*/status' => Http::response(['ready' => true]),
            '*/send' => Http::response(['success' => true], 200),
        ]);

        SiteSetting::set(WhatsAppNightSupportService::SETTING_ENABLED, '1');
        SiteSetting::set(WhatsAppNightSupportService::SETTING_MODE, 'standby_24h');
    }

    public function test_wa_cs_live_diagnostics_critical_rx_creates_high_priority_ticket_without_reboot_offer(): void
    {
        $customer = Customer::create([
            'name' => 'Budi Santoso',
            'phone' => '6281234567890',
            'pppoe_username' => 'PPPOE-BUDI',
            'area_code' => 'CNS',
            'is_active' => true,
            'is_service_isolated' => false,
        ]);

        $genieMock = Mockery::mock(GenieAcsService::class);
        $genieMock->shouldReceive('findDeviceByPppoe')->with('PPPOE-BUDI')->andReturn(['_id' => 'DEV-BUDI']);
        $genieMock->shouldReceive('summarizeDevice')->andReturn([
            'device_id' => 'DEV-BUDI',
            'online' => true,
            'rx_power' => -29.5,
            'ip_address' => '10.1.1.10',
            'ssid' => 'BudiWiFi',
            'connected_clients' => 1,
            'product_class' => 'ONT',
        ]);
        $genieMock->shouldReceive('summarizePortalTelemetry')->andReturn([
            'device_id' => 'DEV-BUDI',
            'last_inform_recent' => true,
            'wan_connected' => false,
            'ip_address' => '10.1.1.10',
            'uptime' => 100,
            'connected_devices' => ['count' => 1],
        ]);
        $this->app->instance(GenieAcsService::class, $genieMock);

        $mikrotikMock = Mockery::mock(MikroTikService::class);
        $mikrotikMock->shouldReceive('getActivePPPoEConnections')->andReturn([]);
        $mikrotikMock->shouldReceive('getPPPoESecret')->with('PPPOE-BUDI')->andReturn(['profile' => 'Paket-20M']);
        $this->app->instance(MikroTikService::class, $mikrotikMock);

        $service = app(WhatsAppNightSupportService::class);
        $res = $service->handleInboundMessage([
            'sender_phone' => '6281234567890',
            'sender_name' => 'Budi',
            'message' => 'WiFi saya mati lampu merah',
        ], Carbon::create(2026, 12, 20, 22, 0, 0, 'Asia/Jakarta'));

        $this->assertSame('replied', $res['status']);
        $this->assertNotNull($res['ticket_id']);
        $this->assertDatabaseHas('complaints', [
            'id' => $res['ticket_id'],
            'priority' => 'high',
        ]);
        $this->assertFalse(Cache::has('wa_ai_pending_action_6281234567890'));
    }

    public function test_wa_cs_offers_remote_reboot_and_executes_on_ya_confirmation_and_wifi_change(): void
    {
        $customer = Customer::create([
            'name' => 'Siti Aminah',
            'phone' => '6281299988877',
            'pppoe_username' => 'PPPOE-SITI',
            'area_code' => 'CNS',
            'is_active' => true,
            'is_service_isolated' => false,
        ]);

        $genieMock = Mockery::mock(GenieAcsService::class);
        $genieMock->shouldReceive('findDeviceByPppoe')->with('PPPOE-SITI')->andReturn(['_id' => 'DEV-SITI']);
        $genieMock->shouldReceive('summarizeDevice')->andReturn([
            'device_id' => 'DEV-SITI',
            'online' => true,
            'rx_power' => -19.2,
            'ip_address' => '10.1.1.20',
            'ssid' => 'SitiHome',
            'connected_clients' => 3,
            'product_class' => 'ONT',
        ]);
        $genieMock->shouldReceive('summarizePortalTelemetry')->andReturn([
            'device_id' => 'DEV-SITI',
            'last_inform_recent' => true,
            'wan_connected' => true,
            'ip_address' => '10.1.1.20',
            'uptime' => 3600,
            'connected_devices' => ['count' => 3],
        ]);
        $genieMock->shouldReceive('rebootDevice')->once()->with('DEV-SITI')->andReturn(['ok' => true]);
        $genieMock->shouldReceive('changeWifiPasswordByPppoe')->once()->with('PPPOE-SITI', 'sandibaru123')->andReturn(['ok' => true]);
        $this->app->instance(GenieAcsService::class, $genieMock);

        $mikrotikMock = Mockery::mock(MikroTikService::class);
        $mikrotikMock->shouldReceive('getActivePPPoEConnections')->andReturn([
            ['name' => 'PPPOE-SITI', 'address' => '10.1.1.20', 'uptime' => '1h'],
        ]);
        $mikrotikMock->shouldReceive('getPPPoESecret')->with('PPPOE-SITI')->andReturn(['profile' => 'Paket-20M']);
        $this->app->instance(MikroTikService::class, $mikrotikMock);

        $service = app(WhatsAppNightSupportService::class);

        // 1. Pelanggan komplain lemot -> AI tawarkan reboot
        $first = $service->handleInboundMessage([
            'sender_phone' => '6281299988877',
            'message' => 'WiFi saya terasa lemot sekali malam ini',
        ], Carbon::create(2026, 12, 20, 22, 10, 0, 'Asia/Jakarta'));

        $this->assertSame('replied', $first['status']);
        $this->assertStringContainsString('Balas *YA*', $first['reply_text']);
        $this->assertTrue(Cache::has('wa_ai_pending_action_6281299988877'));

        // 2. Pelanggan balas YA -> AI eksekusi reboot ONT
        $confirm = $service->handleInboundMessage([
            'sender_phone' => '6281299988877',
            'message' => 'YA',
        ], Carbon::create(2026, 12, 20, 22, 11, 0, 'Asia/Jakarta'));

        $this->assertSame('self_service_executed', $confirm['status']);
        $this->assertSame('reboot_ont', $confirm['action']);
        $this->assertTrue($confirm['ok']);

        // 3. Pelanggan ganti password WiFi via WA
        $wifi = $service->handleInboundMessage([
            'sender_phone' => '6281299988877',
            'message' => 'GANTI WIFI sandibaru123',
        ], Carbon::create(2026, 12, 20, 22, 15, 0, 'Asia/Jakarta'));

        $this->assertSame('self_service_executed', $wifi['status']);
        $this->assertSame('change_wifi_password', $wifi['action']);
        $this->assertTrue($wifi['ok']);
    }

    public function test_owner_wa_copilot_works_24_7_even_when_customer_ai_is_night_only(): void
    {
        SiteSetting::set(WhatsAppNightSupportService::SETTING_MODE, 'night_only');
        SiteSetting::set('executive_report_recipients', json_encode([
            ['phone' => '08111222333', 'name' => 'Owner Utama'],
        ]));

        Customer::create([
            'name' => 'Andi Wijaya',
            'phone' => '628555666777',
            'pppoe_username' => 'PPPOE-ANDI',
            'area_code' => 'CNS',
            'odp' => 'ODP-CNS-01',
            'is_active' => true,
        ]);

        $genieMock = Mockery::mock(GenieAcsService::class);
        $genieMock->shouldReceive('findDeviceByPppoe')->with('PPPOE-ANDI')->andReturn(['_id' => 'DEV-ANDI']);
        $genieMock->shouldReceive('summarizeDevice')->andReturn([
            'device_id' => 'DEV-ANDI',
            'online' => true,
            'rx_power' => -20.1,
            'ip_address' => '10.1.1.30',
            'ssid' => 'AndiNet',
            'connected_clients' => 2,
            'product_class' => 'ONT',
        ]);
        $genieMock->shouldReceive('summarizePortalTelemetry')->andReturn([
            'device_id' => 'DEV-ANDI',
            'last_inform_recent' => true,
            'wan_connected' => true,
            'ip_address' => '10.1.1.30',
            'uptime' => 500,
            'connected_devices' => ['count' => 2],
        ]);
        $this->app->instance(GenieAcsService::class, $genieMock);

        $mikrotikMock = Mockery::mock(MikroTikService::class);
        $mikrotikMock->shouldReceive('getActivePPPoEConnections')->andReturn([
            ['name' => 'PPPOE-ANDI', 'address' => '10.1.1.30', 'uptime' => '2h'],
        ]);
        $mikrotikMock->shouldReceive('getPPPoESecret')->with('PPPOE-ANDI')->andReturn(['profile' => 'Paket-30M']);
        $this->app->instance(MikroTikService::class, $mikrotikMock);

        // Jam 10:00 WIB (siang hari, night_only aktif untuk pelanggan), namun Owner Copilot tetap aktif 24/7
        $service = app(WhatsAppNightSupportService::class);
        $res = $service->handleInboundMessage([
            'sender_phone' => '628111222333',
            'message' => '/cek Andi Wijaya',
        ], Carbon::create(2026, 12, 20, 10, 0, 0, 'Asia/Jakarta'));

        $this->assertSame('copilot_replied', $res['status']);
        $this->assertSame('owner', $res['role']);
        $this->assertStringContainsString('Andi Wijaya', $res['reply_text']);
        $this->assertStringContainsString('-20.1 dBm', $res['reply_text']);
    }

    public function test_proactive_noc_monitor_detects_critical_rx_and_odp_cluster_and_alerts_owner(): void
    {
        SiteSetting::set('executive_report_recipients', json_encode([
            ['phone' => '08111222333', 'name' => 'Owner Utama'],
        ]));

        Customer::create([
            'name' => 'Pelanggan 1',
            'phone' => '628100000001',
            'pppoe_username' => 'PPPOE-1',
            'area_code' => 'CNS',
            'odp' => 'ODP-CNS-05',
            'is_active' => true,
        ]);
        Customer::create([
            'name' => 'Pelanggan 2',
            'phone' => '628100000002',
            'pppoe_username' => 'PPPOE-2',
            'area_code' => 'CNS',
            'odp' => 'ODP-CNS-05',
            'is_active' => true,
        ]);

        $genieMock = Mockery::mock(GenieAcsService::class);
        $genieMock->shouldReceive('getAllDevicesSummary')->andReturn([
            ['device_id' => 'D1', 'pppoe_username' => 'PPPOE-1', 'online' => false, 'rx_power' => -28.9],
            ['device_id' => 'D2', 'pppoe_username' => 'PPPOE-2', 'online' => false, 'rx_power' => -22.0],
        ]);
        $this->app->instance(GenieAcsService::class, $genieMock);

        config(['services.noc_owner_whatsapp' => '08111222333']);
        $this->mock(MikroTikService::class)->shouldReceive('getActivePPPoEConnections')->andReturn([]);

        $nocService = app(ProactiveNocMonitorService::class);
        $res = $nocService->scanAndAlert(true, true);

        $this->assertSame('alert_generated', $res['status']);
        $this->assertSame(1, $res['critical_rx_count']);
        $this->assertSame(1, $res['cluster_anomalies_count']);
        $this->assertSame(1, $res['alerts_sent']);
        $this->assertStringContainsString('ODP-CNS-05', $res['message']);
    }

    public function test_delayed_mode_migration_updates_existing_settings_and_preserves_off(): void
    {
        $migration = require database_path('migrations/2026_12_21_000000_set_wa_ai_cs_delayed_defaults.php');
        $service = app(WhatsAppNightSupportService::class);
        $service->updateConfig(['mode' => 'night_only', 'fallback_delay_minutes' => 5]);
        $migration->up();
        $this->assertSame('delayed_fallback', $service->getConfig()['mode']);
        $this->assertSame(10, $service->getConfig()['fallback_delay_minutes']);
        $migration->down();
        $this->assertSame('night_only', $service->getConfig()['mode']);
        $this->assertSame(5, $service->getConfig()['fallback_delay_minutes']);
        $service->updateConfig(['mode' => 'off']);
        $migration->up();
        $this->assertSame('off', $service->getConfig()['mode']);
    }

    public function test_default_waits_five_minutes_across_midnight_and_groups_followups(): void
    {
        Http::preventStrayRequests();
        SiteSetting::whereIn('key', [
            WhatsAppNightSupportService::SETTING_MODE,
            WhatsAppNightSupportService::SETTING_FALLBACK_DELAY_MINUTES,
        ])->delete();
        $service = app(WhatsAppNightSupportService::class);
        $start = Carbon::parse('2026-12-20 23:55:00', 'Asia/Jakarta');
        $payload = ['sender_phone' => '081211112222', 'message' => 'Halo'];
        $first = $service->handleInboundMessage($payload, $start);
        $this->assertSame('queued_for_delayed_ai', $first['status']);
        $this->assertSame(5, $first['delay_minutes']);
        $payload['message'] = 'Ada paket apa saja?';
        $payload['message_id'] = 'followup-1';
        $next = $service->handleInboundMessage($payload, $start->copy()->addMinutes(3));
        $this->assertSame($first['pending_id'], $next['pending_id']);
        $service->handleInboundMessage($payload, $start->copy()->addMinutes(3));
        $this->assertDatabaseHas('wa_pending_ai_replies', ['message' => "Halo\nAda paket apa saja?"]);
        $this->assertSame(0, $service->processDueDelayedReplies($start->copy()->addSeconds(299))['processed']);
        Http::assertNothingSent();
        $due = $start->copy()->addMinutes(5);
        $this->assertSame(1, $service->processDueDelayedReplies($due)['replied_by_ai']);
        $this->assertSame(0, $service->processDueDelayedReplies($due)['processed']);
        Http::assertSentCount(2);
        $payload['message_id'] = 'followup-2';
        $this->assertSame('queued_for_delayed_ai', $service->handleInboundMessage($payload, $due)['status']);
    }

    public function test_admin_reply_by_lid_cancels_only_current_wait_and_off_stops_sending(): void
    {
        SiteSetting::set(WhatsAppNightSupportService::SETTING_MODE, 'delayed_fallback');
        $service = app(WhatsAppNightSupportService::class);
        $start = Carbon::parse('2026-12-20 14:00:00', 'Asia/Jakarta');
        $payload = ['sender_phone' => '081212345678', 'sender_lid' => '123456789', 'message' => 'Halo'];
        $first = $service->handleInboundMessage($payload, $start);
        $this->assertSame(5, $first['delay_minutes']);
        config(['services.wa_night_support_webhook.secret' => 'test-secret']);
        $this->postJson('/api/whatsapp/webhooks/night-support', [
            'event' => 'human_reply', 'sender_phone' => '0123456789', 'sender_lid' => '123456789',
        ], ['X-Webhook-Secret' => 'test-secret'])->assertOk();
        $this->assertDatabaseHas('wa_pending_ai_replies', ['id' => $first['pending_id'], 'status' => 'cancelled_by_human']);
        $next = $service->handleInboundMessage($payload, $start->copy()->addMinutes(5));
        $this->assertSame('queued_for_delayed_ai', $next['status']);
        $this->assertSame(0, $service->processDueDelayedReplies($start->copy()->addMinutes(9))['processed']);
        $service->updateConfig(['mode' => 'off']);
        $this->assertSame(0, $service->processDueDelayedReplies($start->copy()->addMinutes(15))['replied_by_ai']);
        Http::assertNothingSent();
    }

    public function test_delayed_fallback_replies_after_5_minutes_if_human_silent_and_cancels_if_human_replies(): void
    {
        SiteSetting::set(WhatsAppNightSupportService::SETTING_MODE, 'delayed_fallback');
        SiteSetting::set(WhatsAppNightSupportService::SETTING_FALLBACK_DELAY_MINUTES, '5');

        Customer::create([
            'name' => 'Rina Kartika',
            'phone' => '6287778889990',
            'area_code' => 'CNS',
            'is_active' => true,
        ]);
        Customer::create([
            'name' => 'Dedi Pratama',
            'phone' => '6287778889991',
            'area_code' => 'CNS',
            'is_active' => true,
        ]);

        $service = app(WhatsAppNightSupportService::class);
        $t0 = Carbon::create(2026, 12, 20, 11, 0, 0, 'Asia/Jakarta');

        // 1. Rina kirim pesan jam 11:00 -> masuk antrean tunggu 5 menit (tidak langsung dibalas AI)
        $rinaRes = $service->handleInboundMessage([
            'sender_phone' => '6287778889990',
            'message' => 'Halo admin, internet saya putus',
        ], $t0);

        $this->assertSame('queued_for_delayed_ai', $rinaRes['status']);
        $this->assertSame(5, $rinaRes['delay_minutes']);

        // 2. Dedi juga kirim pesan jam 11:00 -> masuk antrean
        $dediRes = $service->handleInboundMessage([
            'sender_phone' => '6287778889991',
            'message' => 'Admin, mau tanya paket wifi',
        ], $t0);
        $this->assertSame('queued_for_delayed_ai', $dediRes['status']);

        // 3. Jam 11:02 CS manusia membalas Dedi -> antrean AI Dedi otomatis dibatalkan
        $service->recordHumanReply('6287778889991');
        $this->assertDatabaseHas('wa_pending_ai_replies', [
            'clean_phone' => '6287778889991',
            'status' => 'cancelled_by_human',
        ]);

        // 4. Jam 11:03 (baru 3 menit) -> belum jatuh tempo, AI tidak membalas Rina
        $earlyRun = $service->processDueDelayedReplies($t0->copy()->addMinutes(3));
        $this->assertSame(0, $earlyRun['processed']);

        // 5. Jam 11:06 (lewat 5 menit) -> AI otomatis membalas Rina, tidak membalas Dedi
        $dueRun = $service->processDueDelayedReplies($t0->copy()->addMinutes(6));
        $this->assertSame(1, $dueRun['processed']);
        $this->assertSame(1, $dueRun['replied_by_ai']);

        $this->assertDatabaseHas('wa_pending_ai_replies', [
            'clean_phone' => '6287778889990',
            'status' => 'replied_by_ai',
        ]);
    }
}
