<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingYearClosing extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_year_closings';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'tenant_id',
        'fiscal_year',
        'period_start',
        'period_end',
        'status',
        'checklist',
        'checklist_complete',
        'total_income',
        'total_expense',
        'net_surplus',
        'closing_voucher_id',
        'income_summary_account_id',
        'retained_surplus_account_id',
        'closed_at',
        'closed_by',
        'archive_path',
        'audit_package_path',
        'report_snapshot',
        'closing_entries',
        'opening_balance_snapshot',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'checklist' => 'array',
            'checklist_complete' => 'boolean',
            'total_income' => 'decimal:2',
            'total_expense' => 'decimal:2',
            'net_surplus' => 'decimal:2',
            'closed_at' => 'datetime',
            'report_snapshot' => 'array',
            'closing_entries' => 'array',
            'opening_balance_snapshot' => 'array',
            'is_demo' => 'boolean',
            'fiscal_year' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function closingVoucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'closing_voucher_id');
    }

    public function incomeSummaryAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'income_summary_account_id');
    }

    public function retainedSurplusAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'retained_surplus_account_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
