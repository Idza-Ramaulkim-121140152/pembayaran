<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\NotificationLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PaymentConfirmationNotificationService
{
    public const CONFIRMATION_MARKER = 'TERIMA KASIH ATAS PEMBAYARANNYA';
    public const INVOICE_DEDUP_HOURS = 24;
    public const CUSTOMER_COOLDOWN_MINUTES = 15;

    public function __construct(
        private BillingMessageTemplateService $billingMessageTemplateService,
        private WhatsAppGatewayService $whatsAppGatewayService,
    ) {
    }

    /**
     * Kirim pesan WhatsApp konfirmasi pembayaran sekali saja per invoice / jendela cooldown pelanggan.
     *
     * @param array<string, mixed> $extraMeta
     * @return array{sent: bool, skipped: bool, reason: ?string, error: ?string}
     */
    public function sendForPaidInvoice(
        Customer $customer,
        ?Invoice $invoice = null,
        string $logType = 'billing_auto_payment_confirm',
        array $extraMeta = []
    ): array {
        $phone = trim((string) ($customer->phone ?? ''));
        $digits = preg_replace('/\D+/', '', $phone) ?: '';
        if ($phone === '' || strlen($digits) < 8 || strlen($digits) > 15) {
            return [
                'sent' => false,
                'skipped' => true,
                'reason' => 'invalid_phone',
                'error' => null,
            ];
        }

        $lockKey = $invoice && $invoice->id
            ? 'wa_payment_confirm_lock_invoice_' . $invoice->id
            : 'wa_payment_confirm_lock_customer_' . $customer->id;

        return $this->withLock($lockKey, function () use ($customer, $invoice, $phone, $digits, $logType, $extraMeta): array {
            $duplicateReason = $this->findDuplicateReason($customer, $invoice, $phone, $digits);
            if ($duplicateReason !== null) {
                Log::info('Payment confirmation WhatsApp skipped by deduplication guard', [
                    'customer_id' => $customer->id,
                    'invoice_id' => $invoice?->id,
                    'invoice_link' => $invoice?->invoice_link,
                    'log_type' => $logType,
                    'reason' => $duplicateReason,
                ]);

                return [
                    'sent' => false,
                    'skipped' => true,
                    'reason' => $duplicateReason,
                    'error' => null,
                ];
            }

            $message = $this->billingMessageTemplateService->buildPaymentConfirmationMessage($customer, true);

            try {
                $response = $this->whatsAppGatewayService->sendBulk([[
                    'phone' => $phone,
                    'name' => (string) ($customer->name ?? 'Pelanggan'),
                ]], $message, 0, 60);

                $payload = $response->json();
                $results = is_array($payload['results'] ?? null) ? $payload['results'] : [];
                $firstResult = is_array($results[0] ?? null) ? $results[0] : null;

                if ($firstResult !== null) {
                    $success = (bool) ($firstResult['success'] ?? false);
                    $error = $success ? null : (($firstResult['error'] ?? null) ?: ($payload['error'] ?? 'Gateway rejected message'));
                } else {
                    $success = $response->successful() && (!is_array($payload) || (bool) ($payload['success'] ?? true));
                    $error = $success ? null : (string) ($payload['error'] ?? 'Gateway response invalid');
                }
            } catch (\Throwable $exception) {
                $success = false;
                $error = 'Gateway error: ' . $exception->getMessage();
                Log::warning('Payment confirmation WhatsApp send failed', [
                    'customer_id' => $customer->id,
                    'invoice_id' => $invoice?->id,
                    'log_type' => $logType,
                    'error' => $exception->getMessage(),
                ]);
            }

            $meta = array_merge([
                'channel' => 'whatsapp',
                'type' => $logType,
            ], $extraMeta);

            if ($invoice) {
                $meta['invoice_id'] = $invoice->id;
                if (!empty($invoice->invoice_link)) {
                    $meta['invoice_link'] = $invoice->invoice_link;
                }
            }

            if (Schema::hasTable('notification_logs')) {
                try {
                    NotificationLog::create([
                        'customer_id' => $customer->id,
                        'phone' => $phone,
                        'message' => mb_substr($message, 0, 2000),
                        'notice_id' => null,
                        'status' => $success ? 'sent' : 'failed',
                        'error' => $error,
                        'meta' => $meta,
                        'sent_at' => now(),
                    ]);
                } catch (\Throwable $logEx) {
                    Log::warning('Failed to write payment confirmation notification log', [
                        'customer_id' => $customer->id,
                        'invoice_id' => $invoice?->id,
                        'error' => $logEx->getMessage(),
                    ]);
                }
            }

            return [
                'sent' => $success,
                'skipped' => false,
                'reason' => null,
                'error' => $error,
            ];
        });
    }

    private function findDuplicateReason(Customer $customer, ?Invoice $invoice, string $phone, string $digits): ?string
    {
        if (!Schema::hasTable('notification_logs')) {
            return null;
        }

        if ($invoice && $invoice->id) {
            $invoiceWindowStart = now()->subHours(self::INVOICE_DEDUP_HOURS);
            $invoiceAlreadyNotified = NotificationLog::query()
                ->where('status', 'sent')
                ->where('created_at', '>=', $invoiceWindowStart)
                ->where('message', 'like', '%' . self::CONFIRMATION_MARKER . '%')
                ->where(function ($query) use ($invoice) {
                    $query->where('meta->invoice_id', (int) $invoice->id)
                        ->orWhere('meta->invoice_id', (string) $invoice->id);

                    if (!empty($invoice->invoice_link)) {
                        $query->orWhere('meta->invoice_link', (string) $invoice->invoice_link);
                    }
                })
                ->exists();

            if ($invoiceAlreadyNotified) {
                return 'duplicate_invoice_confirmation';
            }
        }

        $tail = strlen($digits) >= 9 ? substr($digits, -9) : $digits;
        $cooldownStart = now()->subMinutes(self::CUSTOMER_COOLDOWN_MINUTES);

        $customerAlreadyNotified = NotificationLog::query()
            ->where('status', 'sent')
            ->where('created_at', '>=', $cooldownStart)
            ->where('message', 'like', '%' . self::CONFIRMATION_MARKER . '%')
            ->where(function ($query) use ($customer, $phone, $tail) {
                $query->where('customer_id', $customer->id)
                    ->orWhere('phone', $phone);

                if ($tail !== '') {
                    $query->orWhere('phone', 'like', '%' . $tail);
                }
            })
            ->exists();

        if ($customerAlreadyNotified) {
            return 'duplicate_customer_cooldown';
        }

        return null;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withLock(string $key, callable $callback): mixed
    {
        try {
            $lock = Cache::lock($key, 15);
            return $lock->block(5, $callback);
        } catch (\Throwable) {
            return $callback();
        }
    }
}
