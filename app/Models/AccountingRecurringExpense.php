<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingRecurringExpense extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_recurring_expenses';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_QUARTERLY = 'quarterly';

    public const FREQUENCY_YEARLY = 'yearly';

    public const FREQUENCIES = [
        self::FREQUENCY_MONTHLY,
        self::FREQUENCY_QUARTERLY,
        self::FREQUENCY_YEARLY,
    ];

    public const AMOUNT_FIXED = 'fixed';

    public const AMOUNT_VARIABLE = 'variable';

    public const AMOUNT_TYPES = [self::AMOUNT_FIXED, self::AMOUNT_VARIABLE];

    protected $fillable = [
        'tenant_id',
        'vendor_id',
        'account_id',
        'name',
        'expense_type',
        'category',
        'amount_type',
        'amount',
        'frequency',
        'start_date',
        'end_date',
        'auto_post',
        'approval_required',
        'payment_method',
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
            'auto_post' => 'boolean',
            'approval_required' => 'boolean',
            'next_run_date' => 'date:Y-m-d',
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

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(AccountingExpense::class, 'recurring_expense_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
