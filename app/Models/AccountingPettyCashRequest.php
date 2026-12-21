<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingPettyCashRequest extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_petty_cash_requests';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'tenant_id',
        'fund_id',
        'request_number',
        'amount',
        'purpose',
        'approver_id',
        'requested_by',
        'status',
        'approved_by',
        'approved_at',
        'issued_at',
        'rejection_reason',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'issued_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(AccountingPettyCashFund::class, 'fund_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
