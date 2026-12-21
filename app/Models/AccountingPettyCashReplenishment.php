<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingPettyCashReplenishment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_petty_cash_replenishments';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id',
        'fund_id',
        'replenishment_number',
        'amount',
        'request_date',
        'status',
        'payment_method',
        'reference_number',
        'notes',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'voucher_id',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'request_date' => 'date:Y-m-d',
            'approved_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(AccountingPettyCashFund::class, 'fund_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'voucher_id');
    }
}
