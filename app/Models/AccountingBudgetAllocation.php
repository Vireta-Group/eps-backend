<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingBudgetAllocation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_budget_allocations';

    protected $fillable = [
        'tenant_id',
        'budget_id',
        'budget_item_id',
        'month',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'month' => 'integer',
            'amount' => 'decimal:2',
        ];
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(AccountingBudget::class, 'budget_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AccountingBudgetItem::class, 'budget_item_id');
    }
}
