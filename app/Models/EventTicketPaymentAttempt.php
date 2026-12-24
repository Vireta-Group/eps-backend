<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventTicketPaymentAttempt extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_ticket_payment_attempts';

    public const STATUS_INITIATED = 'initiated';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_INITIATED,
        self::STATUS_SUCCESS,
        self::STATUS_FAILED,
    ];

    protected $fillable = [
        'tenant_id',
        'order_id',
        'method',
        'amount',
        'status',
        'transaction_id',
        'gateway_reference',
        'failure_reason',
        'attempted_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'attempted_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(EventTicketOrder::class, 'order_id');
    }
}
