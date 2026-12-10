<?php

namespace App\Services;

use App\Models\AreaOutageIncident;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\NotificationLog;
use App\Models\Package;
use App\Models\SiteSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppNightSupportService
{
    public const SETTING_ENABLED = 'wa_night_support_enabled';
    public const SETTING_MODE = 'wa_ai_cs_mode'; // night_only | standby_24h | off
    public const SETTING_START_HOUR = 'wa_night_support_start_hour'; // default 21 (21:00 WIB)
    public const SETTING_END_HOUR = 'wa_night_support_end_hour';     // default 8  (08:00 WIB)
    public const SETTING_COOLDOWN_MINUTES = 'wa_night_support_cooldown_minutes'; // default 30 menit
    public const SETTING_HUMAN_HANDOFF_MINUTES = 'wa_ai_cs_human_handoff_minutes'; // default 60 menit

    public function __construct(
        protected CustomerResolutionService $customerResolver,
        protected TicketingService $ticketingService
    ) {}

    public function getConfig(): array
    {
        $enabled = SiteSetting::get(self::SETTING_ENABLED, '1') !== '0';
        $mode = (string) SiteSetting::get(self::SETTING_MODE, 'night_only');
        if (!in_array($mode, ['night_only', 'standby_24h', 'off'], true)) {
            $mode = 'night_only';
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
        ];
    }

    public function updateConfig(array $data): array
    {
        if (array_key_exists('mode', $data) && in_array($data['mode'], ['night_only', 'standby_24h', 'off'], true)) {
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

        return $this->getConfig();
    }

    public function isAiResponderActive(?Carbon $time = null): array
    {
        $cfg = $this->getConfig();
        if (!$cfg['enabled'] || $cfg['mode'] === 'off') {
            return ['active' => false, 'mode' => 'off', 'reason' => 'disabled'];
        }

        if ($cfg['mode'] === 'standby_24h') {
            return ['active' => true, 'mode' => 'standby_24h', 'reason' => 'standby_24h'];
        }

        $nightActive = $this->isNightShiftActive($time);
        return [
            'active' => $nightActive,
            'mode' => 'night_only',
            'reason' => $nightActive ? 'night_shift' : 'daytime',
        ];
    }

    public function recordHumanReply(string $customerPhone, ?string $customerLid = null): void
    {
        $handoffMinutes = max(5, (int) SiteSetting::get(self::SETTING_HUMAN_HANDOFF_MINUTES, 60));
        $candidates = array_filter([
            preg_replace('/\D/', '', $customerPhone),
            preg_replace('/\D/', '', (string) $customerLid),
        ]);

        foreach (array_unique($candidates) as $clean) {
            if ($clean !== '') {
                Cache::put("wa_ai_human_handoff_{$clean}", true, now()->addMinutes($handoffMinutes));
            }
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
     * Selama 08:00 - 21:00 WIB (jam kerja CS manusia), bot wajib 100% diam.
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
        $senderName = trim((string) ($payload['sender_name'] ?? ''));
        $messageText = trim((string) ($payload['message'] ?? ''));
        $messageId = trim((string) ($payload['message_id'] ?? ''));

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

        // 4. Identifikasi Pelanggan via CustomerResolutionService & kumpulkan konteks nyata DB
        $customer = $this->resolveCustomer($senderPhone, $senderLid, $senderName);
        $customerDisplayName = $customer?->name ?: ($senderName ?: 'Pelanggan');
        $context = $this->gatherCustomerContext($customer);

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
        $aiAnalysis = $this->analyzeWithOpenRouter(
            $customerDisplayName,
            $messageText,
            $context,
            $contextReason,
            $responderState['mode']
        );

        // 6. Buat Tiket Komplain Formal hanya jika bukan isolir/gangguan massal area & bukan sekadar tanya paket
        $shouldCreateTicket = $customer
            && $contextReason === 'individual_ticket'
            && (($aiAnalysis['needs_ticket'] ?? true) !== false);

        if ($shouldCreateTicket) {
            $complaint = $this->createComplaintTicket(
                $customer,
                $messageText,
                $senderPhone,
                $aiAnalysis['priority'] ?? null,
                $aiAnalysis['category'] ?? null,
                $aiAnalysis['symptom_summary'] ?? null
            );
            $ticketNumber = $complaint->ticket_number ?? ('TCK-' . $complaint->id);
        }

        // 7. Susun Pesan Respon Cerdas berbasis Konteks Pelanggan
        $replyMessage = $this->buildContextAwareReply(
            $customerDisplayName,
            $messageText,
            $ticketNumber,
            $customer,
            $context,
            $contextReason,
            $aiAnalysis,
            $responderState['mode']
        );

        // 8. Kirim balasan ke nomor WhatsApp pelanggan
        $targetPhone = $senderPhone ?: $senderLid;
        $sendSuccess = $this->sendWhatsAppReply($targetPhone, $replyMessage, $customer?->id);
        if (!$forceTest && !$sendSuccess && $cleanPhone !== '') {
            Cache::forget($cooldownKey);
        }

        return [
            'status' => 'replied',
            'mode' => $responderState['mode'],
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
            if ($cust) {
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
    protected function gatherCustomerContext(?Customer $customer): array
    {
        $packages = [];
        try {
            $packages = Package::query()
                ->where('is_active', true)
                ->orderBy('price')
                ->limit(8)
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

        return [
            'is_service_isolated' => (bool) $customer->is_service_isolated,
            'due_date' => $customer->due_date?->format('Y-m-d'),
            'area_code' => $customer->area_code,
            'odp' => $customer->resolved_odp_name ?? $customer->odp,
            'unpaid_invoice' => $unpaidInvoiceData,
            'area_outage' => $areaOutageData,
            'onu_status' => $onuStatusData,
            'packages' => $packages,
        ];
    }

    /**
     * Panggil OpenRouter untuk klasifikasi gejala & susun balasan kontekstual berbasis fakta DB.
     */
    protected function analyzeWithOpenRouter(
        string $customerName,
        string $messageText,
        array $context,
        string $contextReason,
        string $mode = 'night_only'
    ): ?array {
        try {
            $openRouter = app(OpenRouterService::class);
            if (!$openRouter->isConfigured()) {
                return null;
            }

            $roleDesc = $mode === 'standby_24h'
                ? 'Anda adalah Asisten CS AI Cadangan 24 Jam ISP Rumah Kita Net yang membantu pelanggan saat CS utama sibuk/belum membalas.'
                : 'Anda adalah CS AI Mode Jaga Malam ISP Rumah Kita Net (pukul 21:00-08:00 WIB).';

            $prompt = $roleDesc . ' '
                . "Analisis pesan pelanggan dan fakta database berikut, lalu kembalikan JSON valid saja (tanpa markdown):\n"
                . '{"category":"gangguan|tagihan|lainnya","priority":"high|medium|low","needs_ticket":true,"symptom_summary":"ringkasan gejala 1 kalimat untuk teknisi/admin","reply_message":"balasan WhatsApp ramah dalam Bahasa Indonesia"} '
                . "\nAturan ketat:\n"
                . "1. Jika context_reason == 'isolated', jelaskan bahwa layanan sedang dalam status ISOLIR/terbatas karena tagihan belum lunas, sebutkan nominal & link invoice dari konteks jika ada, set needs_ticket=false, dan JANGAN menyuruh restart modem.\n"
                . "2. Jika context_reason == 'area_outage', jelaskan bahwa di area pelanggan memang terdeteksi gangguan massal aktif dan tim sedang menanganinya, set needs_ticket=false.\n"
                . "3. Jika pelanggan hanya bertanya harga paket/pasang baru/info umum (bukan keluhan gangguan), jawab ramah menggunakan daftar 'packages' di konteks dan set needs_ticket=false.\n"
                . "4. Jika context_reason == 'individual_ticket' dan memang keluhan gangguan/teknis, berikan panduan cek lampu LOS/restart modem singkat dan beri tahu tim teknisi akan menindaklanjuti.\n"
                . "5. Gunakan HANYA data/angka/link yang ada di konteks.\n"
                . "\nData: " . json_encode([
                    'customer_name' => $customerName,
                    'mode' => $mode,
                    'context_reason' => $contextReason,
                    'message' => $messageText,
                    'context' => $context,
                ], JSON_UNESCAPED_UNICODE);

            $res = $openRouter->chatJson($prompt, 'wa_night_support', [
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
                "Tiket dibuat secara otomatis oleh AI Mode Jaga Malam melalui keluhan WhatsApp ({$phone}). Menunggu tindak lanjut CS mulai pukul 08:00 WIB.",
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
                ? ($mode === 'standby_24h'
                    ? "\n\n🎫 *No. Tiket:* #{$ticketNumber} (Sudah masuk antrean tim CS & teknisi kami)"
                    : "\n\n🎫 *No. Tiket:* #{$ticketNumber} (Menunggu tindak lanjut tim mulai pukul 08:00 WIB)")
                : '';
            return $aiBody . ($ticketNumber && str_contains($aiBody, (string) $ticketNumber) ? '' : $ticketSuffix);
        }

        if ($mode === 'standby_24h' && !$this->isNightShiftActive()) {
            $ticketLine = $ticketNumber
                ? "✅ Laporan Anda sudah kami catat dengan *No. Tiket:* #{$ticketNumber}.\n\n"
                : '';

            return "Halo Kak *{$customerName}*, saya Asisten CS AI *Rumah Kita Net* 🤖\n\n"
                . "Terima kasih telah menghubungi kami. Saat ini admin CS utama sedang melayani antrean lain, sehingga saya bantu respon terlebih dahulu ya Kak.\n\n"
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
            $response = app(WhatsAppGatewayService::class)->send($phone, $message, null, 30);

            $json = $response->json();
            $success = (bool) ($json['success'] ?? false);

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
}
