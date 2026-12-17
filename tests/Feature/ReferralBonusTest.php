<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\FinancialTransaction;
use App\Models\ReferralBonus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReferralBonusTest extends TestCase
{
    use RefreshDatabase;

    public function test_referral_bonus_creates_pending_and_deducts_mutasi_when_confirmed(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPERADMIN]);

        // Saldo awal mutasi Rp 500.000
        FinancialTransaction::create([
            'type' => 'income',
            'source' => 'invoice',
            'category' => 'subscription',
            'description' => 'Pembayaran awal',
            'amount' => 500000,
            'transaction_date' => now()->toDateString(),
            'status' => FinancialTransaction::STATUS_CONFIRMED,
        ]);

        $referrer = Customer::create([
            'name' => 'Siti Pengajak',
            'phone' => '081211112222',
            'is_active' => true,
        ]);

        $referred = Customer::create([
            'name' => 'Budi Diajak',
            'phone' => '081233334444',
            'is_active' => true,
        ]);

        // 1. Catat kelipatan 2 pelanggan (2 x Rp 25.000 = Rp 50.000) sebagai pending -> mutasi belum terpotong
        $createRes = $this->actingAs($admin)->postJson('/api/referral-bonuses', [
            'referrer_customer_id' => $referrer->id,
            'referred_customer_id' => $referred->id,
            'bonus_per_referral' => 25000,
            'referral_count' => 2,
            'confirm_now' => false,
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.total_bonus', 50000);

        $bonusId = $createRes->json('data.id');
        $this->assertDatabaseMissing('financial_transactions', [
            'source' => 'referral_bonus',
            'reference_id' => $bonusId,
        ]);

        // 2. Konfirmasi sudah diberikan -> mutasi terpotong Rp 50.000
        $this->actingAs($admin)->postJson("/api/referral-bonuses/{$bonusId}/confirm", [
            'payment_method' => 'tunai',
            'notes' => 'Diserahkan tunai',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertDatabaseHas('financial_transactions', [
            'source' => 'referral_bonus',
            'reference_type' => ReferralBonus::class,
            'reference_id' => $bonusId,
            'type' => 'expense',
            'category' => 'promo_referral',
            'amount' => 50000,
            'status' => FinancialTransaction::STATUS_CONFIRMED,
        ]);

        // 3. Cek saldo mutasi berkurang menjadi Rp 450.000
        $summary = app(\App\Services\FinancialLedgerService::class)->getSummary();
        $this->assertEquals(450000.0, (float) $summary['balance']);

        // 4. Batalkan -> potongan mutasi dikembalikan menjadi Rp 500.000
        $this->actingAs($admin)->postJson("/api/referral-bonuses/{$bonusId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseMissing('financial_transactions', [
            'source' => 'referral_bonus',
            'reference_id' => $bonusId,
        ]);

        $summaryAfterCancel = app(\App\Services\FinancialLedgerService::class)->getSummary();
        $this->assertEquals(500000.0, (float) $summaryAfterCancel['balance']);
    }

    public function test_eligible_referred_customers_filters_60_days_excludes_claimed_and_sorts_newest_first(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPERADMIN]);

        $referrer = Customer::create([
            'name' => 'Pelanggan Lama',
            'phone' => '081100000001',
            'activation_date' => now()->subDays(200)->toDateString(),
            'is_active' => true,
        ]);

        $tooOld = Customer::create([
            'name' => 'Terlalu Lama',
            'phone' => '081100000002',
            'activation_date' => now()->subDays(61)->toDateString(),
            'is_active' => true,
        ]);

        $olderEligible = Customer::create([
            'name' => 'Baru 20 Hari',
            'phone' => '081100000003',
            'activation_date' => now()->subDays(20)->toDateString(),
            'is_active' => true,
        ]);

        $newestEligible = Customer::create([
            'name' => 'Paling Baru',
            'phone' => '081100000004',
            'activation_date' => now()->subDays(1)->toDateString(),
            'is_active' => true,
        ]);

        $res = $this->actingAs($admin)->getJson('/api/referral-bonuses');
        $res->assertOk();

        $eligibleIds = collect($res->json('eligible_referred_customers'))->pluck('id')->all();
        $this->assertSame([$newestEligible->id, $olderEligible->id], $eligibleIds);

        // Pelanggan > 60 hari ditolak saat submit
        $this->actingAs($admin)->postJson('/api/referral-bonuses', [
            'referrer_customer_id' => $referrer->id,
            'referred_customer_id' => $tooOld->id,
        ])->assertStatus(422);

        // Setelah newestEligible diklaim, tidak boleh muncul lagi di dropdown
        $this->actingAs($admin)->postJson('/api/referral-bonuses', [
            'referrer_customer_id' => $referrer->id,
            'referred_customer_id' => $newestEligible->id,
        ])->assertStatus(201);

        $resAfter = $this->actingAs($admin)->getJson('/api/referral-bonuses');
        $eligibleIdsAfter = collect($resAfter->json('eligible_referred_customers'))->pluck('id')->all();
        $this->assertSame([$olderEligible->id], $eligibleIdsAfter);
    }

    public function test_send_payment_info_wa_and_public_referral_claim_bank_submission(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            '*/send' => \Illuminate\Support\Facades\Http::response(['success' => true], 200),
        ]);

        $admin = User::factory()->create(['role' => User::ROLE_SUPERADMIN]);
        $referrer = Customer::create([
            'name' => 'Sony',
            'phone' => '6283840457092',
            'activation_date' => now()->subDays(90)->toDateString(),
            'is_active' => true,
        ]);
        $referred = Customer::create([
            'name' => 'sarwo edi',
            'phone' => '6283161779249',
            'activation_date' => now()->subDays(2)->toDateString(),
            'is_active' => true,
        ]);

        $createRes = $this->actingAs($admin)->postJson('/api/referral-bonuses', [
            'referrer_customer_id' => $referrer->id,
            'referred_customer_id' => $referred->id,
        ])->assertStatus(201);

        $bonusId = $createRes->json('data.id');
        $token = $createRes->json('data.referrer_token');
        $this->assertNotEmpty($token);

        // 1. Admin klik Kirim Info Pembayaran -> WA dikirim ke pengajak berisi link khusus
        $sendRes = $this->actingAs($admin)->postJson("/api/referral-bonuses/{$bonusId}/send-payment-info");
        $sendRes->assertOk();
        $this->assertStringContainsString('/referral-klaim/' . $token, (string) $sendRes->json('portal_url'));

        \Illuminate\Support\Facades\Http::assertSent(function ($request) use ($token) {
            return str_contains($request->url(), '/send')
                && ($request->data()['phone'] ?? null) === '6283840457092'
                && str_contains((string) ($request->data()['message'] ?? ''), '/referral-klaim/' . $token);
        });

        // 2. Pelanggan membuka link khusus tanpa login & melihat daftar orang yang diajak
        $this->getJson("/api/public/referral-claim/{$token}")
            ->assertOk()
            ->assertJsonPath('referrer.name', 'Sony')
            ->assertJsonPath('summary.total_referrals', 1)
            ->assertJsonPath('referrals.0.referred_name', 'sarwo edi');

        // 3. Pelanggan melengkapi info rekening bank
        $this->postJson("/api/public/referral-claim/{$token}/bank", [
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder' => 'Sony Setiawan',
        ])->assertOk();

        $this->assertDatabaseHas('referral_bonuses', [
            'id' => $bonusId,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder' => 'Sony Setiawan',
        ]);
    }

    public function test_bill_discount_option_reduces_next_monthly_invoice_once_and_does_not_deduct_mutasi(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPERADMIN]);

        $package = \App\Models\Package::create([
            'name' => 'Paket 200K',
            'price' => 200000,
            'speed' => '20 Mbps',
            'is_active' => true,
        ]);

        $referrer = Customer::create([
            'name' => 'Pelanggan A',
            'phone' => '628111111111',
            'package_type' => $package->name,
            'activation_date' => now()->subDays(90)->toDateString(),
            'is_active' => true,
        ]);

        $referred = Customer::create([
            'name' => 'Pelanggan B',
            'phone' => '628222222222',
            'package_type' => $package->name,
            'activation_date' => now()->subDays(2)->toDateString(),
            'is_active' => true,
        ]);

        // Catat bonus Rp 25.000, lalu pelanggan memilih opsi Potongan Tagihan Bulan Depan melalui link publik
        $createRes = $this->actingAs($admin)->postJson('/api/referral-bonuses', [
            'referrer_customer_id' => $referrer->id,
            'referred_customer_id' => $referred->id,
            'bonus_per_referral' => 25000,
            'referral_count' => 1,
        ])->assertStatus(201);

        $bonusId = $createRes->json('data.id');
        $token = $createRes->json('data.referrer_token');

        $this->postJson("/api/public/referral-claim/{$token}/reward-type", [
            'reward_type' => 'bill_discount',
        ])->assertOk();

        $this->assertDatabaseHas('referral_bonuses', [
            'id' => $bonusId,
            'reward_type' => 'bill_discount',
            'status' => 'pending',
        ]);

        // Bulan 1: Tagihan terbentuk -> harus menjadi 175.000 (200.000 - 25.000)
        $this->actingAs($admin)
            ->postJson("/api/billing/{$referrer->id}/create-invoice", ['amount' => 200000])
            ->assertOk();

        $month1Invoice = \App\Models\Invoice::where('customer_id', $referrer->id)->latest('id')->first();
        $this->assertNotNull($month1Invoice);
        $this->assertEquals(175000.0, (float) $month1Invoice->amount);

        // Bonus otomatis berstatus paid (terpakai), applied_invoice_id terisi, dan tidak ada mutasi keluar
        $this->assertDatabaseHas('referral_bonuses', [
            'id' => $bonusId,
            'status' => 'paid',
            'payment_method' => 'bill_discount',
            'applied_invoice_id' => $month1Invoice->id,
            'financial_transaction_id' => null,
        ]);
        $this->assertSame(0, FinancialTransaction::where('reference_type', 'referral_bonus')->count());

        // Bulan 2: Tanpa ajak teman lagi -> tagihan kembali normal 200.000
        $month1Invoice->update(['status' => 'paid', 'paid_at' => now()]);
        $this->travel(1)->months();
        $this->actingAs($admin)
            ->postJson("/api/billing/{$referrer->id}/create-invoice", ['amount' => 200000])
            ->assertOk();

        $month2Invoice = \App\Models\Invoice::where('customer_id', $referrer->id)->latest('id')->first();
        $this->assertNotNull($month2Invoice);
        $this->assertNotSame($month1Invoice->id, $month2Invoice->id);
        $this->assertEquals(200000.0, (float) $month2Invoice->amount);
    }
}
