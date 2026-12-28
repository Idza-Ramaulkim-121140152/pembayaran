<?php

namespace Tests\Feature;

use App\Models\WaPendingAiReply;
use App\Services\WhatsAppNightSupportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WaCsFallbackTest extends TestCase
{
    use RefreshDatabase;

    private WhatsAppNightSupportService $cs;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.wa_night_support_webhook.secret' => 'fake',
            'services.wa_night_support_webhook.provider' => 'openai',
            'services.openai.api_key' => 'fake',
        ]);
        $this->cs = app(WhatsAppNightSupportService::class);
        $this->cs->updateConfig(['mode' => 'delayed_fallback', 'fallback_delay_minutes' => 5]);
    }

    public function test_offline_then_ready_delivers_once_to_lid_after_five_minutes(): void
    {
        Http::fake([
            '*/status' => Http::sequence()->push(['ready' => false])->push(['ready' => true]),
            'api.openai.com/*' => Http::response(['choices' => [['message' => [
                'content' => '{"reply_message":"Halo dari CS","needs_ticket":false}',
            ]]]]),
            '*/send-lid' => Http::response(['success' => true]),
        ]);
        $payload = ['sender_lid' => '123456789012345', 'message' => 'Jam operasional kantor?', 'message_id' => 'event-1'];
        $this->cs->handleInboundMessage($payload);
        $this->travel(299)->seconds();
        $this->assertSame(0, $this->cs->processDueDelayedReplies()['processed']);
        Http::assertNothingSent();
        $this->travel(1)->seconds();
        $this->assertSame(1, $this->cs->processDueDelayedReplies()['waiting_for_gateway']);
        $this->travel(1)->minutes();
        $this->artisan('wa:process-delayed-ai')->assertSuccessful();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/send-lid')
            && $r['phone'] === '123456789012345@lid' && $r['message'] === 'Halo dari CS');
        $this->cs->handleInboundMessage($payload);
        $this->assertDatabaseCount('wa_pending_ai_replies', 1);
        $this->assertTrue($this->cs->queueHealth()['worker_recent']);
        Http::assertSentCount(4);
    }

    public function test_admin_reply_during_generation_stops_delivery(): void
    {
        Http::fake([
            '*/status' => Http::response(['ready' => true]),
            'api.openai.com/*' => function () {
                $this->cs->recordHumanReply('628123456789');
                return Http::response(['choices' => [['message' => ['content' => '{"reply_message":"Halo"}']]]]);
            },
        ]);
        $this->cs->handleInboundMessage(['sender_phone' => '08123456789', 'message' => 'Jam operasional kantor?']);
        $this->travel(6)->minutes();
        $this->assertSame(1, $this->cs->processDueDelayedReplies()['cancelled_by_human']);
        $this->assertSame('cancelled_by_human', WaPendingAiReply::first()->status);
        Http::assertSentCount(2);
    }

    public function test_out_of_order_webhook_does_not_reopen_answered_chat(): void
    {
        $this->cs->recordHumanReply('628123456789', null, now()->timestamp);
        $payload = ['sender_phone' => '08123456789', 'message' => 'Halo'];
        $old = $this->cs->handleInboundMessage($payload + ['timestamp' => now()->timestamp - 2]);
        $this->assertSame('cancelled_by_human', $old['status']);
        $this->assertDatabaseCount('wa_pending_ai_replies', 0);
        $this->travel(1)->minutes();
        $new = $this->cs->handleInboundMessage($payload + ['timestamp' => now()->timestamp]);
        $this->assertSame('queued_for_delayed_ai', $new['status']);
        Http::assertNothingSent();
    }

    public function test_probe_requires_secret_and_never_creates_a_conversation(): void
    {
        $payload = ['event' => 'health_check', 'message_id' => str_repeat('a', 32)];
        $url = '/api/whatsapp/webhooks/night-support';
        $this->postJson($url, $payload)->assertForbidden();
        $this->postJson($url, $payload, ['X-Webhook-Secret' => 'fake'])->assertOk()->assertJsonPath('data.status', 'healthy');
        $this->assertDatabaseCount('wa_pending_ai_replies', 0);
        Http::assertNothingSent();
    }

    public function test_migration_and_wifi_command_do_not_trigger_immediate_actions(): void
    {
        $this->cs->updateConfig(['mode' => 'night_only', 'fallback_delay_minutes' => 10]);
        $migration = require database_path('migrations/2026_12_28_000000_set_five_minute_wa_fallback.php');
        $migration->up();
        $res = $this->cs->handleInboundMessage(['sender_phone' => '08123456789', 'message' => 'GANTI WIFI secret123']);
        $this->assertSame(5, $res['delay_minutes']);
        $this->assertStringNotContainsString('secret123', WaPendingAiReply::first()->message);
        $this->travel(66)->minutes();
        $this->assertSame(0, $this->cs->processDueDelayedReplies()['processed']);
        $this->assertSame('skipped', WaPendingAiReply::first()->status);
        $migration->down();
        $this->assertSame(10, $this->cs->getConfig()['fallback_delay_minutes']);
        $this->cs->updateConfig(['mode' => 'off']);
        $migration->up();
        $this->assertSame('off', $this->cs->getConfig()['mode']);
        Http::assertNothingSent();
    }

    private function chat(string $text): string
    {
        $this->cs->handleInboundMessage([
            'sender_phone' => '08123456789', 'sender_name' => 'Simpanse', 'message' => $text,
        ]);
        $this->travel(5)->minutes();
        $this->assertSame(1, $this->cs->processDueDelayedReplies()['replied_by_ai']);
        $reply = Http::recorded()->last()[0]['message'];
        $this->assertDoesNotMatchRegularExpression('/Simpanse|Mbps|Rp\s*\d|promo|upgrade|testt|pilihan paket/i', $reply);
        $this->assertLessThanOrEqual(1, substr_count($reply, '?'));

        return $reply;
    }

    private function fakeChatGateway(): void
    {
        Http::fake([
            '*/status' => Http::response(['ready' => true]),
            '*/send' => Http::response(['success' => true]),
        ]);
        $this->mock(\App\Services\AiLiveDiagnosticsService::class)
            ->shouldReceive('diagnoseCustomer')->andReturn([]);
    }

    public function test_unknown_number_keeps_slow_connection_context_after_name_and_price_comment(): void
    {
        $this->fakeChatGateway();
        \App\Models\Customer::create(['name' => 'Simpanse', 'phone' => '08923456789', 'is_active' => true]);
        $first = $this->chat("Tetep aja\nBuka sw aja muter doang min");
        $this->assertStringContainsString('atas nama siapa', $first);
        $confused = $this->chat("Mksudnya gmna?\nGanti bulanan kah apa gmna\nSaya kan udah pake yg 200");
        $this->assertStringContainsString('Tidak perlu ganti paket', $confused);
        $this->assertStringContainsString('semua perangkat', $this->chat('Rina Kartika'));
        $this->assertStringContainsString('Sejak kapan', $this->chat('Semua HP'));
        $this->assertStringContainsString('Admin perlu mencocokkan nama', $this->chat('Dari tadi pagi'));
        $this->assertDatabaseCount('complaints', 0);
        Http::assertSentCount(10);
    }

    public function test_recognized_customer_uses_registered_name_and_one_ticket(): void
    {
        $this->fakeChatGateway();
        \App\Models\Customer::create(['name' => 'Rina', 'phone' => '628123456789', 'is_active' => true]);
        $first = $this->chat('Internet lemot dari tadi sore');
        $this->assertStringContainsString('Kak Rina', $first);
        $this->assertStringContainsString('semua perangkat', $first);
        $this->assertStringNotContainsString('atas nama', $first);
        $next = $this->chat('Semua perangkat min');
        $this->assertStringNotContainsString('Sejak kapan', $next);
        $this->cs->handleInboundMessage(['sender_phone' => '08123456789',
            'message' => 'La kalo yg bulanan 200 aja begini apa lagi yg di bawahnya min']);
        $this->travel(5)->minutes();
        $this->assertSame(0, $this->cs->processDueDelayedReplies()['replied_by_ai']);
        $this->assertStringContainsString('Perlu balasan admin', $this->cs->queueHealth()['last_result']);
        Http::assertSentCount(5);
        $this->assertDatabaseCount('complaints', 1);
        $this->assertDatabaseHas('complaint_events', ['message' => 'Semua perangkat min']);
        $this->cs->recordHumanReply('628123456789');
        $this->assertStringContainsString('Kendala internetnya', $this->chat('Halo'));
        $this->assertDatabaseCount('complaints', 1);
    }
}
