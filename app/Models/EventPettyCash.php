<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventPettyCash extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_petty_cashes';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_CLOSED];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'title',
        'fund_amount',
        'spent_amount',
        'replenished_amount',
        'returned_amount',
        'balance',
        'custodian_name',
        'custodian_id',
        'status',
        'allocated_by',
        'allocated_at',
        'closed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'fund_amount' => 'decimal:2',
            'spent_amount' => 'decimal:2',
            'replenished_amount' => 'decimal:2',
            'returned_amount' => 'decimal:2',
            'balance' => 'decimal:2',
            'allocated_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function custodian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'custodian_id');
    }

    public function allocator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allocated_by');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(EventPettyCashTransaction::class, 'petty_cash_id')->orderBy('transaction_date')->orderBy('created_at');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(EventExpense::class, 'petty_cash_id');
    }
}
