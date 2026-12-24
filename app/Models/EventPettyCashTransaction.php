<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventPettyCashTransaction extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_petty_cash_transactions';

    public const TYPE_ALLOCATION = 'allocation';

    public const TYPE_EXPENSE = 'expense';

    public const TYPE_REPLENISHMENT = 'replenishment';

    public const TYPE_RETURN = 'return';

    public const TYPES = [
        self::TYPE_ALLOCATION,
        self::TYPE_EXPENSE,
        self::TYPE_REPLENISHMENT,
        self::TYPE_RETURN,
    ];

    protected $fillable = [
        'tenant_id',
        'petty_cash_id',
        'event_id',
        'expense_id',
        'transaction_type',
        'voucher_number',
        'transaction_date',
        'amount',
        'description',
        'recorded_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    public function pettyCash(): BelongsTo
    {
        return $this->belongsTo(EventPettyCash::class, 'petty_cash_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(EventExpense::class, 'expense_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
