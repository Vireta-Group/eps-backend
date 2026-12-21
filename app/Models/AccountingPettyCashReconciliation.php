<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingPettyCashReconciliation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_petty_cash_reconciliations';

    protected $fillable = [
        'tenant_id',
        'fund_id',
        'reconciliation_date',
        'book_balance',
        'physical_cash',
        'discrepancy',
        'notes',
        'reconciled_by',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'reconciliation_date' => 'date:Y-m-d',
            'book_balance' => 'decimal:2',
            'physical_cash' => 'decimal:2',
            'discrepancy' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(AccountingPettyCashFund::class, 'fund_id');
    }
}
