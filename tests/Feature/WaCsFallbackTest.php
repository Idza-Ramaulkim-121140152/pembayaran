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
        $payload = ['sender_lid' => '123456789012345', 'message' => 'Halo', 'message_id' => 'event-1'];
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
        $this->cs->handleInboundMessage(['sender_phone' => '08123456789', 'message' => 'Halo']);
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
}
