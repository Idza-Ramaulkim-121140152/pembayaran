<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppNightSupportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class WhatsAppNightSupportController extends Controller
{
    public function __construct(
        protected WhatsAppNightSupportService $nightSupportService
    ) {}

    /**
     * Endpoint Webhook Inbound WhatsApp khusus Mode Jaga Malam (21:00 - 08:00 WIB).
     * POST /api/whatsapp/webhooks/night-support
     */
    public function store(Request $request): JsonResponse
    {
        $expectedSecret = trim((string) config('services.wa_night_support_webhook.secret', ''));
        $providedSecret = trim((string) $request->header('X-Webhook-Secret', ''));
        abort_if(
            $expectedSecret === '' || !hash_equals($expectedSecret, $providedSecret),
            403,
            'Webhook secret tidak valid.'
        );

        $validated = $request->validate([
            'event' => 'nullable|string|max:40',
            'sender_phone' => 'nullable|string',
            'sender_lid' => 'nullable|string',
            'sender_name' => 'nullable|string',
            'message' => 'nullable|string',
            'message_id' => 'nullable|string',
            'timestamp' => 'nullable',
        ]);

        if (($validated['event'] ?? '') === 'health_check') {
            $token = (string) ($validated['message_id'] ?? '');
            abort_unless(preg_match('/^[a-f0-9]{32}$/', $token), 422);
            Cache::put('wa_cs_probe_'.$token, true, 60);

            return response()->json(['success' => true, 'data' => ['status' => 'healthy']]);
        }

        if (($validated['event'] ?? '') === 'human_reply') {
            $this->nightSupportService->recordHumanReply(
                (string) ($validated['sender_phone'] ?? ''),
                $validated['sender_lid'] ?? null,
                (int) ($validated['timestamp'] ?? 0)
            );

            return response()->json([
                'success' => true,
                'data' => ['status' => 'human_handoff_recorded'],
            ]);
        }

        if (trim((string) ($validated['message'] ?? '')) === '') {
            return response()->json([
                'message' => 'Field message wajib diisi.',
            ], 422);
        }

        $result = $this->nightSupportService->handleInboundMessage($validated);

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }

    /**
     * Endpoint status operasional Mode Jaga Malam.
     * GET /api/whatsapp/night-support/status
     */
    public function status(): JsonResponse
    {
        $state = $this->nightSupportService->isAiResponderActive();
        $cfg = $this->nightSupportService->getConfig();

        return response()->json([
            'success' => true,
            'is_night_shift_active' => $state['active'],
            'mode' => $cfg['mode'],
            'reason' => $state['reason'],
            'delay_minutes' => $state['delay_minutes'] ?? 0,
            'current_time_wib' => now('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'operating_hours' => [
                'human_cs' => sprintf('%02d:00 - %02d:00 WIB', $cfg['end_hour'], $cfg['start_hour']),
                'ai_night_support' => in_array($cfg['mode'], ['delayed_fallback', 'standby_24h'], true)
                    ? '24 jam'
                    : sprintf('%02d:00 - %02d:00 WIB', $cfg['start_hour'], $cfg['end_hour']),
            ],
        ]);
    }

    public function adminConfig(): JsonResponse
    {
        $cfg = $this->nightSupportService->getConfig();
        $state = $this->nightSupportService->isAiResponderActive();
        $webhookSecretConfigured = trim((string) config('services.wa_night_support_webhook.secret', '')) !== '';
        $openRouterConfigured = app(\App\Services\OpenRouterService::class)->isConfigured();

        $forward = null;
        $waConnected = false;
        try {
            $res = app(\App\Services\WhatsAppGatewayService::class)->get('/status', [], 4);
            if ($res->successful()) {
                $json = $res->json();
                $forward = $json['cs_forward_enabled'] ?? null;
                $waConnected = (bool) ($json['ready'] ?? $json['connected'] ?? false);
            }
        } catch (\Throwable) {
        }

        return response()->json([
            'data' => [
                'config' => $cfg,
                'runtime' => [
                    'active_now' => $state['active'],
                    'reason' => $state['reason'],
                    'current_time_wib' => now('Asia/Jakarta')->format('Y-m-d H:i:s'),
                    'webhook_secret_configured' => $webhookSecretConfigured,
                    'openrouter_configured' => $openRouterConfigured,
                    'wa_gateway_connected' => $waConnected,
                    'cs_forward_enabled' => $forward,
                    'queue' => $this->nightSupportService->queueHealth(),
                ],
                'recent_logs' => $this->nightSupportService->getRecentLogs(12),
            ],
        ]);
    }

    public function updateAdminConfig(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mode' => 'required|string|in:night_only,standby_24h,delayed_fallback,off',
            'start_hour' => 'required|integer|min:0|max:23',
            'end_hour' => 'required|integer|min:0|max:23',
            'cooldown_minutes' => 'required|integer|min:1|max:180',
            'human_handoff_minutes' => 'required|integer|min:5|max:720',
            'fallback_delay_minutes' => 'nullable|integer|min:1|max:60',
        ]);

        $updated = $this->nightSupportService->updateConfig($validated);

        return response()->json([
            'message' => 'Pengaturan AI CS Cadangan & Mode Jaga Malam berhasil disimpan.',
            'data' => $updated,
        ]);
    }

    public function testSend(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => 'required|string|max:32',
            'message' => 'required|string|max:1000',
        ]);

        $result = $this->nightSupportService->handleInboundMessage([
            'sender_phone' => $validated['phone'],
            'message' => $validated['message'],
            'message_id' => 'ADMIN-TEST-' . time(),
        ], null, true);

        return response()->json([
            'message' => ($result['send_success'] ?? false)
                ? 'Uji coba balasan AI berhasil dikirim ke WhatsApp.'
                : 'Balasan AI berhasil disusun, namun pengiriman WA gateway gagal (cek koneksi WA Gateway).',
            'data' => $result,
        ]);
    }
}
