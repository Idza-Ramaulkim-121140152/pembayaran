<?php

namespace App\Services;

use App\Models\AreaOutageIncident;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\NotificationLog;
use App\Models\Package;
use App\Models\SiteSetting;
use App\Models\WaPendingAiReply;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppNightSupportService
{
    public const SETTING_ENABLED = 'wa_night_support_enabled';
    public const SETTING_MODE = 'wa_ai_cs_mode'; // night_only | standby_24h | delayed_fallback | off
    public const SETTING_START_HOUR = 'wa_night_support_start_hour'; // default 21 (21:00 WIB)
    public const SETTING_END_HOUR = 'wa_night_support_end_hour';     // default 8  (08:00 WIB)
    public const SETTING_COOLDOWN_MINUTES = 'wa_night_support_cooldown_minutes'; // default 30 menit
    public const SETTING_HUMAN_HANDOFF_MINUTES = 'wa_ai_cs_human_handoff_minutes'; // default 60 menit
    public const SETTING_FALLBACK_DELAY_MINUTES = 'wa_ai_cs_fallback_delay_minutes'; // default 5 menit

    public function __construct(
        protected CustomerResolutionService $customerResolver,
        protected TicketingService $ticketingService
    ) {}

    public function getConfig(): array
    {
        $enabled = SiteSetting::get(self::SETTING_ENABLED, '1') !== '0';
        $mode = (string) SiteSetting::get(self::SETTING_MODE, 'delayed_fallback');
        if (!in_array($mode, ['night_only', 'standby_24h', 'delayed_fallback', 'off'], true)) {
            $mode = 'delayed_fallback';
        }
        if (!$enabled) {
            $mode = 'off';
        }

        return [
            'enabled' => $enabled && $mode !== 'off',
            'mode' => $mode,
            'start_hour' => (int) SiteSetting::get(self::SETTING_START_HOUR, 21),
            'end_hour' => (int) SiteSetting::get(self::SETTING_END_HOUR, 8),
            'cooldown_minutes' => max(1, (int) SiteSetting::get(self::SETTING_COOLDOWN_MINUTES, 30)),
            'human_handoff_minutes' => max(5, (int) SiteSetting::get(self::SETTING_HUMAN_HANDOFF_MINUTES, 60)),
            'fallback_delay_minutes' => max(1, min(60, (int) SiteSetting::get(self::SETTING_FALLBACK_DELAY_MINUTES, 5))),
        ];
    }

    public function updateConfig(array $data): array
    {
        if (array_key_exists('mode', $data) && in_array($data['mode'], ['night_only', 'standby_24h', 'delayed_fallback', 'off'], true)) {
            SiteSetting::set(self::SETTING_MODE, $data['mode']);
            SiteSetting::set(self::SETTING_ENABLED, $data['mode'] === 'off' ? '0' : '1');
        } elseif (array_key_exists('enabled', $data)) {
            SiteSetting::set(self::SETTING_ENABLED, $data['enabled'] ? '1' : '0');
        }

        if (array_key_exists('start_hour', $data)) {
            SiteSetting::set(self::SETTING_START_HOUR, (string) max(0, min(23, (int) $data['start_hour'])));
        }
        if (array_key_exists('end_hour', $data)) {
            SiteSetting::set(self::SETTING_END_HOUR, (string) max(0, min(23, (int) $data['end_hour'])));
        }
        if (array_key_exists('cooldown_minutes', $data)) {
            SiteSetting::set(self::SETTING_COOLDOWN_MINUTES, (string) max(1, min(180, (int) $data['cooldown_minutes'])));
        }
        if (array_key_exists('human_handoff_minutes', $data)) {
            SiteSetting::set(self::SETTING_HUMAN_HANDOFF_MINUTES, (string) max(5, min(720, (int) $data['human_handoff_minutes'])));
        }
        if (array_key_exists('fallback_delay_minutes', $data)) {
            SiteSetting::set(self::SETTING_FALLBACK_DELAY_MINUTES, (string) max(1, min(60, (int) $data['fallback_delay_minutes'])));
        }

        return $this->getConfig();
    }

    public function isAiResponderActive(?Carbon $time = null): array
    {
        $cfg = $this->getConfig();
        if (!$cfg['enabled'] || $cfg['mode'] === 'off') {
            return ['active' => false, 'mode' => 'off', 'reason' => 'disabled'];
        }

        if ($cfg['mode'] === 'standby_24h') {
            return ['active' => true, 'mode' => 'standby_24h', 'reason' => 'standby_24h', 'delayed' => false];
        }

        if ($cfg['mode'] === 'delayed_fallback') {
            return [
                'active' => true,
                'mode' => 'delayed_fallback',
                'reason' => 'delayed_fallback',
                'delayed' => true,
                'delay_minutes' => $cfg['fallback_delay_minutes'],
            ];
        }

        $nightActive = $this->isNightShiftActive($time);
        return [
            'active' => $nightActive,
            'mode' => 'night_only',
            'reason' => $nightActive ? 'night_shift' : 'daytime',
            'delayed' => false,
        ];
    }

    public function recordHumanReply(string $customerPhone, ?string $customerLid = null, int $timestamp = 0): void
    {
        $handoffMinutes = max(5, (int) SiteSetting::get(self::SETTING_HUMAN_HANDOFF_MINUTES, 60));
        $candidates = array_filter([
            preg_replace('/\D/', '', $customerPhone),
            preg_replace('/\D/', '', (string) $customerLid),
        ]);

        $digits = preg_replace('/\D/', '', $customerPhone);
        if (preg_match('/^(?:62|0)(8\d+)$/', $digits, $match)) {
            $candidates[] = '0'.$match[1];
            $candidates[] = '62'.$match[1];
        }

        foreach (array_unique($candidates) as $clean) {
            if ($clean !== '') {
                WaSupportConversation::forget($clean);
                if ($timestamp > 0 && $timestamp <= now()->timestamp + 60) {
                    Cache::put("wa_cs_admin_at_{$clean}", $timestamp, 3600);
                }
                Cache::put("wa_ai_human_handoff_{$clean}", true, now()->addMinutes($handoffMinutes));
            }
        }

        if ($candidates) {
            WaPendingAiReply::query()
                ->whereIn('status', [WaPendingAiReply::STATUS_PENDING, WaPendingAiReply::STATUS_PROCESSING])
                ->where(function ($query) use ($candidates) {
                    $query->whereIn('clean_phone', $candidates)->orWhereIn('sender_lid', $candidates)
                        ->orWhereIn('sender_phone', $candidates);
                })
                ->update([
                    'status' => WaPendingAiReply::STATUS_CANCELLED_BY_HUMAN,
                    'processed_at' => now(),
                    'notes' => 'Dibatalkan karena admin membalas.',
                ]);
        }
    }

    public function getRecentLogs(int $limit = 15): array
    {
        try {
            return NotificationLog::query()
                ->whereNull('notice_id')
                ->where(function ($q) {
                    $q->where('message', 'like', '%Rumah Kita Net%')
                        ->orWhere('message', 'like', '%[AI CS]%')
                        ->orWhere('message', 'like', '%Tiket%');
                })
                ->latest('id')
                ->limit($limit)
                ->get(['id', 'customer_id', 'phone', 'message', 'status', 'error', 'created_at'])
                ->map(fn ($row) => [
                    'id' => $row->id,
                    'customer_id' => $row->customer_id,
                    'phone' => $row->phone,
                    'status' => $row->status,
                    'error' => $row->error,
                    'message_preview' => mb_substr((string) $row->message, 0, 160),
                    'created_at' => $row->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Cek apakah saat ini berada dalam rentang Mode Jaga Malam (21:00 - 08:00 WIB).
     */
    public function isNightShiftActive(?Carbon $time = null): bool
    {
        $now = $time ?: Carbon::now('Asia/Jakarta');
        $startHour = (int) SiteSetting::get(self::SETTING_START_HOUR, 21);
        $endHour = (int) SiteSetting::get(self::SETTING_END_HOUR, 8);
        $currentHour = (int) $now->hour;

        // Rentang malam: dari startHour (misal 21) sampai lewat tengah malam hingga endHour (misal 8)
        if ($startHour > $endHour) {
            return $currentHour >= $startHour || $currentHour < $endHour;
        }

        return $currentHour >= $startHour && $currentHour < $endHour;
    }

    /**
     * Memproses pesan teks masuk dari WhatsApp Gateway.
     */
    public function handleInboundMessage(array $payload, ?Carbon $mockTime = null, bool $forceTest = false): array
    {
        $senderPhone = trim((string) ($payload['sender_phone'] ?? ''));
        $senderLid = trim((string) ($payload['sender_lid'] ?? ''));
        $senderLid = preg_replace('/\D/', '', $senderLid);
        // Gateway lama menggunakan 0 + LID sebagai nomor sementara.
        if ($senderLid !== '' && $senderPhone === '0'.$senderLid) {
            $senderPhone = '';
        }
        $senderName = trim((string) ($payload['sender_name'] ?? ''));
        $messageText = trim((string) ($payload['message'] ?? ''));
        $messageId = trim((string) ($payload['message_id'] ?? ''));
        if ($messageId === 'unknown') {
            $messageId = '';
        }

        if ($senderPhone === '' && $senderLid === '') {
            return [
                'status' => 'ignored_invalid_sender',
                'message' => 'Pengirim tidak valid (tanpa nomor telepon / LID).',
            ];
        }

        if ($messageText === '') {
            return [
                'status' => 'ignored_empty_message',
                'message' => 'Isi pesan kosong.',
            ];
        }

        // 0. Cek apakah pengirim adalah Owner / Admin / Teknisi yang memanggil AI Copilot 24/7
        try {
            $copilot = app(AiWaCopilotService::class);
            $authorizedSender = $copilot->resolveAuthorizedSender($senderPhone ?: $senderLid);
            if ($authorizedSender && $copilot->isCopilotCommand($messageText)) {
                return $copilot->handleMessage($senderPhone ?: $senderLid, $messageText, $authorizedSender, !$forceTest);
            }
        } catch (\Throwable $e) {
            Log::warning('WhatsAppNightSupport Copilot check error: ' . $e->getMessage());
        }

        // 1. Cek mode operasional AI CS (Malam saja vs CS Cadangan 24 Jam vs Off)
        $responderState = $this->isAiResponderActive($mockTime);
        if (!$forceTest && !$responderState['active']) {
            if ($responderState['reason'] === 'disabled') {
                return [
                    'status' => 'ignored_disabled',
                    'message' => 'Fitur AI CS Cadangan / Mode Jaga Malam sedang dinonaktifkan oleh admin.',
                ];
            }

            Log::info("WhatsAppNightSupport: Pesan dari {$senderPhone} diabaikan karena mode night_only aktif di luar jam malam.");
            return [
                'status' => 'ignored_daytime',
                'message' => 'Mode Jaga Malam nonaktif pada jam operasional CS manusia. Aktifkan mode CS Cadangan 24 Jam jika ingin AI membalas kapan saja.',
            ];
        }

        $cleanPhone = preg_replace('/\D/', '', $senderPhone ?: $senderLid);

        // 1b. Cek apakah pelanggan sedang mengkonfirmasi aksi self-service (misal: YA untuk restart ONT)
        if (!($responderState['delayed'] ?? false) && $cleanPhone !== '' && Cache::has("wa_ai_pending_action_{$cleanPhone}")) {
            $pendingAction = Cache::get("wa_ai_pending_action_{$cleanPhone}");
            $lowerTrim = mb_strtolower(trim($messageText));
            if (in_array($lowerTrim, ['ya', 'ya restart', 'iya', 'oke', 'ok', 'lanjut', 'boleh'], true)) {
                Cache::forget("wa_ai_pending_action_{$cleanPhone}");
                $pendingCustomer = !empty($pendingAction['customer_id']) ? Customer::find($pendingAction['customer_id']) : null;
                if ($pendingCustomer && ($pendingAction['action'] ?? '') === 'reboot_ont') {
                    $exec = app(AiLiveDiagnosticsService::class)->rebootCustomerOnt($pendingCustomer, 'whatsapp_ai_customer');
                    $replyText = ($exec['ok'] ?? false)
                        ? "🔄 *Restart Router Dijalankan*\n\nHalo Kak *{$pendingCustomer->name}*, {$exec['message']}\n\nJika setelah 3 menit internet masih bermasalah, silakan kabari kami kembali ya Kak 🙏"
                        : "⚠️ Halo Kak *{$pendingCustomer->name}*, {$exec['message']}";
                    $sendSuccess = $this->sendWhatsAppReply($senderPhone ?: $senderLid, $replyText, $pendingCustomer->id);

                    return [
                        'status' => 'self_service_executed',
                        'action' => 'reboot_ont',
                        'ok' => (bool) ($exec['ok'] ?? false),
                        'customer_id' => $pendingCustomer->id,
                        'send_success' => $sendSuccess,
                        'reply_text' => $replyText,
                    ];
                }
            } elseif (in_array($lowerTrim, ['tidak', 'batal', 'jangan', 'no'], true)) {
                Cache::forget("wa_ai_pending_action_{$cleanPhone}");
            }
        }

        // 1c. Self-service Ganti Password WiFi langsung via WA (format: GANTI WIFI <password_baru>)
        if (preg_match('/^(?:ganti|ubah)\s+(?:(?:password|sandi)\s+)?wifi\s+(\S+)$/i', trim($messageText), $wifiMatches)) {
            if ($responderState['delayed'] ?? false) {
                // Jangan simpan atau teruskan kata sandi ke model.
                $messageText = 'Saya perlu bantuan admin untuk mengganti kata sandi WiFi.';
            } else {
                $wifiCustomer = $this->resolveCustomer($senderPhone, $senderLid, $senderName);
                if ($wifiCustomer) {
                    $newPass = trim($wifiMatches[1]);
                    $wifiExec = app(AiLiveDiagnosticsService::class)->changeCustomerWifiPassword($wifiCustomer, $newPass, 'whatsapp_ai_customer');
                    $replyText = ($wifiExec['ok'] ?? false)
                        ? "✅ *Password WiFi Diperbarui*\n\nHalo Kak *{$wifiCustomer->name}*, {$wifiExec['message']}"
                        : "⚠️ Halo Kak *{$wifiCustomer->name}*, {$wifiExec['message']}";
                    $sendSuccess = $this->sendWhatsAppReply($senderPhone ?: $senderLid, $replyText, $wifiCustomer->id);

                    return [
                        'status' => 'self_service_executed',
                        'action' => 'change_wifi_password',
                        'ok' => (bool) ($wifiExec['ok'] ?? false),
                        'customer_id' => $wifiCustomer->id,
                        'send_success' => $sendSuccess,
                        'reply_text' => $replyText,
                    ];
                }
            }
        }

        // Pesan baru setelah balasan admin atau AI memulai waktu tunggu baru.
        if (!$forceTest && ($responderState['delayed'] ?? false)) {
            if ($cleanPhone === '') {
                return ['status' => 'ignored_invalid_sender'];
            }

            $delayMinutes = $responderState['delay_minutes'];
            $now = ($mockTime ?: now())->copy();
            // Gateway dapat meneruskan event message dan message_create secara bersamaan.
            $eventTime = (int) ($payload['timestamp'] ?? 0);
            if ($eventTime > 0 && $eventTime < $now->timestamp - 3600) {
                return ['status' => 'ignored_stale_message'];
            }
            $aliases = array_filter([$cleanPhone, $senderLid]);
            $alreadyAnswered = static function () use ($eventTime, $aliases): bool {
                foreach ($aliases as $alias) {
                    if ($eventTime > 0 && (int) Cache::get("wa_cs_admin_at_{$alias}", 0) >= $eventTime) {
                        return true;
                    }
                }

                return false;
            };
            if ($alreadyAnswered()) {
                return ['status' => 'cancelled_by_human'];
            }
            $queueKey = $senderLid ?: $cleanPhone;
            $pending = Cache::lock("wa_ai_queue_{$queueKey}", 15)->block(5, function () use (
                $cleanPhone, $senderLid, $senderPhone, $senderName, $messageText, $messageId, $now, $delayMinutes
            ) {
                if ($messageId !== '') {
                    $duplicate = WaPendingAiReply::where('clean_phone', $cleanPhone)
                        ->where('message_id', $messageId)->first();
                    if ($duplicate) {
                        return $duplicate;
                    }
                }
                $existing = WaPendingAiReply::query()
                    ->where('status', WaPendingAiReply::STATUS_PENDING)
                    ->where('reply_due_at', '>=', $now->copy()->subHour())
                    ->where(function ($query) use ($cleanPhone, $senderLid) {
                        $query->where('clean_phone', $cleanPhone)->orWhere('sender_phone', $cleanPhone);
                        if ($senderLid !== '') {
                            $query->orWhere('sender_lid', $senderLid);
                        }
                    })
                    ->latest('id')
                    ->first();

                if ($existing) {
                    $merged = WaPendingAiReply::whereKey($existing->id)
                        ->where('status', WaPendingAiReply::STATUS_PENDING)
                        ->update([
                            'message' => $existing->message . "\n" . $messageText,
                            'sender_phone' => $existing->sender_phone ?: ($senderPhone ?: null),
                            'sender_lid' => $existing->sender_lid ?: ($senderLid ?: null),
                            'message_id' => $messageId ?: $existing->message_id,
                        ]);
                    if ($merged) {
                        return $existing;
                    }
                }

                return WaPendingAiReply::create([
                    'sender_phone' => $senderPhone ?: null,
                    'sender_lid' => $senderLid ?: null,
                    'clean_phone' => $cleanPhone,
                    'sender_name' => $senderName ?: null,
                    'message' => $messageText,
                    'message_id' => $messageId ?: null,
                    'status' => WaPendingAiReply::STATUS_PENDING,
                    'received_at' => $now,
                    'reply_due_at' => $now->copy()->addMinutes($delayMinutes),
                ]);
            });

            // Resolusi LID dapat menunda webhook masuk sampai sesudah admin membalas.
            if ($pending->wasRecentlyCreated && $alreadyAnswered()) {
                WaPendingAiReply::whereKey($pending->id)
                    ->where('status', WaPendingAiReply::STATUS_PENDING)
                    ->update(['status' => WaPendingAiReply::STATUS_CANCELLED_BY_HUMAN,
                        'processed_at' => now(), 'notes' => 'Admin sudah membalas sebelum webhook tiba.']);

                return ['status' => 'cancelled_by_human'];
            }

            return [
                'status' => 'queued_for_delayed_ai',
                'pending_id' => $pending->id,
                'delay_minutes' => $delayMinutes,
                'reply_due_at' => $pending->reply_due_at?->toIso8601String(),
                'message' => "Menunggu balasan CS manusia selama {$delayMinutes} menit. Jika belum dibalas, AI akan membalas otomatis.",
            ];
        }

        // 2. Cek apakah CS manusia baru saja membalas pelanggan ini (Human Handoff)
        if (!$forceTest && $cleanPhone !== '' && Cache::has("wa_ai_human_handoff_{$cleanPhone}")) {
            return [
                'status' => 'ignored_human_handoff',
                'message' => 'CS manusia sedang menangani percakapan dengan nomor ini. AI menjeda balasan otomatis.',
            ];
        }

        // 3. Cek anti-spam cooldown atomik per nomor HP
        $cooldownKey = "wa_night_cooldown_{$cleanPhone}";
        $cooldownMinutes = max(1, (int) SiteSetting::get(self::SETTING_COOLDOWN_MINUTES, 30));

        if (!$forceTest && $cleanPhone !== '' && !Cache::add($cooldownKey, true, now()->addMinutes($cooldownMinutes))) {
            Log::info("WhatsAppNightSupport: Cooldown aktif untuk {$cleanPhone}. Pesan dicatat tanpa membalas ulang spam.");
            return [
                'status' => 'cooldown_active',
                'message' => 'Pesan diterima, bot sedang dalam masa jeda (cooldown) untuk nomor ini agar tidak spam.',
                'cooldown_minutes' => $cooldownMinutes,
            ];
        }

        $result = $this->respondToCustomer($senderPhone, $senderLid, $senderName, $messageText, $responderState['mode']);
        if (!$forceTest && !$result['send_success'] && $cleanPhone !== '') {
            Cache::forget($cooldownKey);
        }

        return $result;
    }

    private function respondToCustomer(
        string $senderPhone,
        string $senderLid,
        string $senderName,
        string $messageText,
        string $mode,
        ?WaPendingAiReply $pending = null
    ): array {
        $cleanPhone = preg_replace('/\D/', '', $senderPhone ?: $senderLid);
        // 4. Identifikasi Pelanggan via CustomerResolutionService & kumpulkan konteks nyata DB + Live Diagnostics
        // Nama profil WhatsApp saja tidak membuktikan kepemilikan akun.
        $customer = $this->resolveCustomer($senderPhone, $senderLid, $pending ? '' : $senderName);
        $customerDisplayName = $customer?->name ?: 'Kak';
        $ids = array_filter([$cleanPhone, $senderLid]);
        $sales = WaSupportConversation::wantsPackages($messageText);
        $context = $this->gatherCustomerContext($customer, $sales);
        $support = $mode === 'delayed_fallback'
            ? WaSupportConversation::plan($ids, $customer, $messageText, $context)
            : null;

        $contextReason = 'guest';
        $complaint = null;
        $ticketNumber = null;
        $aiAnalysis = null;

        if ($customer && ($context['is_service_isolated'] ?? false)) {
            $contextReason = 'isolated';
        } elseif ($customer && !empty($context['area_outage'])) {
            $contextReason = 'area_outage';
        } else {
            if ($customer) {
                $contextReason = 'individual_ticket';
            }
        }

        // 5. Jika AI terkonfigurasi, analisis niat & ringkasan gejala terlebih dahulu
        $aiAnalysis = $support ? null : $this->analyzeWithAi(
            $customerDisplayName,
            $messageText,
            $context,
            $contextReason,
            $mode
        );

        if ($pending && !$this->canStillReply($pending)) {
            return ['status' => 'cancelled', 'send_success' => false];
        }

        if (!$sales && preg_match('/\b(?:paket|mbps|upgrade|promo)\b|Rp\.?\s*\d/iu', (string) ($aiAnalysis['reply_message'] ?? ''))
            && (!preg_match('/\b(?:tagihan|invoice|bayar)\b/iu', $messageText)
                || preg_match('/mbps|promo|upgrade/iu', $aiAnalysis['reply_message']))) {
            $aiAnalysis = ['needs_ticket' => false];
        }

        $hasModelReply = is_string($aiAnalysis['reply_message'] ?? null)
            && trim($aiAnalysis['reply_message']) !== '';
        if ($pending && !$support && !$hasModelReply) {
            Log::warning('WA CS memakai pesan cadangan', ['pending_id' => $pending->id, 'provider' => $this->aiProvider()]);
        }

        // 6. Buat Tiket Komplain Formal hanya jika bukan isolir/gangguan massal area & bukan sekadar tanya paket
        $diag = $context['live_diagnostics'] ?? [];
        $diagCode = $diag['diagnosis_code'] ?? null;
        $computedPriority = $aiAnalysis['priority'] ?? null;
        if (in_array($diagCode, ['optical_rx_critical', 'ont_offline'], true)) {
            $computedPriority = 'high';
        }

        $previousTicket = $support['state']['ticket_id'] ?? null;
        if ($previousTicket && $customer && $support['ticket']) {
            $complaint = Complaint::where('customer_id', $customer->id)
                ->whereNull('closed_at')->whereNull('resolved_at')->find($previousTicket);
            if ($complaint) {
                $this->ticketingService->logEvent($complaint, 'comment', $messageText, true, null);
            }
        }

        $shouldCreateTicket = !$complaint && !$sales && $customer
            && $contextReason === 'individual_ticket'
            && ($support['ticket'] ?? ($aiAnalysis['needs_ticket'] ?? !$pending));

        if ($shouldCreateTicket) {
            $symptomWithDiag = trim((string) ($aiAnalysis['symptom_summary'] ?? ''));
            if (!empty($diag['diagnosis_summary'])) {
                $symptomWithDiag = ($symptomWithDiag !== '' ? $symptomWithDiag . ' | ' : '')
                    . 'Live Cek: ' . $diag['diagnosis_summary'];
            }
            $complaint = $this->createComplaintTicket(
                $customer,
                $messageText,
                $senderPhone,
                $computedPriority,
                $aiAnalysis['category'] ?? null,
                $symptomWithDiag !== '' ? $symptomWithDiag : null
            );
            $ticketNumber = $complaint->ticket_number ?? ('TCK-' . $complaint->id);
        }

        if ($pending && ($support['handoff'] ?? false)) {
            return ['status' => 'needs_admin', 'send_success' => false];
        }

        // 7. Susun Pesan Respon Cerdas berbasis Konteks Pelanggan & Live Diagnostics
        $replyMessage = $support['reply'] ?? $this->buildContextAwareReply(
            $customerDisplayName,
            $messageText,
            $ticketNumber,
            $customer,
            $context,
            $contextReason,
            $aiAnalysis,
            $mode
        );

        if ($support && $ticketNumber) {
            $support['state']['ticket_id'] = $complaint->id;
            $replyMessage .= " Nomor laporan Kakak #{$ticketNumber}.";
        }

        // Tawarkan remote reboot otomatis jika ONT online & perlu restart (bukan kasus redaman kritis/LOS)
        if (!$pending && $customer
            && $cleanPhone !== ''
            && $contextReason === 'individual_ticket'
            && ($diag['can_remote_reboot'] ?? false) === true
            && in_array($diagCode, ['pppoe_down_ont_online', 'healthy_online', 'high_connected_devices'], true)
            && ($aiAnalysis['needs_ticket'] ?? true) !== false
        ) {
            Cache::put("wa_ai_pending_action_{$cleanPhone}", [
                'action' => 'reboot_ont',
                'customer_id' => $customer->id,
            ], now()->addMinutes(10));

            $replyMessage .= "\n\n🔄 *Bantuan Cepat:* Router Anda terpantau terjangkau dari sistem kami. Balas *YA* jika Anda ingin saya bantu restart router Anda dari jarak jauh sekarang.";
        }

        if ($pending && !$this->canStillReply($pending)) {
            return ['status' => 'cancelled', 'send_success' => false];
        }

        // 8. Kirim balasan ke nomor WhatsApp pelanggan
        $targetPhone = $senderLid && (!$senderPhone || $senderPhone === '0'.$senderLid)
            ? $senderLid.'@lid' : $senderPhone;
        $sendSuccess = $this->sendWhatsAppReply($targetPhone, $replyMessage, $customer?->id);

        if ($pending && $support && $sendSuccess && $this->canStillReply($pending)) {
            WaSupportConversation::save($ids, $support['state']);
        }

        return [
            'status' => 'replied',
            'guided' => $support !== null,
            'model_reply' => $hasModelReply,
            'mode' => $mode,
            'customer_id' => $customer?->id,
            'customer_name' => $customerDisplayName,
            'ticket_id' => $complaint?->id,
            'ticket_number' => $ticketNumber,
            'context_reason' => $contextReason,
            'ai_used' => $aiAnalysis !== null,
            'send_success' => $sendSuccess,
            'reply_text' => $replyMessage,
            'reply_preview' => mb_substr($replyMessage, 0, 150) . '...',
        ];
    }

    /**
     * Resolusi profil pelanggan berdasarkan nomor telepon, LID, atau display name.
     */
    protected function resolveCustomer(string $phone, string $lid, string $name): ?Customer
    {
        // Cari via nomor telepon
        if ($phone !== '' && !$this->customerResolver->isLid($phone)) {
            $cust = $this->customerResolver->findCustomerByPhone($phone);
            // Pencocokan sebagian nomor untuk bukti transfer tidak cukup untuk CS.
            $national = static fn ($value) => preg_replace('/^(?:62|0)/', '', preg_replace('/\D/', '', (string) $value));
            if ($cust && $national($cust->phone) === $national($phone)) {
                if ($lid !== '') {
                    $this->customerResolver->rememberCustomerLid($cust->id, $lid);
                }
                return $cust;
            }
        }

        // Cari via LID
        if ($lid !== '') {
            $cust = $this->customerResolver->findCustomerByLid($lid);
            if ($cust) return $cust;
        }

        if ($phone !== '' && $this->customerResolver->isLid($phone)) {
            $cust = $this->customerResolver->findCustomerByLid($phone);
            if ($cust) return $cust;
        }

        // Cari via Nama Profile WA jika unik
        if ($name !== '') {
            $cust = $this->customerResolver->findCustomerByName($name);
            if ($cust) return $cust;
        }

        return null;
    }

    /**
     * Kumpulkan konteks nyata pelanggan dari database (isolir, tagihan, gangguan area, ONT).
     */
    protected function gatherCustomerContext(?Customer $customer, bool $sales = false): array
    {
        $packages = [];
        try {
            $packages = !$sales ? [] : Package::publicRegistration()
                ->where('name', 'not like', '%test%')
                ->where('name', 'not like', '%khusus%')
                ->orderBy('price')
                ->limit(3)
                ->get(['name', 'speed', 'price'])
                ->map(fn ($p) => [
                    'name' => $p->name,
                    'speed' => $p->speed,
                    'price' => (int) $p->price,
                ])
                ->all();
        } catch (\Throwable) {
        }

        if (!$customer) {
            return [
                'is_service_isolated' => false,
                'due_date' => null,
                'unpaid_invoice' => null,
                'area_outage' => null,
                'onu_status' => null,
                'packages' => $packages,
            ];
        }

        $unpaidInvoiceData = null;
        try {
            $unpaidInvoice = Invoice::query()
                ->where('customer_id', $customer->id)
                ->whereIn('status', ['unpaid', 'pending', 'overdue'])
                ->latest('id')
                ->first();

            if ($unpaidInvoice) {
                $unpaidInvoiceData = [
                    'id' => $unpaidInvoice->id,
                    'amount' => (int) $unpaidInvoice->amount,
                    'due_date' => $unpaidInvoice->due_date?->format('Y-m-d'),
                    'invoice_url' => $unpaidInvoice->invoice_link
                        ? url('/invoice/' . $unpaidInvoice->invoice_link)
                        : null,
                ];
            }
        } catch (\Throwable) {
        }

        $areaOutageData = null;
        try {
            if (!empty($customer->area_code)) {
                $incident = AreaOutageIncident::query()
                    ->where('area_code', $customer->area_code)
                    ->whereNull('resolved_at')
                    ->whereIn('status', ['alerted', 'in_progress', 'investigating', 'open'])
                    ->latest('id')
                    ->first();

                if ($incident) {
                    $areaOutageData = [
                        'id' => $incident->id,
                        'area_code' => $incident->area_code,
                        'status' => $incident->status,
                        'incident_type_label' => $incident->incident_type_label ?? $incident->incident_type,
                        'notes' => $incident->incident_notes,
                    ];
                }
            }
        } catch (\Throwable) {
        }

        $onuStatusData = null;
        try {
            if ($customer->olt_onu_id && method_exists($customer, 'oltOnu')) {
                $onu = $customer->oltOnu()->first();
                if ($onu) {
                    $onuStatusData = [
                        'status' => $onu->status ?? null,
                        'rx_power' => $onu->rx_power ?? null,
                    ];
                }
            }
        } catch (\Throwable) {
        }

        $liveDiagnostics = null;
        try {
            $liveDiagnostics = app(AiLiveDiagnosticsService::class)->diagnoseCustomer($customer);
        } catch (\Throwable) {
        }

        return [
            'is_service_isolated' => (bool) $customer->is_service_isolated,
            'due_date' => $customer->due_date?->format('Y-m-d'),
            'area_code' => $customer->area_code,
            'odp' => $customer->resolved_odp_name ?? $customer->odp,
            'unpaid_invoice' => $unpaidInvoiceData,
            'area_outage' => $areaOutageData,
            'onu_status' => $onuStatusData,
            'live_diagnostics' => $liveDiagnostics,
            'packages' => $packages,
        ];
    }

    public function aiProvider(): string
    {
        return (string) config('services.wa_night_support_webhook.provider', 'openrouter');
    }

    private function openAiKey(): string
    {
        $settings = app(PaymentVerificationConfigService::class)->getConfig();

        return trim((string) (($settings['openai_api_key'] ?? '') ?: config('services.openai.api_key')));
    }

    public function aiConfigured(): bool
    {
        return match ($this->aiProvider()) {
            'openai' => $this->openAiKey() !== '',
            'openrouter' => app(OpenRouterService::class)->isConfigured(),
            default => false,
        };
    }

    /**
     * Panggil model CS untuk klasifikasi gejala & susun balasan kontekstual berbasis fakta DB.
     */
    protected function analyzeWithAi(
        string $customerName,
        string $messageText,
        array $context,
        string $contextReason,
        string $mode = 'night_only'
    ): ?array {
        try {
            if (!$this->aiConfigured()) {
                return null;
            }

            $roleDesc = $mode !== 'night_only'
                ? 'Anda adalah Asisten CS AI Cadangan 24 Jam ISP Rumah Kita Net yang membantu pelanggan saat CS utama sibuk/belum membalas.'
                : 'Anda adalah CS AI Mode Jaga Malam ISP Rumah Kita Net (pukul 21:00-08:00 WIB).';

            $prompt = $roleDesc . ' '
                . "Analisis pesan pelanggan dan fakta database berikut, lalu kembalikan JSON valid saja (tanpa markdown):\n"
                . '{"category":"gangguan|tagihan|lainnya","priority":"high|medium|low","needs_ticket":true,"symptom_summary":"ringkasan gejala 1 kalimat untuk teknisi/admin","reply_message":"balasan WhatsApp ramah dalam Bahasa Indonesia"} '
                . "\nAturan ketat:\n"
                . "1. Jika context_reason == 'isolated', jelaskan bahwa layanan sedang dalam status ISOLIR/terbatas karena tagihan belum lunas, sebutkan nominal & link invoice dari konteks jika ada, set needs_ticket=false, dan JANGAN menyuruh restart modem.\n"
                . "2. Jika context_reason == 'area_outage', jelaskan bahwa di area pelanggan memang terdeteksi gangguan massal aktif dan tim sedang menanganinya, set needs_ticket=false.\n"
                . "3. Jawab singkat, empatik, maksimal 3 kalimat dan satu pertanyaan. Hanya bahas paket bila diminta secara eksplisit dan ada daftar packages. Keluhan selalu didahulukan. Jangan mengarang status atau janji.\n"
                . "4. Jika context_reason == 'individual_ticket' dan memang keluhan gangguan/teknis, periksa 'live_diagnostics': jika diagnosis_code == 'optical_rx_critical' sebutkan bahwa sinyal optik terdeteksi lemah/putus sehingga JANGAN suruh restart modem dan beritahu teknisi segera mengecek kabel; selain itu berikan panduan cek lampu LOS/restart modem singkat.\n"
                . "5. Jangan meminta kata sandi. Arahkan perubahan WiFi ke admin.\n"
                . "6. Gunakan HANYA data/angka/link yang ada di konteks.\n"
                . "\nData: " . json_encode([
                    'customer_name' => $customerName,
                    'mode' => $mode,
                    'context_reason' => $contextReason,
                    'message' => $messageText,
                    'context' => $context,
                ], JSON_UNESCAPED_UNICODE);

            if ($this->aiProvider() === 'openai') {
                $response = Http::timeout(25)->withToken($this->openAiKey())
                    ->post('https://api.openai.com/v1/chat/completions', [
                        'model' => config('services.wa_night_support_webhook.model'),
                        'response_format' => ['type' => 'json_object'],
                        'messages' => [['role' => 'user', 'content' => $prompt]],
                    ]);
                $data = json_decode((string) $response->json('choices.0.message.content'), true);

                return $response->successful() && is_array($data) && is_string($data['reply_message'] ?? null)
                    ? $data : null;
            }

            $res = app(OpenRouterService::class)->chatJson($prompt, 'wa_night_support', [
                'timeout' => 14,
                'max_tokens' => 600,
            ]);

            if ($res['ok'] && is_array($res['data'])) {
                return $res['data'];
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * Otomatis membuat tiket keluhan di database complaints dengan SLA prioritas.
     */
    protected function createComplaintTicket(
        Customer $customer,
        string $message,
        string $phone,
        ?string $aiPriority = null,
        ?string $aiCategory = null,
        ?string $symptomSummary = null
    ): Complaint {
        $lowerMsg = strtolower($message);
        $isHighPriority = str_contains($lowerMsg, 'los') ||
            str_contains($lowerMsg, 'merah') ||
            str_contains($lowerMsg, 'putus') ||
            str_contains($lowerMsg, 'mati total') ||
            str_contains($lowerMsg, 'modem mati');

        $priority = in_array($aiPriority, ['high', 'medium', 'low'], true)
            ? $aiPriority
            : ($isHighPriority ? 'high' : 'medium');
        $category = in_array($aiCategory, ['gangguan', 'tagihan', 'lainnya'], true)
            ? $aiCategory
            : 'gangguan';
        $now = now();

        $formattedMessage = $symptomSummary
            ? "[Ringkasan AI: {$symptomSummary}]\n\nPesan asli pelanggan:\n{$message}"
            : $message;

        /** @var Complaint $complaint */
        $complaint = Complaint::create([
            'customer_id' => $customer->id,
            'subject' => "[Jaga Malam WA] Komplain dari {$customer->name}",
            'message' => $formattedMessage,
            'category' => $category,
            'status' => 'pending',
            'priority' => $priority,
            'opened_at' => $now,
            'last_activity_at' => $now,
        ]);

        try {
            // Terapkan aturan SLA
            $this->ticketingService->applySla($complaint);

            // Log event tiket
            $this->ticketingService->logEvent(
                $complaint,
                'comment',
                "Tiket dibuat secara otomatis oleh CS melalui keluhan WhatsApp ({$phone}).",
                true,
                null,
                ['source' => 'whatsapp_night_support', 'priority' => $priority]
            );
        } catch (\Throwable $e) {
            Log::warning("WhatsAppNightSupport: Gagal apply SLA/event: " . $e->getMessage());
        }

        return $complaint;
    }

    protected function buildContextAwareReply(
        string $customerName,
        string $messageText,
        ?string $ticketNumber,
        ?Customer $customer,
        array $context,
        string $contextReason,
        ?array $aiAnalysis,
        string $mode = 'night_only'
    ): string {
        if ($contextReason === 'isolated') {
            $invoice = $context['unpaid_invoice'] ?? null;
            $invoiceText = $invoice
                ? "💳 *Tagihan Belum Lunas:* Rp " . number_format((float) $invoice['amount'], 0, ',', '.')
                    . (!empty($invoice['invoice_url']) ? "\n🔗 *Link Pembayaran:* {$invoice['invoice_url']}" : '') . "\n\n"
                : '';

            $aiBody = trim((string) ($aiAnalysis['reply_message'] ?? ''));
            if ($aiBody !== '') {
                return "Halo Kak *{$customerName}* 🌙\n\n{$aiBody}"
                    . ($invoiceText !== '' && !str_contains($aiBody, 'http') ? "\n\n{$invoiceText}" : '');
            }

            return "Halo Kak *{$customerName}*, salam hangat dari *Rumah Kita Net* 🌙\n\n"
                . "Setelah kami cek otomatis di sistem, koneksi Anda saat ini sedang dalam status *TERISOLIR sementara* karena ada tagihan yang melewati jatuh tempo.\n\n"
                . $invoiceText
                . "Jika pembayaran sudah dilakukan, layanan akan otomatis aktif kembali dalam beberapa menit setelah pembayaran terkonfirmasi.\n"
                . "Apabila sudah bayar namun masih terkendala, silakan kirimkan bukti transfernya di chat ini agar dicek sistem ya Kak 🙏";
        }

        if ($contextReason === 'area_outage') {
            $outage = $context['area_outage'];
            $areaLabel = $outage['area_code'] ?? 'wilayah Anda';
            $notes = !empty($outage['notes']) ? "\n📝 *Catatan NOC:* {$outage['notes']}" : '';
            $aiBody = trim((string) ($aiAnalysis['reply_message'] ?? ''));
            if ($aiBody !== '') {
                return "Halo Kak *{$customerName}* 🌙\n\n{$aiBody}";
            }

            return "Halo Kak *{$customerName}*, salam hangat dari *Rumah Kita Net* 🌙\n\n"
                . "Kami informasikan bahwa di area *{$areaLabel}* saat ini sedang terdeteksi *gangguan jaringan massal* ({$outage['incident_type_label']}).{$notes}\n\n"
                . "Tim teknis kami sudah mencatat insiden area ini dan akan segera melakukan penanganan serta update berkala.\n"
                . "Mohon maaf atas ketidaknyamanannya, terima kasih banyak atas kesabaran Kakak 🙏✨";
        }

        $aiBody = trim((string) ($aiAnalysis['reply_message'] ?? ''));
        if ($aiBody !== '') {
            $ticketSuffix = $ticketNumber
                ? ($mode !== 'night_only'
                    ? "\n\n🎫 *No. Tiket:* #{$ticketNumber} (Sudah masuk antrean tim CS & teknisi kami)"
                    : "\n\n🎫 *No. Tiket:* #{$ticketNumber} (Menunggu tindak lanjut tim mulai pukul 08:00 WIB)")
                : '';
            return $aiBody . ($ticketNumber && str_contains($aiBody, (string) $ticketNumber) ? '' : $ticketSuffix);
        }

        if ($mode === 'delayed_fallback') {
            return $customer
                ? "Maaf, Kak {$customerName}. Boleh dijelaskan sedikit lagi agar kami bisa membantu dengan tepat?"
                : 'Maaf, Kak. Boleh tahu langganan internetnya atas nama siapa?';
        }

        if ($mode === 'standby_24h' && !$this->isNightShiftActive()) {
            $ticketLine = $ticketNumber
                ? "✅ Laporan Anda sudah kami catat dengan *No. Tiket:* #{$ticketNumber}.\n\n"
                : '';

            return "Halo Kak *{$customerName}*, saya Asisten CS AI *Rumah Kita Net* 🤖\n\n"
                . "Terima kasih telah menghubungi kami. Saya bantu terlebih dahulu sambil menunggu balasan admin ya Kak.\n\n"
                . $ticketLine
                . "Jika mengalami kendala koneksi, silakan cek lampu indikator *LOS* pada modem (jika merah berkedip artinya kabel optik bermasalah) atau coba restart modem 15 detik. Tim kami akan segera menindaklanjuti pesan Kakak. 🙏";
        }

        return $this->buildNightResponse($customerName, $messageText, $ticketNumber, $customer);
    }

    /**
     * Membangun teks balasan ramah, profesional, dan memberikan panduan mandiri sementara.
     */
    public function buildNightResponse(
        string $customerName,
        string $messageText,
        ?string $ticketNumber = null,
        ?Customer $customer = null
    ): string {
        $greeting = "Halo Kak *{$customerName}*, salam hangat dari *Rumah Kita Net* 🌙\n\n";

        $offHoursNotice = "Terima kasih telah menghubungi kami. Kami menginformasikan bahwa saat ini layanan Customer Service manusia kami sedang *offline* di luar jam kerja operasional (Jam aktif CS & teknisi kami: *08:00 - 21:00 WIB*).\n\n";

        $ticketInfo = "";
        if ($ticketNumber) {
            $ticketInfo = "✅ *Keluhan Anda telah kami catat dalam antrean tiket prioritas:*\n"
                . "🎫 *No. Tiket:* #{$ticketNumber}\n"
                . "📌 *Status:* Menunggu Konfirmasi Pagi\n\n";
        }

        $troubleshooting = "🛠️ *Langkah Pengecekan Mandiri Sementara:*\n"
            . "1. *Cek Lampu LOS:* Periksa lampu indikator *LOS* pada modem/router. Jika lampu merah menyala atau berkedip, terdapat kendala fisik pada kabel fiber optik.\n"
            . "2. *Cek Fisik Kabel:* Pastikan kabel fiber optik tipis (warna kuning/hitam) tidak tertekuk tajam, tertindih, atau terlepas dari port biru modem.\n"
            . "3. *Restart Modem:* Coba cabut adaptor daya modem selama 15 detik, lalu colokkan kembali untuk memperbarui koneksi sinyal.\n\n";

        $closing = "Jika kendala masih belum teratasi setelah langkah di atas, tim CS & teknisi lapangan kami akan segera menindaklanjuti tiket Anda mulai pukul *08:00 WIB* besok pagi.\n\n"
            . "Mohon maaf atas ketidaknyamanan waktu istirahat Anda. Terima kasih banyak atas kesabaran dan pengertiannya! 🙏✨";

        return $greeting . $offHoursNotice . $ticketInfo . $troubleshooting . $closing;
    }

    /**
     * Mengirim balasan WhatsApp melalui WA gateway.
     */
    protected function sendWhatsAppReply(string $phone, string $message, ?int $customerId = null): bool
    {
        try {
            $gateway = app(WhatsAppGatewayService::class);
            $response = str_ends_with($phone, '@lid')
                ? $gateway->post('/send-lid', ['phone' => $phone, 'message' => $message])
                : $gateway->send($phone, $message, null, 30);

            $json = $response->json();
            $success = $response->successful() && ($json['success'] ?? false) === true;

            NotificationLog::create([
                'customer_id' => $customerId,
                'phone' => $phone,
                'message' => $message,
                'notice_id' => null,
                'status' => $success ? 'sent' : 'failed',
                'error' => $success ? null : ($json['error'] ?? 'Gagal kirim via gateway'),
            ]);

            return $success;
        } catch (\Throwable $e) {
            Log::error("WhatsAppNightSupport: Gagal kirim balasan WA ke {$phone}: " . $e->getMessage());
            try {
                NotificationLog::create([
                    'customer_id' => $customerId,
                    'phone' => $phone,
                    'message' => $message,
                    'notice_id' => null,
                    'status' => 'failed',
                    'error' => mb_substr($e->getMessage(), 0, 500),
                ]);
            } catch (\Throwable) {
            }
            return false;
        }
    }

    public function queueHealth(): array
    {
        $last = Cache::get('wa_cs_worker_at');
        $latest = WaPendingAiReply::latest('id')->first(['received_at']);
        $processed = WaPendingAiReply::whereNotNull('processed_at')->latest('processed_at')->first(['notes']);

        return [
            'provider' => $this->aiProvider(),
            'configured' => $this->aiConfigured(),
            'worker_recent' => $last && now()->timestamp - $last < 180,
            'last_worker_wib' => $last ? Carbon::createFromTimestamp($last, 'Asia/Jakarta')->format('d/m H:i:s') : null,
            'last_inbound_wib' => $latest?->received_at?->timezone('Asia/Jakarta')->format('d/m H:i:s'),
            'waiting' => WaPendingAiReply::where('status', WaPendingAiReply::STATUS_PENDING)->count(),
            'overdue' => WaPendingAiReply::where('status', WaPendingAiReply::STATUS_PENDING)
                ->where('reply_due_at', '<', now()->subMinutes(2))->count(),
            'last_result' => $processed?->notes,
        ];
    }

    private function canStillReply(WaPendingAiReply $item): bool
    {
        return $this->getConfig()['mode'] === 'delayed_fallback'
            && $item->fresh()?->status === WaPendingAiReply::STATUS_PROCESSING;
    }

    public function processDueDelayedReplies(?Carbon $now = null): array
    {
        $cutoff = $now ?: now();
        Cache::put('wa_cs_worker_at', now()->timestamp, 86400);
        // Jangan kirim ulang otomatis bila proses terhenti setelah WA menerima permintaan.
        WaPendingAiReply::where('status', WaPendingAiReply::STATUS_PROCESSING)
            ->where('updated_at', '<', now()->subMinutes(15))
            ->update(['status' => WaPendingAiReply::STATUS_SKIPPED, 'processed_at' => $cutoff,
                'notes' => 'Proses terputus. Periksa chat sebelum membalas manual.']);
        WaPendingAiReply::where('status', WaPendingAiReply::STATUS_PENDING)
            ->where('reply_due_at', '<', $cutoff->copy()->subHour())
            ->update(['status' => WaPendingAiReply::STATUS_SKIPPED, 'processed_at' => $cutoff,
                'notes' => 'Terlambat lebih dari satu jam. Periksa manual.']);
        $dueItems = WaPendingAiReply::query()
            ->where('status', WaPendingAiReply::STATUS_PENDING)
            ->where('reply_due_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit(30)
            ->get();

        if ($dueItems->isNotEmpty() && $this->getConfig()['mode'] === 'delayed_fallback') {
            try {
                $status = app(WhatsAppGatewayService::class)->get('/status', [], 5);
                $ready = $status->successful() && $status->json('ready') === true;
            } catch (\Throwable) {
                $ready = false;
            }
            if (!$ready) {
                Log::warning('WA CS menunggu gateway siap', ['due' => $dueItems->count()]);

                return ['processed' => 0, 'replied_by_ai' => 0, 'cancelled_by_human' => 0,
                    'waiting_for_gateway' => $dueItems->count()];
            }
        }

        $replied = 0;
        $cancelled = 0;

        foreach ($dueItems as $item) {
            $claim = WaPendingAiReply::whereKey($item->id)->where('status', WaPendingAiReply::STATUS_PENDING);
            if (!$claim->update(['status' => WaPendingAiReply::STATUS_PROCESSING])) {
                continue;
            }

            $item->refresh();
            $sent = false;
            $note = 'Mode berubah atau admin telah membalas.';
            try {
                if ($this->canStillReply($item)) {
                    $result = $this->respondToCustomer(
                        (string) $item->sender_phone,
                        (string) $item->sender_lid,
                        (string) $item->sender_name,
                        $item->message,
                        'delayed_fallback',
                        $item
                    );
                    $sent = $result['send_success'];
                    $note = match (true) {
                        $result['status'] === 'needs_admin' => 'Perlu balasan admin. Panduan yang sama sudah diberikan.',
                        !$sent => 'Pengiriman tidak terkonfirmasi. Periksa chat secara manual.',
                        $result['guided'] => 'Balasan panduan CS terkirim.',
                        $result['model_reply'] => 'Balasan AI terkirim.',
                        default => 'Pesan cadangan terkirim. Periksa penyedia AI.',
                    };
                }
            } catch (\Throwable $e) {
                $note = 'Pemrosesan gagal. Periksa log server.';
                report($e);
            }

            $updated = WaPendingAiReply::whereKey($item->id)
                ->where('status', WaPendingAiReply::STATUS_PROCESSING)
                ->update([
                    'status' => $sent ? WaPendingAiReply::STATUS_REPLIED_BY_AI : WaPendingAiReply::STATUS_SKIPPED,
                    'processed_at' => $cutoff,
                    'notes' => $note,
                ]);
            if (!$updated) {
                $cancelled++;
            } elseif ($sent) {
                $replied++;
            }
        }

        return [
            'processed' => $dueItems->count(),
            'replied_by_ai' => $replied,
            'cancelled_by_human' => $cancelled,
        ];
    }
}
