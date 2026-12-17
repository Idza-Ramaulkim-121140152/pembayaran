<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReferralBonus extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID = 'paid';
    public const STATUS_CANCELLED = 'cancelled';

    public const REWARD_CASH = 'cash';
    public const REWARD_BILL_DISCOUNT = 'bill_discount';

    protected $fillable = [
        'referrer_customer_id',
        'referrer_name',
        'referrer_phone',
        'referrer_token',
        'referred_customer_id',
        'referred_name',
        'referred_phone',
        'bonus_per_referral',
        'referral_count',
        'total_bonus',
        'status',
        'reward_type',
        'paid_at',
        'paid_by',
        'payment_method',
        'bank_name',
        'account_number',
        'account_holder',
        'bank_submitted_at',
        'wa_notified_at',
        'notes',
        'financial_transaction_id',
        'applied_invoice_id',
        'applied_at',
        'created_by',
    ];

    protected $casts = [
        'bonus_per_referral' => 'float',
        'referral_count' => 'integer',
        'total_bonus' => 'float',
        'paid_at' => 'datetime',
        'applied_at' => 'datetime',
        'bank_submitted_at' => 'datetime',
        'wa_notified_at' => 'datetime',
    ];

    public static function generateReferrerToken(?int $customerId, ?string $phone, string $name): string
    {
        if ($customerId) {
            $seed = 'referral_customer:' . $customerId;
        } else {
            $cleanPhone = preg_replace('/\D/', '', (string) $phone);
            $seed = $cleanPhone !== ''
                ? 'referral_phone:' . $cleanPhone
                : 'referral_name:' . strtolower(trim($name));
        }

        return substr(hash_hmac('sha256', $seed, (string) config('app.key')), 0, 32);
    }

    public function referrerCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'referrer_customer_id');
    }

    public function referredCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'referred_customer_id');
    }

    public function paidByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function financialTransaction(): BelongsTo
    {
        return $this->belongsTo(FinancialTransaction::class, 'financial_transaction_id');
    }

    public function appliedInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'applied_invoice_id');
    }
}
