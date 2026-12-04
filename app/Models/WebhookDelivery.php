<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebhookDelivery extends Model
{
    use HasUuids;

    protected $table = 'webhook_deliveries';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DEAD = 'dead';

    /** Retry schedule per requirements: 3 attempts at 1min, 5min, 30min. */
    public const RETRY_DELAYS_MINUTES = [1, 5, 30];

    protected $fillable = [
        'tenant_id',
        'webhook_id',
        'event_key',
        'payload',
        'signature',
        'status',
        'response_code',
        'attempts',
        'next_retry_at',
        'delivered_at',
        'error_message',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'next_retry_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class);
    }

    public function nextRetryDelayMinutes(): ?int
    {
        $index = $this->attempts; // 0 failures → first retry after 1 min

        return self::RETRY_DELAYS_MINUTES[$index] ?? null;
    }
}
