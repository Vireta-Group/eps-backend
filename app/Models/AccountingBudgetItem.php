<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingBudgetItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_budget_items';

    public const LINE_INCOME = 'income';

    public const LINE_EXPENSE = 'expense';

    public const LINES = [self::LINE_INCOME, self::LINE_EXPENSE];

    public const ALLOCATION_EQUAL = 'equal';

    public const ALLOCATION_SEASONAL = 'seasonal';

    public const ALLOCATION_MANUAL = 'manual';

    public const ALLOCATION_METHODS = [self::ALLOCATION_EQUAL, self::ALLOCATION_SEASONAL, self::ALLOCATION_MANUAL];

    protected $fillable = [
        'tenant_id',
        'budget_id',
        'line_type',
        'account_id',
        'annual_amount',
        'previous_year_actual',
        'growth_rate',
        'zero_based',
        'justification',
        'allocation_method',
        'seasonal_weights',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'annual_amount' => 'decimal:2',
            'previous_year_actual' => 'decimal:2',
            'growth_rate' => 'decimal:2',
            'zero_based' => 'boolean',
            'seasonal_weights' => 'array',
        ];
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(AccountingBudget::class, 'budget_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(AccountingBudgetAllocation::class, 'budget_item_id')->orderBy('month');
    }
}
