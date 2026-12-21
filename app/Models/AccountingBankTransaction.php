<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingBankTransaction extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_bank_transactions';

    public const TYPE_DEPOSIT = 'deposit';

    public const TYPE_WITHDRAWAL = 'withdrawal';

    public const TYPE_BANK_TRANSFER = 'bank_transfer';

    public const TYPE_BANK_CHARGE = 'bank_charge';

    public const TYPE_INTEREST_RECEIVED = 'interest_received';

    public const TYPE_CHEQUE_DEPOSIT = 'cheque_deposit';

    public const TYPE_CHEQUE_PAYMENT = 'cheque_payment';

    public const TYPES = [
        self::TYPE_DEPOSIT,
        self::TYPE_WITHDRAWAL,
        self::TYPE_BANK_TRANSFER,
        self::TYPE_BANK_CHARGE,
        self::TYPE_INTEREST_RECEIVED,
        self::TYPE_CHEQUE_DEPOSIT,
        self::TYPE_CHEQUE_PAYMENT,
    ];

    public const DIRECTION_DEBIT = 'debit';

    public const DIRECTION_CREDIT = 'credit';

    public const DIRECTIONS = [self::DIRECTION_DEBIT, self::DIRECTION_CREDIT];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REVERSED = 'reversed';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REVERSED];

    protected $fillable = [
        'tenant_id',
        'bank_account_id',
        'transfer_bank_account_id',
        'transaction_type',
        'txn_date',
        'amount',
        'direction',
        'counter_account_id',
        'narration',
        'reference_number',
        'related_module',
        'document_path',
        'cheque_issue_id',
        'cheque_receipt_id',
        'status',
        'voucher_id',
        'reversal_voucher_id',
        'approved_by',
        'approved_at',
        'reversed_by',
        'reversed_at',
        'reversal_reason',
        'is_reconciled',
        'reconciled_at',
        'reconciliation_id',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'txn_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'reversed_at' => 'datetime',
            'is_reconciled' => 'boolean',
            'reconciled_at' => 'datetime',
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

    public function transferBankAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingBankAccount::class, 'transfer_bank_account_id');
    }

    public function counterAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'counter_account_id');
    }

    public function chequeIssue(): BelongsTo
    {
        return $this->belongsTo(AccountingChequeIssue::class, 'cheque_issue_id');
    }

    public function chequeReceipt(): BelongsTo
    {
        return $this->belongsTo(AccountingChequeReceipt::class, 'cheque_receipt_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'voucher_id');
    }

    public function reversalVoucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'reversal_voucher_id');
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(AccountingBankReconciliation::class, 'reconciliation_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
