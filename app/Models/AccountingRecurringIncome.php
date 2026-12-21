<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingRecurringIncome extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_recurring_incomes';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_QUARTERLY = 'quarterly';

    public const FREQUENCY_YEARLY = 'yearly';

    public const FREQUENCIES = [self::FREQUENCY_MONTHLY, self::FREQUENCY_QUARTERLY, self::FREQUENCY_YEARLY];

    protected $fillable = [
        'tenant_id',
        'income_account_id',
        'income_category_id',
        'amount',
        'frequency',
        'start_date',
        'end_date',
        'auto_record',
        'next_run_date',
        'last_processed_at',
        'last_reminded_at',
        'is_active',
        'description',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'next_run_date' => 'date:Y-m-d',
            'auto_record' => 'boolean',
            'last_processed_at' => 'datetime',
            'last_reminded_at' => 'datetime',
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function incomeAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'income_account_id');
    }

    public function incomeCategory(): BelongsTo
    {
        return $this->belongsTo(AccountingIncomeCategory::class, 'income_category_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(AccountingIncomeEntry::class, 'recurring_income_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
