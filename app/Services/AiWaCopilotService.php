<?php

namespace App\Services;

use App\Models\AreaOutageIncident;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\FinancialTransaction;
use App\Models\Invoice;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class AiWaCopilotService
{
    public function __construct(
        protected AiLiveDiagnosticsService $diagnosticsService,
        protected ExecutiveDailyReportService $executiveReportService,
        protected GenieAcsService $genieAcsService,
        protected MikroTikService $mikroTikService
    ) {}

    /**
     * Cek apakah pengirim adalah Owner (Executive Recipients) atau Staff/Teknisi terdaftar.
     */
    public function resolveAuthorizedSender(string $phone): ?array
    {
        $normalized = $this->normalizeDigits($phone);
        if ($normalized === '') {
            return null;
        }

        // 1. Cek daftar penerima Executive Report (Owner)
        foreach ($this->executiveReportService->getRecipients() as $recipient) {
            $recDigits = $this->normalizeDigits((string) ($recipient['phone'] ?? ''));
            if ($recDigits !== '' && $recDigits === $normalized) {
                return [
                    'role' => 'owner',
                    'name' => (string) ($recipient['name'] ?? 'Owner'),
                    'user_id' => null,
                ];
            }
        }

        // 2. Cek User Staff/Admin/Teknisi/Finance aktif
        $staff = User::query()
            ->whereIn('role', [User::ROLE_SUPERADMIN, User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_FINANCE])
            ->whereNotNull('phone')
            ->get(['id', 'name', 'role', 'phone'])
            ->first(function (User $u) use ($normalized) {
                return $this->normalizeDigits((string) $u->phone) === $normalized;
            });

        if ($staff) {
            return [
                'role' => $staff->role,
                'name' => $staff->name,
                'user_id' => $staff->id,
            ];
        }

        return null;
    }

    /**
     * Tentukan apakah pesan ditujukan untuk AI Copilot internal (bukan komplain pelanggan biasa).
     */
    public function isCopilotCommand(string $message): bool
    {
        $trimmed = ltrim($message);
        $lower = mb_strtolower($trimmed);

        if (str_starts_with($lower, '/ai')
            || str_starts_with($lower, '/cek')
            || str_starts_with($lower, '/jaringan')
            || str_starts_with($lower, '/laporan')
            || str_starts_with($lower, '/tagihan')
            || str_starts_with($lower, 'ai ')
            || str_starts_with($lower, 'cek pelanggan ')
            || str_starts_with($lower, 'cek jaringan')
            || str_starts_with($lower, 'kondisi jaringan')
            || str_starts_with($lower, 'laporan hari ini')
        ) {
            return true;
        }

        return false;
    }

    /**
     * Proses pertanyaan/perintah Owner atau Teknisi via WhatsApp 24/7.
     */
    public function handleMessage(string $senderPhone, string $messageText, array $senderInfo, bool $sendWa = true): array
    {
        if (preg_match('~^/?ai\s+(prioritas|lapangan|cuaca)\s*$~iu', trim($messageText))) {
            if (!in_array($senderInfo['role'] ?? '', ['owner', User::ROLE_SUPERADMIN, User::ROLE_ADMIN, User::ROLE_TEKNISI], true)) {
                return ['status' => 'forbidden', 'send_success' => false];
            }
            $brief = app(FieldBriefService::class);
            $reply = $brief->text($brief->summary());

            return [
                'status' => 'copilot_replied',
                'intent' => 'field_brief',
                'role' => $senderInfo['role'],
                'reply_text' => $reply,
                'send_success' => $sendWa && $senderPhone !== '' && $this->sendReply($senderPhone, $reply),
            ];
        }

        $intent = $this->classifyIntent($messageText);
        $data = $this->executeToolForIntent($intent, $messageText);
        $reply = $this->formatReply($messageText, $intent, $data, $senderInfo['name'] ?? 'Tim');

        $sent = false;
        if ($sendWa && $senderPhone !== '') {
            $sent = $this->sendReply($senderPhone, $reply);
        }

        return [
            'status' => 'copilot_replied',
            'role' => $senderInfo['role'] ?? 'staff',
            'intent' => $intent['intent'] ?? 'network_summary',
            'send_success' => $sent,
            'reply_text' => $reply,
            'data' => $data,
        ];
    }

    protected function classifyIntent(string $message): array
    {
        $clean = trim(preg_replace('/^\/(ai|cek|jaringan|laporan|tagihan)\s*/i', '', $message));
        $lower = mb_strtolower($message);

        // Fast-path deterministik
        if (str_contains($lower, 'jaringan') || str_contains($lower, 'mikrotik') || str_contains($lower, 'acs') || str_contains($lower, 'gangguan')) {
            return ['intent' => 'network_summary', 'query' => $clean];
        }
        if (str_contains($lower, 'keuangan') || str_contains($lower, 'pemasukan') || str_contains($lower, 'omzet') || str_contains($lower, 'laporan')) {
            return ['intent' => 'finance_summary', 'query' => $clean];
        }
        if (str_contains($lower, 'belum bayar') || str_contains($lower, 'tunggakan')) {
            return ['intent' => 'unpaid_summary', 'query' => $clean];
        }

        // Gunakan OpenRouter jika tersedia untuk pertanyaan bebas
        try {
            $openRouter = app(OpenRouterService::class);
            if ($openRouter->isConfigured()) {
                $prompt = "Klasifikasikan pertanyaan internal ISP dari Owner/Teknisi berikut ke JSON valid saja:\n"
                    . '{"intent":"network_summary|customer_check|finance_summary|unpaid_summary","query":"nama pelanggan atau area jika ada, kosongkan jika tidak ada"}'
                    . "\nPesan: " . $message;
                $res = $openRouter->chatJson($prompt, 'wa_copilot_intent', ['timeout' => 10, 'max_tokens' => 120]);
                if ($res['ok'] && is_array($res['data']) && !empty($res['data']['intent'])) {
                    return [
                        'intent' => (string) $res['data']['intent'],
                        'query' => trim((string) ($res['data']['query'] ?? $clean)),
                    ];
                }
            }
        } catch (\Throwable) {
        }

        if ($clean !== '') {
            return ['intent' => 'customer_check', 'query' => $clean];
        }

        return ['intent' => 'network_summary', 'query' => ''];
    }

    protected function executeToolForIntent(array $intent, string $rawMessage): array
    {
        $type = $intent['intent'] ?? 'network_summary';
        $query = trim((string) ($intent['query'] ?? ''));

        if ($type === 'customer_check' && $query !== '') {
            $customer = Customer::query()
                ->where('pppoe_username', $query)
                ->orWhere('name', 'like', "%{$query}%")
                ->orWhere('phone', 'like', "%{$query}%")
                ->first();

            if (!$customer) {
                return ['found' => false, 'query' => $query];
            }

            $diag = $this->diagnosticsService->diagnoseCustomer($customer, true);
            $unpaid = Invoice::query()
                ->where('customer_id', $customer->id)
                ->whereIn('status', ['unpaid', 'pending', 'overdue'])
                ->sum('amount');

            return [
                'found' => true,
                'customer' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'phone' => $customer->phone,
                    'pppoe_username' => $customer->pppoe_username,
                    'area_code' => $customer->area_code,
                    'odp' => $customer->resolved_odp_name ?? $customer->odp,
                    'is_isolated' => (bool) $customer->is_service_isolated,
                    'unpaid_total' => (float) $unpaid,
                ],
                'diagnostics' => $diag,
            ];
        }

        if ($type === 'finance_summary') {
            $today = now('Asia/Jakarta')->toDateString();
            $income = (float) FinancialTransaction::query()
                ->whereDate('transaction_date', $today)
                ->where('type', 'income')
                ->sum('amount');
            $expense = (float) FinancialTransaction::query()
                ->whereDate('transaction_date', $today)
                ->where('type', 'expense')
                ->sum('amount');
            $unpaidCount = Invoice::query()->whereIn('status', ['unpaid', 'pending', 'overdue'])->count();
            $unpaidSum = (float) Invoice::query()->whereIn('status', ['unpaid', 'pending', 'overdue'])->sum('amount');

            return [
                'date' => $today,
                'income_today' => $income,
                'expense_today' => $expense,
                'net_today' => $income - $expense,
                'unpaid_invoices_count' => $unpaidCount,
                'unpaid_invoices_total' => $unpaidSum,
            ];
        }

        if ($type === 'unpaid_summary') {
            $q = Invoice::query()
                ->with('customer:id,name,area_code,phone')
                ->whereIn('status', ['unpaid', 'pending', 'overdue']);

            if ($query !== '') {
                $q->whereHas('customer', fn ($c) => $c->where('area_code', 'like', "%{$query}%"));
            }

            $rows = $q->latest('id')->limit(10)->get()->map(fn ($inv) => [
                'customer' => $inv->customer?->name ?? '-',
                'area' => $inv->customer?->area_code ?? '-',
                'amount' => (float) $inv->amount,
            ])->all();

            return [
                'filter' => $query,
                'count' => count($rows),
                'items' => $rows,
            ];
        }

        // Default: network_summary
        $pppoeActiveCount = null;
        try {
            $active = $this->mikroTikService->getActivePPPoEConnections();
            if (is_array($active)) {
                $pppoeActiveCount = count($active);
            }
        } catch (\Throwable) {
        }

        $acsStats = ['total' => null, 'online' => null, 'offline' => null, 'critical_rx' => null];
        try {
            $summary = $this->genieAcsService->getAllDevicesSummary();
            $devices = collect($summary['devices'] ?? $summary)
                ->filter(fn ($d) => is_array($d) && ($d['has_genieacs'] ?? true));
            $acsStats['total'] = $devices->count();
            $acsStats['online'] = $devices->filter(fn ($d) => ($d['is_online'] ?? $d['online'] ?? null) === true)->count();
            $acsStats['offline'] = $devices->filter(fn ($d) => ($d['is_online'] ?? $d['online'] ?? null) === false)->count();
            $acsStats['critical_rx'] = $devices->filter(fn ($d) => is_numeric($d['rx_power'] ?? null)
                && (float) $d['rx_power'] <= ProactiveNocMonitorService::CRITICAL_RX_THRESHOLD)->count();
        } catch (\Throwable) {
        }

        $openTickets = Complaint::query()->whereIn('status', ['pending', 'open', 'in_progress'])->count();
        $activeOutages = AreaOutageIncident::query()->whereNull('resolved_at')->count();

        return [
            'pppoe_active_mikrotik' => $pppoeActiveCount,
            'genieacs' => $acsStats,
            'open_tickets' => $openTickets,
            'active_area_outages' => $activeOutages,
            'isolated_customers' => Customer::query()->where('is_service_isolated', true)->count(),
        ];
    }

    protected function formatReply(string $question, array $intent, array $data, string $senderName): string
    {
        try {
            $openRouter = app(OpenRouterService::class);
            if ($openRouter->isConfigured()) {
                $prompt = "Anda adalah AI Copilot NOC & Operasional ISP Rumah Kita Net untuk Owner/Teknisi ({$senderName}).\n"
                    . "Jawab pertanyaan berikut secara ringkas, rapi untuk WhatsApp, dan HANYA gunakan angka/fakta dari data JSON.\n"
                    . "Kembalikan JSON: {\"reply\":\"teks balasan WA\"}\n"
                    . "Pertanyaan: {$question}\n"
                    . "Data: " . json_encode($data, JSON_UNESCAPED_UNICODE);

                $res = $openRouter->chatJson($prompt, 'wa_copilot_reply', ['timeout' => 14, 'max_tokens' => 450]);
                if ($res['ok'] && !empty($res['data']['reply'])) {
                    return trim((string) $res['data']['reply']);
                }
            }
        } catch (\Throwable) {
        }

        // Deterministic fallback
        $type = $intent['intent'] ?? 'network_summary';
        if ($type === 'customer_check') {
            if (!($data['found'] ?? false)) {
                return "🔍 Pelanggan *{$data['query']}* tidak ditemukan di database.";
            }
            $c = $data['customer'];
            $d = $data['diagnostics'];
            $acs = $d['genieacs'] ?? [];
            $mk = $d['mikrotik'] ?? [];
            return "📡 *CEK PELANGGAN: {$c['name']}*\n"
                . "• PPPoE: `" . ($c['pppoe_username'] ?: '-') . "`\n"
                . "• Wilayah/ODP: {$c['area_code']} / " . ($c['odp'] ?: '-') . "\n"
                . "• MikroTik PPPoE: " . (($mk['pppoe_active'] ?? null) === true ? '✅ Aktif' : (($mk['pppoe_active'] ?? null) === false ? '❌ Putus' : '⚠️ Tidak terbaca')) . "\n"
                . "• GenieACS ONT: " . (($acs['online'] ?? null) === true ? '🟢 Online' : (($acs['online'] ?? null) === false ? '🔴 Offline' : '⚠️ Belum tertaut'))
                . (is_numeric($acs['rx_power'] ?? null) ? " (RX: {$acs['rx_power']} dBm)" : '') . "\n"
                . "• Tagihan Belum Lunas: Rp " . number_format((float) $c['unpaid_total'], 0, ',', '.') . "\n"
                . "• Diagnosa: {$d['diagnosis_summary']}";
        }

        if ($type === 'finance_summary') {
            return "💰 *RINGKASAN KEUANGAN ({$data['date']})*\n"
                . "• Pemasukan Hari Ini: Rp " . number_format($data['income_today'], 0, ',', '.') . "\n"
                . "• Pengeluaran Hari Ini: Rp " . number_format($data['expense_today'], 0, ',', '.') . "\n"
                . "• Selisih Bersih: Rp " . number_format($data['net_today'], 0, ',', '.') . "\n"
                . "• Tagihan Belum Lunas: {$data['unpaid_invoices_count']} invoice (Rp " . number_format($data['unpaid_invoices_total'], 0, ',', '.') . ")";
        }

        if ($type === 'unpaid_summary') {
            $lines = collect($data['items'] ?? [])
                ->map(fn ($i) => "• {$i['customer']} ({$i['area']}): Rp " . number_format($i['amount'], 0, ',', '.'))
                ->implode("\n");
            return "📋 *DAFTAR TAGIHAN BELUM LUNAS*\n" . ($lines ?: 'Tidak ada data tunggakan.');
        }

        $acs = $data['genieacs'] ?? [];
        return "🛰️ *KONDISI JARINGAN SAAT INI*\n"
            . "• PPPoE Aktif (MikroTik): " . ($data['pppoe_active_mikrotik'] ?? '-') . "\n"
            . "• GenieACS Router: Online " . ($acs['online'] ?? '-') . " / Offline " . ($acs['offline'] ?? '-') . " (Total " . ($acs['total'] ?? '-') . ")\n"
            . "• Redaman Kritis (<= -27.5 dBm): " . ($acs['critical_rx'] ?? '-') . " router\n"
            . "• Gangguan Massal Aktif: {$data['active_area_outages']} area\n"
            . "• Tiket Komplain Terbuka: {$data['open_tickets']} tiket\n"
            . "• Pelanggan Terisolir: {$data['isolated_customers']}";
    }

    protected function sendReply(string $phone, string $message): bool
    {
        try {
            $res = app(WhatsAppGatewayService::class)->send($phone, $message, 'AI Copilot', 30);
            $json = $res->json();
            $ok = (bool) ($json['success'] ?? false);

            NotificationLog::create([
                'customer_id' => null,
                'phone' => $phone,
                'message' => $message,
                'notice_id' => null,
                'status' => $ok ? 'sent' : 'failed',
                'error' => $ok ? null : ($json['error'] ?? 'WA Gateway failed'),
            ]);

            return $ok;
        } catch (\Throwable $e) {
            Log::warning('AiWaCopilot sendReply error: ' . $e->getMessage());
            return false;
        }
    }

    protected function normalizeDigits(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($digits, '0')) {
            return '62' . substr($digits, 1);
        }
        return $digits;
    }
}
