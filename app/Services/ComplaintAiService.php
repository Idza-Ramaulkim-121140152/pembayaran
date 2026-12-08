<?php

namespace App\Services;

use App\Models\Complaint;
use App\Models\Invoice;

class ComplaintAiService
{
    public function __construct(
        private OpenRouterService $openRouterService
    ) {}

    public function classifyAndDraft(Complaint $complaint): array
    {
        $complaint->loadMissing('customer.package');
        $customer = $complaint->customer;

        $unpaidInvoice = null;
        if ($customer) {
            $unpaidInvoice = Invoice::query()
                ->where('customer_id', $customer->id)
                ->whereIn('status', ['unpaid', 'pending', 'overdue'])
                ->latest('id')
                ->first();
        }

        $fallback = $this->deterministicFallback($complaint, $customer, $unpaidInvoice);

        if (!$this->openRouterService->isConfigured()) {
            return $fallback;
        }

        $context = [
            'customer_name' => $customer?->name ?? 'Pelanggan',
            'package' => $customer?->package?->name ?? $customer?->paket ?? '-',
            'is_service_isolated' => (bool) ($customer?->is_service_isolated ?? false),
            'due_date' => $customer?->due_date?->format('Y-m-d'),
            'unpaid_invoice_amount' => $unpaidInvoice ? (int) $unpaidInvoice->amount : 0,
            'unpaid_invoice_link' => $unpaidInvoice?->invoice_link ? url('/invoice/' . $unpaidInvoice->invoice_link) : null,
            'subject' => $complaint->subject,
            'message' => $complaint->message,
            'current_category' => $complaint->category,
            'current_priority' => $complaint->priority,
        ];

        $prompt = "Anda adalah Koordinator CS & NOC ISP Rumah Kita Net. Analisis keluhan pelanggan berikut dan kembalikan JSON valid saja (tanpa markdown):\n"
            . '{"category":"gangguan|tagihan|lainnya","topic":"LOS_PUTUS|LAMBAT|GANTI_WIFI|TAGIHAN|LAINNYA","priority":"high|medium|low","summary":"ringkasan singkat 1 kalimat untuk teknisi/admin","draft_reply":"draf balasan WhatsApp sopan, jelas, dalam Bahasa Indonesia menggunakan fakta konteks saja"} '
            . "\nKonteks: " . json_encode($context, JSON_UNESCAPED_UNICODE);

        $res = $this->openRouterService->chatJson($prompt, 'complaint_ai_draft', [
            'timeout' => 18,
            'max_tokens' => 600,
            'meta' => ['complaint_id' => $complaint->id],
        ]);

        if (!$res['ok'] || !is_array($res['data'])) {
            return $fallback;
        }

        $data = $res['data'];
        $category = in_array($data['category'] ?? '', ['gangguan', 'tagihan', 'lainnya'], true)
            ? $data['category']
            : $fallback['category'];
        $priority = in_array($data['priority'] ?? '', ['high', 'medium', 'low'], true)
            ? $data['priority']
            : $fallback['priority'];
        $topic = trim((string) ($data['topic'] ?? $fallback['topic'])) ?: $fallback['topic'];
        $summary = trim((string) ($data['summary'] ?? $fallback['summary'])) ?: $fallback['summary'];
        $draftReply = trim((string) ($data['draft_reply'] ?? ''));

        if ($draftReply === '') {
            $draftReply = $fallback['draft_reply'];
        }

        return [
            'source' => 'openrouter',
            'model' => $res['model'],
            'category' => $category,
            'topic' => $topic,
            'priority' => $priority,
            'summary' => $summary,
            'draft_reply' => $draftReply,
        ];
    }

    private function deterministicFallback(Complaint $complaint, $customer, ?Invoice $unpaidInvoice): array
    {
        $text = strtolower(($complaint->subject ?? '') . ' ' . ($complaint->message ?? ''));
        $name = $customer?->name ?? 'Kak';

        if (($customer?->is_service_isolated ?? false) || str_contains($text, 'tagihan') || str_contains($text, 'bayar') || str_contains($text, 'isolir')) {
            $category = 'tagihan';
            $topic = 'TAGIHAN';
            $priority = ($customer?->is_service_isolated ?? false) ? 'high' : 'medium';
            $invoiceLine = $unpaidInvoice
                ? 'Saat ini terdapat tagihan sebesar Rp ' . number_format((float) $unpaidInvoice->amount, 0, ',', '.')
                    . ($unpaidInvoice->invoice_link ? ' (Link: ' . url('/invoice/' . $unpaidInvoice->invoice_link) . ')' : '') . '.'
                : 'Silakan konfirmasikan bukti pembayaran Anda agar layanan dapat kami periksa.';

            $draft = "Halo Kak {$name}, terima kasih telah menghubungi Rumah Kita Net. {$invoiceLine} Jika sudah melakukan pembayaran, silakan kirimkan buktinya ya Kak.";
        } elseif (str_contains($text, 'password') || str_contains($text, 'wifi') && (str_contains($text, 'ganti') || str_contains($text, 'sandi'))) {
            $category = 'lainnya';
            $topic = 'GANTI_WIFI';
            $priority = 'low';
            $draft = "Halo Kak {$name}, untuk permintaan ganti nama/password WiFi sudah kami terima. Mohon informasikan nama WiFi & password baru yang diinginkan agar segera kami bantu proses ya Kak.";
        } elseif (str_contains($text, 'los') || str_contains($text, 'merah') || str_contains($text, 'putus') || str_contains($text, 'mati')) {
            $category = 'gangguan';
            $topic = 'LOS_PUTUS';
            $priority = 'high';
            $draft = "Halo Kak {$name}, laporan gangguan koneksi putus/LOS sudah kami terima dan diprioritaskan ke tim teknisi. Mohon pastikan kabel fiber di modem tidak tertekuk sambil menunggu pengecekan tim kami ya Kak.";
        } elseif (str_contains($text, 'lambat') || str_contains($text, 'lemot') || str_contains($text, 'lag')) {
            $category = 'gangguan';
            $topic = 'LAMBAT';
            $priority = 'medium';
            $draft = "Halo Kak {$name}, laporan koneksi lambat sudah kami catat. Coba restart modem selama 15 detik terlebih dahulu, sementara tim kami melakukan pengecekan redaman dan trafik pada jalur Anda.";
        } else {
            $category = $complaint->category ?: 'gangguan';
            $topic = 'LAINNYA';
            $priority = $complaint->priority ?: 'medium';
            $draft = "Halo Kak {$name}, laporan Anda sudah kami terima dan sedang dalam proses penanganan oleh tim kami. Terima kasih atas kesabarannya.";
        }

        return [
            'source' => 'rule_fallback',
            'model' => null,
            'category' => $category,
            'topic' => $topic,
            'priority' => $priority,
            'summary' => mb_substr(trim($complaint->subject . ' - ' . $complaint->message), 0, 140),
            'draft_reply' => $draft,
        ];
    }
}
