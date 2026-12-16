<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReferralBonus extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID = 'paid';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'referrer_customer_id',
        'referrer_name',
        'referrer_phone',
        'referred_customer_id',
        'referred_name',
        'referred_phone',
        'bonus_per_referral',
        'referral_count',
        'total_bonus',
        'status',
        'paid_at',
        'paid_by',
        'payment_method',
        'notes',
        'financial_transaction_id',
        'created_by',
    ];

    protected $casts = [
        'bonus_per_referral' => 'float',
        'referral_count' => 'integer',
        'total_bonus' => 'float',
        'paid_at' => 'datetime',
    ];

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
}
