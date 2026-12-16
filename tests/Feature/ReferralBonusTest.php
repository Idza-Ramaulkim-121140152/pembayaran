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
}
