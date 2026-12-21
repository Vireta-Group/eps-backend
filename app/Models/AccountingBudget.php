<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingBudget extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_budgets';

    public const STATUS_PROPOSED = 'proposed';

    public const STATUS_CONSOLIDATED = 'consolidated';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_LOCKED = 'locked';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PROPOSED,
        self::STATUS_CONSOLIDATED,
        self::STATUS_APPROVED,
        self::STATUS_LOCKED,
        self::STATUS_REJECTED,
    ];

    public const METHOD_INCREMENTAL = 'incremental';

    public const METHOD_ZERO_BASED = 'zero_based';

    public const METHODS = [self::METHOD_INCREMENTAL, self::METHOD_ZERO_BASED];

    public const CARRY_FORWARD_RULES = ['none', 'next_month', 'next_year', 'custom'];

    protected $fillable = [
        'tenant_id',
        'fiscal_year',
        'title',
        'department_id',
        'department_name',
        'cost_center',
        'budget_method',
        'status',
        'total_expected_income',
        'total_planned_expense',
        'carry_forward_rule',
        'carry_forward_note',
        'revision_number',
        'proposed_by',
        'proposed_at',
        'consolidated_by',
        'consolidated_at',
        'consolidation_comments',
        'approved_by',
        'approved_at',
        'approval_comments',
        'locked_at',
        'locked_by',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'fiscal_year' => 'integer',
            'total_expected_income' => 'decimal:2',
            'total_planned_expense' => 'decimal:2',
            'revision_number' => 'integer',
            'proposed_at' => 'datetime',
            'consolidated_at' => 'datetime',
            'approved_at' => 'datetime',
            'locked_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountingBudgetItem::class, 'budget_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(AccountingBudgetAllocation::class, 'budget_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(AccountingBudgetRevision::class, 'budget_id')->orderBy('revision_number');
    }

    public function exceptions(): HasMany
    {
        return $this->hasMany(AccountingBudgetException::class, 'budget_id');
    }

    public function isLocked(): bool
    {
        return in_array($this->status, [self::STATUS_APPROVED, self::STATUS_LOCKED], true);
    }
}
