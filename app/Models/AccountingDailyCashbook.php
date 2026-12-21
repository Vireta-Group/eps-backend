<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingDailyCashbook extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_daily_cashbooks';

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_CLOSED];

    public const OPENING_SOURCES = ['manual', 'previous_closing', 'ledger_balances'];

    public const DISCREPANCY_MATCHED = 'matched';

    public const DISCREPANCY_SHORTAGE = 'shortage';

    public const DISCREPANCY_EXCESS = 'excess';

    protected $fillable = [
        'tenant_id',
        'cashbook_date',
        'status',
        'opening_cash_in_hand',
        'opening_bank_balance',
        'opening_source',
        'cash_count_opening',
        'opening_discrepancy',
        'opening_discrepancy_reason',
        'opening_adjustment_voucher_id',
        'day_started_at',
        'day_started_by',
        'total_receipts',
        'total_payments',
        'closing_cash_in_hand',
        'closing_bank_balance',
        'closing_total',
        'physical_cash_count',
        'closing_discrepancy',
        'closing_discrepancy_type',
        'closing_discrepancy_reason',
        'denominations',
        'closed_at',
        'closed_by',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'cashbook_date' => 'date:Y-m-d',
            'opening_cash_in_hand' => 'decimal:2',
            'opening_bank_balance' => 'decimal:2',
            'cash_count_opening' => 'decimal:2',
            'opening_discrepancy' => 'decimal:2',
            'day_started_at' => 'datetime',
            'total_receipts' => 'decimal:2',
            'total_payments' => 'decimal:2',
            'closing_cash_in_hand' => 'decimal:2',
            'closing_bank_balance' => 'decimal:2',
            'closing_total' => 'decimal:2',
            'physical_cash_count' => 'decimal:2',
            'closing_discrepancy' => 'decimal:2',
            'denominations' => 'array',
            'closed_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function openingAdjustmentVoucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'opening_adjustment_voucher_id');
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'day_started_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
