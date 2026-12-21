<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingChequeIssue extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_cheque_issues';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_CLEARED = 'cleared';

    public const STATUS_BOUNCED = 'bounced';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_STALE = 'stale';

    public const STATUSES = [
        self::STATUS_ISSUED,
        self::STATUS_DELIVERED,
        self::STATUS_CLEARED,
        self::STATUS_BOUNCED,
        self::STATUS_CANCELLED,
        self::STATUS_STALE,
    ];

    public const FAVORING_ORDER = 'order';

    public const FAVORING_BEARER = 'bearer';

    public const FAVORINGS = [self::FAVORING_ORDER, self::FAVORING_BEARER];

    protected $fillable = [
        'tenant_id',
        'bank_account_id',
        'cheque_book_id',
        'cheque_number',
        'payee_name',
        'amount',
        'issue_date',
        'purpose',
        'favoring',
        'counter_account_id',
        'status',
        'delivered_at',
        'cleared_at',
        'bounced_at',
        'bounce_reason',
        'cancelled_at',
        'cancel_reason',
        'stale_at',
        'bank_charge',
        'recollection_count',
        'recollected_at',
        'bank_transaction_id',
        'related_module',
        'reference_number',
        'document_path',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'issue_date' => 'date:Y-m-d',
            'delivered_at' => 'datetime',
            'cleared_at' => 'datetime',
            'bounced_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'stale_at' => 'datetime',
            'bank_charge' => 'decimal:2',
            'recollection_count' => 'integer',
            'recollected_at' => 'datetime',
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

    public function chequeBook(): BelongsTo
    {
        return $this->belongsTo(AccountingChequeBook::class, 'cheque_book_id');
    }

    public function counterAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'counter_account_id');
    }

    public function bankTransaction(): BelongsTo
    {
        return $this->belongsTo(AccountingBankTransaction::class, 'bank_transaction_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
