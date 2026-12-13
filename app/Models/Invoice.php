<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    protected $fillable = [
        'customer_id',
        'invoice_date',
        'due_date',
        'amount',
        'status',
        'invoice_link',
        'document_token',
        'pdf_path',
        'pdf_hash',
        'signature_meta',
        'document_generated_at',
        'whatsapp_status',
        'whatsapp_error',
        'whatsapp_sent_at',
        'paid_at',
        'qris_payment_time',
        'qris_sender',
        'qris_transaction_number',
        'qris_unique_code',
        'qris_expected_amount',
        'qris_expired_at',
        'qris_dynamic_payload',
        'received_via_payment_method_id',
        'received_via_payment_receipt_option_id',
        'include_in_mutation',
        'payment_receiver_user_id',
        'bukti_pembayaran',
        'tolak_info',
    ];

    protected $casts = [
        'invoice_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'paid_at' => 'datetime',
        'qris_payment_time' => 'datetime',
        'qris_expired_at' => 'datetime',
        'qris_expected_amount' => 'decimal:2',
        'signature_meta' => 'array',
        'document_generated_at' => 'datetime',
        'whatsapp_sent_at' => 'datetime',
        'amount' => 'decimal:0',
        'include_in_mutation' => 'boolean',
    ];

    public function setBuktiPembayaranAttribute($value): void
    {
        if ($value === null) {
            $this->attributes['bukti_pembayaran'] = null;
            return;
        }

        if (is_array($value) || is_object($value)) {
            $this->attributes['bukti_pembayaran'] = null;
            return;
        }

        $normalized = trim((string) $value);
        if ($normalized === '') {
            $this->attributes['bukti_pembayaran'] = null;
            return;
        }

        $invalidMarkers = ['0', '1', 'false', 'null'];
        if (in_array(strtolower($normalized), $invalidMarkers, true)) {
            $this->attributes['bukti_pembayaran'] = null;
            return;
        }

        $this->attributes['bukti_pembayaran'] = $normalized;
    }
    public function isInstallationInvoice(): bool
    {
        return str_starts_with(strtolower(trim((string) $this->invoice_link)), 'inv_inst_');
    }

    public function customer()
    {
        return $this->belongsTo(\App\Models\Customer::class)->withTrashed();
    }

    public function receivedViaPaymentMethod()
    {
        return $this->belongsTo(\App\Models\PaymentMethod::class, 'received_via_payment_method_id');
    }

    public function receivedViaPaymentReceiptOption()
    {
        return $this->belongsTo(\App\Models\PaymentReceiptOption::class, 'received_via_payment_receipt_option_id');
    }

    public function paymentReceiver()
    {
        return $this->belongsTo(\App\Models\User::class, 'payment_receiver_user_id');
    }

    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function borrowerLoans()
    {
        return $this->hasMany(BorrowerLoan::class);
    }

    public function paymentCaptures()
    {
        return $this->hasMany(BillingPaymentCapture::class);
    }

    public function approvedPaymentCapture()
    {
        return $this->hasOne(BillingPaymentCapture::class)->where('match_status', 'approved');
    }

    public function qrisWebhookLogs()
    {
        return $this->hasMany(QrisWebhookLog::class);
    }

    public function settledQrisWebhookLog()
    {
        return $this->hasOne(QrisWebhookLog::class)->ofMany(
            ['id' => 'max'],
            fn ($query) => $query->where('status', 'settled')
        );
    }
}
