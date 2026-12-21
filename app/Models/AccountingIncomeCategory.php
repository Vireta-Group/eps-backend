<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingIncomeCategory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_income_categories';

    protected $fillable = [
        'tenant_id',
        'name',
        'description',
        'account_id',
        'is_active',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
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

    public function incomeEntries(): HasMany
    {
        return $this->hasMany(AccountingIncomeEntry::class, 'income_category_id');
    }

    public function recurringIncomes(): HasMany
    {
        return $this->hasMany(AccountingRecurringIncome::class, 'income_category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
