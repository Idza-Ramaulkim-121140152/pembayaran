<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WaPendingAiReply extends Model
{
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PENDING = 'pending';
    public const STATUS_REPLIED_BY_AI = 'replied_by_ai';
    public const STATUS_CANCELLED_BY_HUMAN = 'cancelled_by_human';
    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'sender_phone',
        'sender_lid',
        'clean_phone',
        'sender_name',
        'message',
        'message_id',
        'status',
        'received_at',
        'reply_due_at',
        'processed_at',
        'notes',
    ];

    protected $casts = [
        'received_at' => 'datetime',
        'reply_due_at' => 'datetime',
        'processed_at' => 'datetime',
    ];
}
