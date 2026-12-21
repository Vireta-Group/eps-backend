<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingBankReconciliationItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_bank_reconciliation_items';

    public const TYPE_DEPOSIT_IN_TRANSIT = 'deposit_in_transit';

    public const TYPE_OUTSTANDING_CHEQUE = 'outstanding_cheque';

    public const TYPE_BANK_ERROR = 'bank_error';

    public const TYPE_SYSTEM_ERROR = 'system_error';

    public const TYPES = [
        self::TYPE_DEPOSIT_IN_TRANSIT,
        self::TYPE_OUTSTANDING_CHEQUE,
        self::TYPE_BANK_ERROR,
        self::TYPE_SYSTEM_ERROR,
    ];

    public const DIRECTION_ADD = 'add';

    public const DIRECTION_LESS = 'less';

    public const DIRECTIONS = [self::DIRECTION_ADD, self::DIRECTION_LESS];

    protected $fillable = [
        'tenant_id',
        'reconciliation_id',
        'item_type',
        'direction',
        'amount',
        'description',
        'transaction_id',
        'statement_line_id',
        'is_auto',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'is_auto' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(AccountingBankReconciliation::class, 'reconciliation_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(AccountingBankTransaction::class, 'transaction_id');
    }

    public function statementLine(): BelongsTo
    {
        return $this->belongsTo(AccountingBankStatementLine::class, 'statement_line_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
