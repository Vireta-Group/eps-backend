<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingPettyCashVoucher extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_petty_cash_vouchers';

    protected $fillable = [
        'tenant_id',
        'fund_id',
        'request_id',
        'expense_id',
        'voucher_number',
        'voucher_date',
        'amount',
        'purpose',
        'receipt_path',
        'expense_account_id',
        'voucher_id',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'voucher_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(AccountingPettyCashFund::class, 'fund_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(AccountingPettyCashRequest::class, 'request_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(AccountingExpense::class, 'expense_id');
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'voucher_id');
    }
}
