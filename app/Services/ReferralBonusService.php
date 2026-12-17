<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\ReferralBonus;
use Illuminate\Support\Facades\Schema;

class ReferralBonusService
{
    /**
     * Terapkan bonus Ajak Teman bertipe 'bill_discount' yang masih pending ke tagihan bulanan baru.
     * Hanya berlaku 1 kali pada tagihan berikutnya (tidak berulang di bulan-bulan selanjutnya).
     */
    public function applyPendingDiscountsToInvoice(Invoice $invoice): float
    {
        if (!Schema::hasTable('referral_bonuses') || !Schema::hasColumn('referral_bonuses', 'reward_type')) {
            return 0.0;
        }

        if ($invoice->isInstallationInvoice() || !$invoice->customer_id) {
            return 0.0;
        }

        $currentAmount = (float) $invoice->amount;
        if ($currentAmount <= 0) {
            return 0.0;
        }

        $pendingDiscounts = ReferralBonus::query()
            ->where('referrer_customer_id', $invoice->customer_id)
            ->where('reward_type', ReferralBonus::REWARD_BILL_DISCOUNT)
            ->where('status', ReferralBonus::STATUS_PENDING)
            ->whereNull('applied_invoice_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($pendingDiscounts->isEmpty()) {
            return 0.0;
        }

        $totalAvailableDiscount = (float) $pendingDiscounts->sum('total_bonus');
        if ($totalAvailableDiscount <= 0) {
            return 0.0;
        }

        $appliedDiscount = min($currentAmount, $totalAvailableDiscount);
        $invoice->amount = max(0, $currentAmount - $appliedDiscount);
        $invoice->save();

        $now = now();
        foreach ($pendingDiscounts as $bonus) {
            $bonus->status = ReferralBonus::STATUS_PAID;
            $bonus->payment_method = 'bill_discount';
            $bonus->paid_at = $now;
            $bonus->applied_invoice_id = $invoice->id;
            $bonus->applied_at = $now;
            $bonus->save();
        }

        return $appliedDiscount;
    }
}
