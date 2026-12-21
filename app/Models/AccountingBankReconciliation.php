<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingBankReconciliation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_bank_reconciliations';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_LOCKED = 'locked';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_LOCKED];

    protected $fillable = [
        'tenant_id',
        'bank_account_id',
        'period_month',
        'period_start',
        'period_end',
        'statement_date',
        'opening_balance',
        'statement_closing_balance',
        'system_balance',
        'adjusted_bank_balance',
        'adjusted_book_balance',
        'status',
        'notes',
        'locked_at',
        'locked_by',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'statement_date' => 'date:Y-m-d',
            'opening_balance' => 'decimal:2',
            'statement_closing_balance' => 'decimal:2',
            'system_balance' => 'decimal:2',
            'adjusted_bank_balance' => 'decimal:2',
            'adjusted_book_balance' => 'decimal:2',
            'locked_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingBankAccount::class, 'bank_account_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountingBankReconciliationItem::class, 'reconciliation_id');
    }

    public function statementLines(): HasMany
    {
        return $this->hasMany(AccountingBankStatementLine::class, 'reconciliation_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(AccountingBankTransaction::class, 'reconciliation_id');
    }

    public function locker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
