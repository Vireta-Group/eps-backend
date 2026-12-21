<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingBankStatementLine extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_bank_statement_lines';

    public const TYPE_CREDIT = 'credit';

    public const TYPE_DEBIT = 'debit';

    public const TYPES = [self::TYPE_CREDIT, self::TYPE_DEBIT];

    public const MATCH_AUTO = 'auto';

    public const MATCH_MANUAL = 'manual';

    protected $fillable = [
        'tenant_id',
        'bank_statement_id',
        'bank_account_id',
        'line_number',
        'txn_date',
        'description',
        'reference_number',
        'cheque_number',
        'type',
        'amount',
        'balance',
        'matched_transaction_id',
        'match_type',
        'matched_at',
        'matched_by',
        'is_reconciled',
        'reconciliation_id',
    ];

    protected function casts(): array
    {
        return [
            'txn_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'balance' => 'decimal:2',
            'line_number' => 'integer',
            'matched_at' => 'datetime',
            'is_reconciled' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(AccountingBankStatement::class, 'bank_statement_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingBankAccount::class, 'bank_account_id');
    }

    public function matchedTransaction(): BelongsTo
    {
        return $this->belongsTo(AccountingBankTransaction::class, 'matched_transaction_id');
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(AccountingBankReconciliation::class, 'reconciliation_id');
    }

    public function matcher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'matched_by');
    }
}
