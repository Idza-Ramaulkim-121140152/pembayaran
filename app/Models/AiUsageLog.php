<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiUsageLog extends Model
{
    protected $fillable = [
        'feature',
        'mode',
        'model',
        'status',
        'prompt_tokens',
        'completion_tokens',
        'total_tokens',
        'cost_usd',
        'duration_ms',
        'error_message',
        'meta',
    ];

    protected $casts = [
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'total_tokens' => 'integer',
        'cost_usd' => 'float',
        'duration_ms' => 'integer',
        'meta' => 'array',
    ];
}
