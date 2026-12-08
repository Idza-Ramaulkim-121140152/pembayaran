<?php

namespace App\Http\Controllers;

use App\Models\BillingPaymentCapture;
use App\Services\BillingDunningService;
use App\Services\BillingPaymentCapturePresenter;
use App\Services\PaymentMatchingService;
use App\Services\PaymentVerificationConfigService;
use App\Jobs\AnalyzeWhatsAppPaymentCaptureJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

class BillingAutomationController extends Controller
{
    public function __construct(
        private BillingDunningService $billingDunningService,
        private PaymentMatchingService $paymentMatchingService,
        private BillingPaymentCapturePresenter $capturePresenter,
        private PaymentVerificationConfigService $paymentVerificationConfigService,
    ) {
    }

    public function dunningConfig()
    {
        return response()->json([
            'data' => $this->billingDunningService->getConfig(),
        ]);
    }

    public function updateDunningConfig(Request $request)
    {
        $validated = $request->validate([
            'is_active' => 'sometimes|boolean',
            'timezone' => 'sometimes|string|max:64',
            'send_time' => 'sometimes|date_format:H:i',
            'max_retry' => 'sometimes|integer|min:0|max:10',
            'template_h_minus_7' => 'sometimes|nullable|string',
            'template_h_minus_3' => 'sometimes|nullable|string',
            'template_h_minus_1' => 'sometimes|nullable|string',
            'template_h_plus_1' => 'sometimes|nullable|string',
            'template_h_plus_3' => 'sometimes|nullable|string',
            'meta' => 'sometimes|array',
        ]);

        if (isset($validated['send_time'])) {
            $validated['send_time'] = $validated['send_time'] . ':00';
        }

        $config = $this->billingDunningService->updateConfig($validated, auth()->id());

        return response()->json([
            'message' => 'Konfigurasi dunning berhasil diperbarui.',
            'data' => $config,
        ]);
    }

    public function runDunning(Request $request)
    {
        $validated = $request->validate([
            'date' => 'nullable|date',
            'force' => 'nullable|boolean',
        ]);

        $result = $this->billingDunningService->run(
            $validated['date'] ?? null,
            (bool) ($validated['force'] ?? true),
            auth()->id()
        );

        return response()->json([
            'message' => 'Dunning run selesai diproses.',
            'data' => $result,
        ]);
    }

    public function dunningLogs(Request $request)
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'sent', 'failed', 'skipped'])],
            'wave' => ['nullable', Rule::in(['h_minus_7', 'h_minus_3', 'h_minus_1', 'h_plus_1', 'h_plus_3'])],
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $logs = $this->billingDunningService->logs($validated, (int) ($validated['per_page'] ?? 50));
        return response()->json($logs);
    }

    public function capturePayment(Request $request)
    {
        $validated = $request->validate([
            'source' => 'required|string|max:50',
            'invoice_id' => 'nullable|integer|exists:invoices,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'amount' => 'required|numeric|min:1',
            'paid_date' => 'required|date',
            'reference_code' => 'nullable|string|max:120',
            'meta' => 'nullable|array',
        ]);

        $result = $this->paymentMatchingService->capture($validated, auth()->id());

        return response()->json([
            'message' => $result['message'],
            'duplicate' => $result['duplicate'],
            'data' => $this->capturePresenter->present($result['capture']),
        ]);
    }

    public function paymentVerificationConfig()
    {
        return response()->json([
            'data' => $this->paymentVerificationConfigService->getConfig(),
        ]);
    }

    public function aiUsageStats(Request $request)
    {
        $days = max(1, min(90, (int) $request->query('days', 7)));
        $summary = app(\App\Services\OpenRouterService::class)->getMonitoringSummary($days);

        return response()->json([
            'data' => $summary,
        ]);
    }

    public function updatePaymentVerificationConfig(Request $request)
    {
        $validated = $request->validate([
            'ai_provider' => 'sometimes|nullable|string|max:40',
            'openrouter_api_key' => 'sometimes|nullable|string|max:255',
            'openrouter_model' => 'sometimes|nullable|string|max:120',
            'openrouter_chat_model' => 'sometimes|nullable|string|max:120',
            'gemini_api_key' => 'sometimes|nullable|string|max:255',
            'gemini_model' => 'sometimes|nullable|string|max:120',
            'openai_api_key' => 'sometimes|nullable|string|max:255',
            'openai_model' => 'sometimes|nullable|string|max:120',
            'auto_approve_enabled' => 'sometimes|boolean',
            'confidence_thresholds' => 'sometimes|array',
            'confidence_thresholds.auto_approve' => 'sometimes|numeric|min:0|max:100',
            'confidence_thresholds.manual_review' => 'sometimes|numeric|min:0|max:100',
            'allowed_source_mime_types' => 'sometimes|array',
            'allowed_source_mime_types.*' => 'string|max:120',
            'destination_whitelist' => 'sometimes|array',
            'destination_whitelist.qris' => 'sometimes|array',
            'destination_whitelist.transfer_bank' => 'sometimes|array',
            'notification_recipients' => 'sometimes|array',
            'notification_recipients.*.id' => 'nullable|string|max:80',
            'notification_recipients.*.name' => 'required_with:notification_recipients|string|max:120',
            'notification_recipients.*.phone' => 'required_with:notification_recipients|string|max:40',
            'notification_recipients.*.is_active' => 'nullable|boolean',
            'notification_recipients.*.receive_auto_approved' => 'nullable|boolean',
            'notification_recipients.*.receive_needs_review' => 'nullable|boolean',
            'excluded_senders' => 'sometimes|array',
            'excluded_senders.*.id' => 'nullable|string|max:80',
            'excluded_senders.*.name' => 'nullable|string|max:120',
            'excluded_senders.*.aliases' => 'nullable',
            'excluded_senders.*.phone' => 'nullable|string|max:40',
            'excluded_senders.*.lid' => 'nullable|string|max:64',
            'excluded_senders.*.is_active' => 'nullable|boolean',
        ]);

        if (array_key_exists('notification_recipients', $validated)) {
            $validated['notification_recipients'] = $this->validateNotificationRecipients(
                is_array($validated['notification_recipients']) ? $validated['notification_recipients'] : []
            );
        }

        if (array_key_exists('excluded_senders', $validated)) {
            $validated['excluded_senders'] = $this->validateExcludedSenders(
                is_array($validated['excluded_senders']) ? $validated['excluded_senders'] : []
            );
        }

        $config = $this->paymentVerificationConfigService->updateConfig($validated);

        return response()->json([
            'message' => 'Konfigurasi verifikasi pembayaran berhasil diperbarui.',
            'data' => $config,
        ]);
    }

    private function validateNotificationRecipients(array $recipients): array
    {
        $normalized = $this->paymentVerificationConfigService->normalizeNotificationRecipients($recipients);
        $phones = [];

        foreach ($normalized as $index => $recipient) {
            $phone = trim((string) ($recipient['phone'] ?? ''));
            $name = trim((string) ($recipient['name'] ?? ''));
            $enabledForSomething = (bool) ($recipient['receive_auto_approved'] ?? false) || (bool) ($recipient['receive_needs_review'] ?? false);
            $digits = preg_replace('/\D/', '', $phone) ?: '';

            if ($name === '') {
                throw ValidationException::withMessages([
                    "notification_recipients.$index.name" => ['Nama penerima wajib diisi.'],
                ]);
            }

            if (strlen($digits) < 10 || strlen($digits) > 15) {
                throw ValidationException::withMessages([
                    "notification_recipients.$index.phone" => ['Nomor WA penerima harus 10-15 digit.'],
                ]);
            }

            if (in_array($phone, $phones, true)) {
                throw ValidationException::withMessages([
                    "notification_recipients.$index.phone" => ['Nomor WA penerima tidak boleh duplikat.'],
                ]);
            }

            if (!$enabledForSomething) {
                throw ValidationException::withMessages([
                    "notification_recipients.$index.receive_auto_approved" => ['Pilih minimal satu jenis notifikasi untuk penerima ini.'],
                ]);
            }

            $phones[] = $phone;
        }

        return $normalized;
    }

    private function validateExcludedSenders(array $items): array
    {
        $normalized = $this->paymentVerificationConfigService->normalizeExcludedSenders($items);
        $seenTokens = [];

        foreach ($normalized as $index => $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $phone = trim((string) ($item['phone'] ?? ''));
            $lid = trim((string) ($item['lid'] ?? ''));
            $aliases = is_array($item['aliases'] ?? null) ? $item['aliases'] : [];

            if ($name === '') {
                throw ValidationException::withMessages([
                    "excluded_senders.$index.name" => ['Nama/keterangan admin yang dikecualikan wajib diisi.'],
                ]);
            }

            if ($phone === '' && $lid === '' && empty($aliases)) {
                throw ValidationException::withMessages([
                    "excluded_senders.$index.phone" => ['Isi minimal Nomor WhatsApp, ID Perangkat WA (LID), atau alias nama pembayar.'],
                ]);
            }

            if ($phone !== '') {
                $phoneDigits = preg_replace('/\D/', '', $phone) ?: '';
                if (strlen($phoneDigits) < 10 || strlen($phoneDigits) > 15) {
                    throw ValidationException::withMessages([
                        "excluded_senders.$index.phone" => ['Nomor WA pengecualian harus 10-15 digit.'],
                    ]);
                }
            }

            if ($lid !== '' && strlen($lid) < 10) {
                throw ValidationException::withMessages([
                    "excluded_senders.$index.lid" => ['ID Perangkat WA (LID) tidak valid.'],
                ]);
            }

            $tokens = $this->paymentVerificationConfigService->extractSenderTokens($phone, $lid);
            if (!empty($tokens) && !empty(array_intersect($tokens, $seenTokens))) {
                throw ValidationException::withMessages([
                    "excluded_senders.$index.phone" => ['Nomor WA / ID Perangkat duplikat dalam daftar pengecualian.'],
                ]);
            }

            $seenTokens = array_merge($seenTokens, $tokens);
        }

        return $normalized;
    }

    public function excludeCaptureSender(
        Request $request,
        BillingPaymentCapture $capture,
        \App\Services\CustomerResolutionService $customerResolutionService
    ) {
        $validated = $request->validate([
            'name' => 'nullable|string|max:120',
            'aliases' => 'nullable|array',
            'aliases.*' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:40',
            'lid' => 'nullable|string|max:64',
            'remove_capture' => 'nullable|boolean',
        ]);

        $meta = (array) ($capture->meta ?? []);
        $capturePhone = trim((string) data_get($meta, 'sender_phone', ''));
        $captureLid = trim((string) data_get($meta, 'sender_lid', ''));
        $captureName = trim((string) data_get($meta, 'sender_name', ''));
        $receiptSenderName = trim((string) data_get($meta, 'analysis.sender_name', ''));

        $resolvedLid = trim((string) ($validated['lid'] ?? ''));
        $resolvedPhone = trim((string) ($validated['phone'] ?? ''));

        if ($resolvedLid === '' && $captureLid !== '') {
            $resolvedLid = $captureLid;
        }
        if ($capturePhone !== '') {
            if ($this->paymentVerificationConfigService->isLidIdentifier($capturePhone)) {
                if ($resolvedLid === '') {
                    $resolvedLid = $this->paymentVerificationConfigService->cleanLidIdentifier($capturePhone);
                }
            } elseif ($resolvedPhone === '') {
                $resolvedPhone = $capturePhone;
            }
        }

        $aliases = is_array($validated['aliases'] ?? null) ? $validated['aliases'] : [];
        if ($captureName !== '') {
            $aliases[] = $captureName;
        }
        if ($receiptSenderName !== '') {
            $aliases[] = $receiptSenderName;
        }
        $aliases = array_values(array_unique(array_filter(array_map('trim', $aliases))));

        if ($resolvedPhone === '' && $resolvedLid === '' && empty($aliases)) {
            throw ValidationException::withMessages([
                'phone' => ['Capture ini tidak memiliki nomor WA, ID Perangkat WA, atau nama pengirim yang dapat dikecualikan.'],
            ]);
        }

        $resolvedName = trim((string) ($validated['name'] ?? ''));
        if ($resolvedName === '') {
            $fallbackLabel = $captureName !== '' ? $captureName : $receiptSenderName;
            $resolvedName = $fallbackLabel !== '' ? ($fallbackLabel . ' (Admin)') : 'Admin / Internal';
        }

        $result = $this->paymentVerificationConfigService->addExcludedSender([
            'name' => $resolvedName,
            'aliases' => $aliases,
            'phone' => $resolvedPhone,
            'lid' => $resolvedLid,
            'is_active' => true,
        ]);

        // Purge any poisoned LID mapping cache/setting from previous erroneous assignments
        $customerResolutionService->forgetCustomerLid($resolvedLid !== '' ? $resolvedLid : $captureLid, $resolvedPhone !== '' ? $resolvedPhone : $capturePhone);

        $shouldRemove = $request->boolean('remove_capture', true);
        $removed = false;

        if ($shouldRemove && $capture->match_status !== 'approved') {
            $mediaPath = (string) data_get($meta, 'media.path', '');
            if ($mediaPath !== '' && Storage::disk('public')->exists($mediaPath)) {
                Storage::disk('public')->delete($mediaPath);
            }
            $capture->matchReviews()->delete();
            $capture->delete();
            $removed = true;
        } elseif ($capture->match_status !== 'approved') {
            $capture->meta = array_merge($meta, [
                'validation' => array_merge((array) data_get($meta, 'validation', []), [
                    'status' => 'needs_review',
                    'failure_reason' => 'excluded_admin_payer',
                    'flags' => array_merge((array) data_get($meta, 'validation.flags', []), [
                        'non_admin_payer' => false,
                    ]),
                ]),
            ]);
            $capture->match_status = 'needs_review';
            $capture->save();
        }

        return response()->json([
            'message' => $removed
                ? 'Pengirim ditambahkan ke daftar pengecualian admin dan capture telah dibersihkan.'
                : 'Pengirim ditambahkan ke daftar pengecualian admin.',
            'removed' => $removed,
            'entry' => $result['entry'],
            'config' => $result['config'],
        ]);
    }

    public function runMatch(Request $request)
    {
        $validated = $request->validate([
            'capture_id' => 'nullable|integer|exists:billing_payment_captures,id',
            'auto_apply' => 'nullable|boolean',
        ]);

        $autoApply = (bool) ($validated['auto_apply'] ?? true);

        $summary = $this->paymentMatchingService->runMatching(
            isset($validated['capture_id']) ? (int) $validated['capture_id'] : null,
            $autoApply,
            auth()->id()
        );

        return response()->json([
            'message' => 'Proses matching selesai.',
            'data' => $summary,
        ]);
    }

    public function captures(Request $request)
    {
        $validated = $request->validate([
            'status' => 'nullable|string|in:needs_review,approved,unmatched,rejected,pending,all',
            'search' => 'nullable|string|max:100',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
            'source' => 'nullable|string|max:50',
            'confidence_level' => 'nullable|string|in:high,medium,low,all',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $paginator = $this->paymentMatchingService->captures($validated, (int) ($validated['per_page'] ?? 25));

        return response()->json([
            'data' => $this->capturePresenter->presentPaginator($paginator),
        ]);
    }

    public function uploadAndAnalyze(
        Request $request,
        \App\Services\PaymentProofAnalysisService $analysisService,
        \App\Services\PaymentProofValidationService $validationService
    ) {
        $validated = $request->validate([
            'file' => 'required|file|mimes:jpeg,png,webp,pdf,jpg|max:10240',
            'invoice_id' => 'nullable|integer|exists:invoices,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'caption' => 'nullable|string|max:1000',
        ]);

        $file = $request->file('file');
        $path = $file->store('bukti_pembayaran', 'public');

        $capture = BillingPaymentCapture::create([
            'source' => 'admin_upload',
            'invoice_id' => $validated['invoice_id'] ?? null,
            'customer_id' => $validated['customer_id'] ?? null,
            'amount' => 0,
            'paid_date' => now()->toDateString(),
            'reference_code' => null,
            'fingerprint' => hash('sha256', 'admin_upload:' . $path . ':' . microtime(true)),
            'match_status' => 'pending',
            'meta' => [
                'media' => [
                    'path' => $path,
                    'mime_type' => $file->getMimeType(),
                    'file_name' => $file->getClientOriginalName(),
                    'file_size' => $file->getSize(),
                ],
                'source' => [
                    'type' => 'admin_upload',
                    'caption' => $validated['caption'] ?? '',
                    'uploader_id' => auth()->id(),
                ],
            ],
        ]);

        $analysis = $analysisService->analyze($capture);
        $validation = $validationService->validate($capture, $analysis, $capture->customer, $capture->invoice);

        if (empty($analysis['is_payment_proof']) || $validation['failure_reason'] === 'not_payment_proof') {
            if (\Illuminate\Support\Facades\Storage::disk('public')->exists($path)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($path);
            }
            $capture->delete();

            return response()->json([
                'message' => 'Berkas yang diunggah terdeteksi bukan bukti pembayaran (seperti foto jalan, keluhan pelanggan, atau foto non-transaksi). Berkas tidak dimasukkan ke dalam verifikasi pembayaran.',
                'data' => null,
            ], 422);
        }

        $meta = array_merge((array) ($capture->meta ?? []), [
            'analysis' => $analysis,
            'validation' => [
                'status' => $validation['status'],
                'failure_reason' => $validation['failure_reason'],
                'staff_match' => $validation['staff_match'] ?? null,
                'flags' => $validation['validation_flags'],
                'destination_match' => $validation['destination_match'],
                'normalized' => $validation['normalized'],
            ],
        ]);

        $capture->amount = max(0, (float) ($validation['normalized']['amount'] ?? 0));
        $capture->paid_date = (string) ($validation['normalized']['paid_date'] ?? now()->toDateString());
        $capture->reference_code = (string) ($validation['normalized']['reference_code'] ?? $capture->reference_code);
        $capture->match_confidence = (float) ($analysis['confidence_overall'] ?? 0);
        $capture->meta = $meta;
        $capture->match_status = $validation['status'] === 'approved' ? 'matched' : ($validation['status'] === 'unmatched' ? 'unmatched' : 'needs_review');
        $capture->save();

        $this->paymentMatchingService->runMatching($capture->id, $validation['status'] === 'approved', auth()->id());
        $capture->refresh();

        return response()->json([
            'message' => 'Bukti pembayaran berhasil diunggah dan dianalisis.',
            'data' => $this->capturePresenter->present($capture->load(['customer', 'invoice', 'matchReviews.candidateInvoice'])),
        ]);
    }

    public function unmatched(Request $request)
    {
        $validated = $request->validate([
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $paginator = $this->paymentMatchingService->unmatched((int) ($validated['per_page'] ?? 50));

        return response()->json([
            'data' => $this->capturePresenter->presentPaginator($paginator),
        ]);
    }

    public function resolveCapture(Request $request, BillingPaymentCapture $capture)
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'candidate_invoice_id' => 'nullable|integer|exists:invoices,id',
        ]);

        $resolved = $this->paymentMatchingService->resolve(
            $capture,
            (string) $validated['decision'],
            isset($validated['candidate_invoice_id']) ? (int) $validated['candidate_invoice_id'] : null,
            auth()->id()
        );

        return response()->json([
            'message' => 'Capture pembayaran berhasil diproses.',
            'data' => $this->capturePresenter->present($resolved),
        ]);
    }

    public function reanalyzeCapture(Request $request, BillingPaymentCapture $capture)
    {
        $meta = (array) ($capture->meta ?? []);
        if ($request->hasFile('file')) {
            $request->validate([
                'file' => 'required|file|mimes:jpeg,jpg,png,webp,pdf|max:10240',
            ]);
            $file = $request->file('file');
            $extension = $file->getClientOriginalExtension() ?: 'jpg';
            $path = 'payment-captures/' . now()->format('Y/m') . '/' . \Illuminate\Support\Str::uuid() . '.' . $extension;
            $file->storeAs('public', $path);

            $meta['media'] = [
                'path' => $path,
                'mime_type' => $file->getMimeType() ?: 'image/jpeg',
                'original_name' => $file->getClientOriginalName(),
                'file_hash' => hash_file('sha256', $file->getRealPath()),
            ];
        }

        $meta['reanalyze_requested_at'] = now()->toISOString();
        $capture->update([
            'match_status' => 'pending',
            'meta' => $meta,
        ]);

        try {
            AnalyzeWhatsAppPaymentCaptureJob::dispatchSync($capture->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Payment capture sync reanalyze failed, queueing async', [
                'capture_id' => $capture->id,
                'error' => $e->getMessage(),
            ]);
            AnalyzeWhatsAppPaymentCaptureJob::dispatch($capture->id);
        }

        return response()->json([
            'message' => 'Capture pembayaran berhasil dianalisis ulang.',
            'data' => $this->capturePresenter->present($capture->fresh(['invoice', 'customer', 'matchReviews.candidateInvoice.customer'])),
        ]);
    }

    public function assignCustomer(
        Request $request,
        BillingPaymentCapture $capture,
        \App\Services\CustomerResolutionService $customerResolutionService
    ) {
        if ($capture->match_status === 'approved') {
            return response()->json([
                'message' => 'Bukti pembayaran yang sudah disetujui tidak dapat diubah pelanggannya.',
            ], 422);
        }

        $validated = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
        ]);

        $customerId = !empty($validated['customer_id']) ? (int) $validated['customer_id'] : null;
        $capture->customer_id = $customerId;

        $lidSaved = false;
        if ($customerId) {
            $customer = \App\Models\Customer::find($customerId);

            // Remember WhatsApp LID mapping ONLY if capture did NOT come from an excluded admin / internal staff
            $senderLid = (string) data_get($capture->meta, 'sender_lid', '');
            $senderPhone = (string) data_get($capture->meta, 'sender_phone', '');
            $senderName = (string) data_get($capture->meta, 'sender_name', '');
            $isAdminOrStaff = $customerResolutionService->isSenderAdminOrStaff($senderPhone, $senderLid, $senderName, $customer);

            if (!$isAdminOrStaff) {
                if ($senderLid !== '') {
                    $customerResolutionService->rememberCustomerLid($customerId, $senderLid);
                    $lidSaved = true;
                } elseif ($senderPhone !== '' && $customerResolutionService->isLid($senderPhone)) {
                    $customerResolutionService->rememberCustomerLid($customerId, $senderPhone);
                    $lidSaved = true;
                }
            }

            // Auto-link active invoice if not already attached, or if existing invoice belongs to a different customer
            $activeInvoice = $customer ? $customerResolutionService->findActiveInvoices($customer)->first() : null;

            $shouldUpdateInvoice = false;
            if (!$capture->invoice_id) {
                $shouldUpdateInvoice = true;
            } else {
                $currentInvoice = \App\Models\Invoice::find($capture->invoice_id);
                if (!$currentInvoice || (int) $currentInvoice->customer_id !== $customerId) {
                    $shouldUpdateInvoice = true;
                }
            }

            if ($shouldUpdateInvoice) {
                $capture->invoice_id = $activeInvoice ? $activeInvoice->id : null;
            }

            if ($capture->match_status === 'unmatched') {
                $capture->match_status = 'needs_review';
            }
        } else {
            // Clear invoice association if customer is unassigned
            $capture->invoice_id = null;
        }

        $capture->save();

        // Run candidate matching for this capture
        $this->paymentMatchingService->runMatching($capture->id, false, auth()->id());

        return response()->json([
            'message' => $customerId
                ? ($lidSaved
                    ? 'Pelanggan berhasil ditautkan ke bukti pembayaran dan ID WhatsApp disimpan.'
                    : 'Pelanggan berhasil ditautkan ke bukti pembayaran (identitas admin/staf tidak disimpan ke pelanggan).')
                : 'Tautan pelanggan berhasil dilepas.',
            'data' => $this->capturePresenter->present($capture->fresh(['invoice', 'customer', 'matchReviews.candidateInvoice.customer'])),
        ]);
    }

    public function bulkResolve(Request $request)
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'min_confidence' => 'nullable|numeric|min:0|max:100',
            'capture_ids' => 'nullable|array',
            'capture_ids.*' => 'integer|exists:billing_payment_captures,id',
        ]);

        $decision = (string) $validated['decision'];
        $minConfidence = isset($validated['min_confidence']) ? (float) $validated['min_confidence'] : 90.0;
        $captureIds = $validated['capture_ids'] ?? null;

        $query = BillingPaymentCapture::query()->where('match_status', 'needs_review');
        if (!empty($captureIds)) {
            $query->whereIn('id', $captureIds);
        } else {
            $query->where('match_confidence', '>=', $minConfidence);
        }

        $captures = $query->get();
        $processed = 0;
        $errors = 0;

        foreach ($captures as $capture) {
            try {
                $candidate = $capture->matchReviews()->where('status', 'candidate')->orderByDesc('score')->first();
                $candidateInvoiceId = $candidate ? (int) $candidate->candidate_invoice_id : (int) $capture->invoice_id;
                $this->paymentMatchingService->resolve(
                    $capture,
                    $decision,
                    $candidateInvoiceId ?: null,
                    auth()->id()
                );
                $processed++;
            } catch (\Throwable $e) {
                $errors++;
                \Illuminate\Support\Facades\Log::warning('Failed to bulk resolve payment capture', [
                    'capture_id' => $capture->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'message' => "Berhasil memproses {$processed} pembayaran." . ($errors > 0 ? " ({$errors} gagal/dilewati)" : ''),
            'data' => [
                'processed' => $processed,
                'failed' => $errors,
                'total_candidates' => $captures->count(),
            ],
        ]);
    }

    public function autoConfirmations(Request $request)
    {
        $validated = $request->validate([
            'status' => 'nullable|string|in:approved,cancelled,all',
            'search' => 'nullable|string|max:100',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $paginator = $this->paymentMatchingService->autoConfirmations($validated, (int) ($validated['per_page'] ?? 20));

        return response()->json([
            'data' => $this->capturePresenter->presentPaginator($paginator),
        ]);
    }

    public function cancelAutoConfirmation(BillingPaymentCapture $capture)
    {
        $result = $this->paymentMatchingService->cancelAutoConfirmation($capture, auth()->id());

        return response()->json([
            'message' => $result['message'],
            'data' => $this->capturePresenter->present($result['capture']),
        ]);
    }

    public function showCapture(BillingPaymentCapture $capture)
    {
        return response()->json([
            'data' => $this->capturePresenter->present($capture->loadMissing(['customer', 'invoice', 'matchReviews.candidateInvoice.customer'])),
        ]);
    }
}
