<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingBankAccount extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_bank_accounts';

    public const KIND_BANK = 'bank';

    public const KIND_MOBILE = 'mobile_banking';

    public const KINDS = [self::KIND_BANK, self::KIND_MOBILE];

    public const TYPES = ['current', 'savings', 'fixed_deposit', 'merchant'];

    public const MOBILE_PROVIDERS = ['bkash', 'nagad', 'rocket'];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_INACTIVE];

    protected $fillable = [
        'tenant_id',
        'account_id',
        'account_kind',
        'bank_name',
        'branch_name',
        'account_number',
        'account_name',
        'account_type',
        'routing_number',
        'swift_code',
        'mobile_provider',
        'opening_balance',
        'opening_date',
        'current_balance',
        'status',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:2',
            'opening_date' => 'date:Y-m-d',
            'current_balance' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(AccountingBankTransaction::class, 'bank_account_id');
    }

    public function transferTransactions(): HasMany
    {
        return $this->hasMany(AccountingBankTransaction::class, 'transfer_bank_account_id');
    }

    public function chequeBooks(): HasMany
    {
        return $this->hasMany(AccountingChequeBook::class, 'bank_account_id');
    }

    public function chequeIssues(): HasMany
    {
        return $this->hasMany(AccountingChequeIssue::class, 'bank_account_id');
    }

    public function chequeReceipts(): HasMany
    {
        return $this->hasMany(AccountingChequeReceipt::class, 'bank_account_id');
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(AccountingBankReconciliation::class, 'bank_account_id');
    }

    public function statements(): HasMany
    {
        return $this->hasMany(AccountingBankStatement::class, 'bank_account_id');
    }

    public function statementLines(): HasMany
    {
        return $this->hasMany(AccountingBankStatementLine::class, 'bank_account_id');
    }
}
