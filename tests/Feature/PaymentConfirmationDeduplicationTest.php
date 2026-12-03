<?php

namespace Tests\Feature;

use App\Models\BillingPaymentCapture;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\NotificationLog;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\DynamicQrisService;
use App\Services\FinancialLedgerService;
use App\Services\MikroTikService;
use App\Services\PaymentCaptureNotificationService;
use App\Services\PaymentConfirmationNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class PaymentConfirmationDeduplicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $mockMikrotik = Mockery::mock(MikroTikService::class);
        $mockMikrotik->shouldReceive('connect')->byDefault();
        $mockMikrotik->shouldReceive('unrestrictUser')->byDefault()->andReturn(['success' => true]);
        $mockMikrotik->shouldReceive('clearMikrotikCache')->byDefault();
        $mockMikrotik->shouldReceive('disconnect')->byDefault();
        $this->app->instance(MikroTikService::class, $mockMikrotik);

        $mockLedger = Mockery::mock(FinancialLedgerService::class);
        $mockLedger->shouldReceive('syncInvoicePayment')->byDefault()->andReturn(null);
        $this->app->instance(FinancialLedgerService::class, $mockLedger);

        Http::fake([
            '*/send-bulk' => Http::response([
                'success' => true,
                'results' => [['phone' => '085789627398', 'success' => true]],
            ], 200),
            '*/send' => Http::response(['success' => true], 200),
        ]);
    }

    public function test_qris_webhook_followed_by_manual_admin_confirm_sends_only_one_whatsapp(): void
    {
        SiteSetting::set(DynamicQrisService::SETTING_WEBHOOK_SECRET, 'dedup-secret');

        $admin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'can_confirm_payments' => true,
        ]);

        $customer = Customer::create([
            'name' => 'Pelanggan Dedup',
            'phone' => '085789627398',
            'status' => 'active',
            'due_date' => now()->addDays(2),
        ]);

        $invoice = Invoice::create([
            'customer_id' => $customer->id,
            'invoice_link' => 'INV-DEDUP-001',
            'amount' => 150000,
            'qris_unique_code' => 123,
            'qris_expected_amount' => 150123,
            'qris_expired_at' => now()->addHours(3),
            'status' => 'unpaid',
            'invoice_date' => now(),
            'due_date' => now()->addDays(2),
        ]);

        // 1. MacroDroid QRIS webhook melunasi invoice & kirim WA pertama
        $this->postJson('/api/qris/webhook', [
            'title' => 'GoBiz',
            'text' => 'Pembayaran QRIS sebesar Rp 150.123 berhasil diterima dari PELANGGAN DEDUP. Ref: GOPAYDEDUP01',
            'device_name' => 'HP-MacroDroid',
        ], [
            'X-QRIS-SECRET' => 'dedup-secret',
        ])->assertOk()->assertJsonPath('status', 'settled');

        // 2. Admin dari tab browser lama menekan Konfirmasi di kedua endpoint
        $this->actingAs($admin)
            ->postJson('/api/billing/invoice/' . $invoice->id . '/confirm', [
                'paid_amount' => 150000,
            ])
            ->assertOk();

        $this->actingAs($admin)
            ->post('/invoice/' . $invoice->id . '/konfirmasi', [
                'paid_amount' => 150000,
            ]);

        // 3. Hanya 1 pesan konfirmasi WhatsApp yang terkirim
        $logs = NotificationLog::query()
            ->where('customer_id', $customer->id)
            ->where('message', 'like', '%TERIMA KASIH ATAS PEMBAYARANNYA%')
            ->get();

        $this->assertCount(1, $logs);
        Http::assertSentCount(1);
    }

    public function test_wa_capture_confirmation_after_qris_webhook_is_skipped_by_dedup_guard(): void
    {
        SiteSetting::set(DynamicQrisService::SETTING_WEBHOOK_SECRET, 'dedup-secret');

        $customer = Customer::create([
            'name' => 'Pelanggan Race',
            'phone' => '+62 857-8962-7398',
            'status' => 'active',
            'due_date' => now()->addDays(2),
        ]);

        $invoice = Invoice::create([
            'customer_id' => $customer->id,
            'invoice_link' => 'INV-DEDUP-002',
            'amount' => 200000,
            'qris_unique_code' => 234,
            'qris_expected_amount' => 200234,
            'qris_expired_at' => now()->addHours(3),
            'status' => 'unpaid',
            'invoice_date' => now(),
            'due_date' => now()->addDays(2),
        ]);

        $this->postJson('/api/qris/webhook', [
            'title' => 'GoBiz',
            'text' => 'Pembayaran QRIS sebesar Rp 200.234 berhasil diterima. Ref: GOPAYDEDUP02',
            'device_name' => 'HP-MacroDroid',
        ], [
            'X-QRIS-SECRET' => 'dedup-secret',
        ])->assertOk();

        // Simulasi capture WA AI yang tetap memanggil notifyAutoApproved untuk invoice/pelanggan yang sama
        $capture = BillingPaymentCapture::query()->create([
            'source' => 'whatsapp_webhook',
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'amount' => 200234,
            'paid_date' => now()->toDateString(),
            'match_status' => 'approved',
            'fingerprint' => 'fp-dedup-002',
        ]);

        app(PaymentCaptureNotificationService::class)->notifyAutoApproved($capture);

        $logs = NotificationLog::query()
            ->where('customer_id', $customer->id)
            ->where('message', 'like', '%TERIMA KASIH ATAS PEMBAYARANNYA%')
            ->get();

        $this->assertCount(1, $logs);
        Http::assertSentCount(1);
    }

    public function test_same_customer_cooldown_prevents_double_thank_you_even_across_different_invoices(): void
    {
        $customer = Customer::create([
            'name' => 'Pelanggan Multi Invoice',
            'phone' => '085789627398',
            'status' => 'active',
            'due_date' => now()->addDays(5),
        ]);

        $invoice1 = Invoice::create([
            'customer_id' => $customer->id,
            'invoice_link' => 'INV-DEDUP-003A',
            'amount' => 150000,
            'status' => 'paid',
            'paid_at' => now(),
            'invoice_date' => now()->subMonth(),
            'due_date' => now(),
        ]);

        $invoice2 = Invoice::create([
            'customer_id' => $customer->id,
            'invoice_link' => 'INV-DEDUP-003B',
            'amount' => 150000,
            'status' => 'paid',
            'paid_at' => now(),
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
        ]);

        $guard = app(PaymentConfirmationNotificationService::class);

        $first = $guard->sendForPaidInvoice($customer, $invoice1, 'billing_auto_payment_confirm');
        $second = $guard->sendForPaidInvoice($customer, $invoice2, 'qris_webhook_payment_confirm');

        $this->assertTrue($first['sent']);
        $this->assertFalse($first['skipped']);

        $this->assertFalse($second['sent']);
        $this->assertTrue($second['skipped']);
        $this->assertSame('duplicate_customer_cooldown', $second['reason']);

        Http::assertSentCount(1);
    }
}
