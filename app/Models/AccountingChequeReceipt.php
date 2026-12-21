<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingChequeReceipt extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_cheque_receipts';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_DEPOSITED = 'deposited';

    public const STATUS_CLEARED = 'cleared';

    public const STATUS_BOUNCED = 'bounced';

    public const STATUSES = [
        self::STATUS_RECEIVED,
        self::STATUS_DEPOSITED,
        self::STATUS_CLEARED,
        self::STATUS_BOUNCED,
    ];

    protected $fillable = [
        'tenant_id',
        'bank_account_id',
        'payer_name',
        'payer_phone',
        'payer_email',
        'payer_user_id',
        'payer_bank_name',
        'cheque_number',
        'cheque_date',
        'received_date',
        'deposit_date',
        'amount',
        'counter_account_id',
        'status',
        'cleared_at',
        'bounced_at',
        'bounce_reason',
        'bank_charge',
        'recollection_count',
        'recollected_at',
        'bank_transaction_id',
        'related_module',
        'reference_number',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'cheque_date' => 'date:Y-m-d',
            'received_date' => 'date:Y-m-d',
            'deposit_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'cleared_at' => 'datetime',
            'bounced_at' => 'datetime',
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

    public function payerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_user_id');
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
