<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingSalaryExpense extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_salary_expenses';

    public const STAFF_TEACHING = 'teaching';

    public const STAFF_NON_TEACHING = 'non_teaching';

    public const STAFF_PART_TIME = 'part_time';

    public const STAFF_CONTRACT = 'contract';

    public const STAFF_TYPES = [
        self::STAFF_TEACHING,
        self::STAFF_NON_TEACHING,
        self::STAFF_PART_TIME,
        self::STAFF_CONTRACT,
    ];

    protected $fillable = [
        'tenant_id',
        'source_type',
        'source_id',
        'staff_type',
        'staff_id',
        'department',
        'gross_amount',
        'pf_amount',
        'tax_amount',
        'other_deductions',
        'net_amount',
        'expense_date',
        'paid_date',
        'voucher_id',
        'payment_voucher_id',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'gross_amount' => 'decimal:2',
            'pf_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'other_deductions' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'expense_date' => 'date:Y-m-d',
            'paid_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'voucher_id');
    }

    public function paymentVoucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'payment_voucher_id');
    }
}
