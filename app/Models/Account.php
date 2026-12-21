<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounts';

    public const GROUPS = ['asset', 'liability', 'equity', 'income', 'expense'];

    public const TYPE_DEBIT_NORMAL = 'debit_normal';

    public const TYPE_CREDIT_NORMAL = 'credit_normal';

    public const TYPES = [self::TYPE_DEBIT_NORMAL, self::TYPE_CREDIT_NORMAL];

    public const DEBIT_NORMAL_GROUPS = ['asset', 'expense'];

    public const CREDIT_NORMAL_GROUPS = ['liability', 'equity', 'income'];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_INACTIVE];

    protected $fillable = [
        'tenant_id',
        'parent_id',
        'merged_into_id',
        'code',
        'name_bn',
        'name_en',
        'account_group',
        'account_category',
        'sub_category',
        'level',
        'account_type',
        'description',
        'tags',
        'status',
        'opening_balance',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'opening_balance' => 'decimal:2',
            'tags' => 'array',
            'is_demo' => 'boolean',
        ];
    }

    public static function defaultTypeForGroup(string $group): string
    {
        return in_array($group, self::DEBIT_NORMAL_GROUPS, true)
            ? self::TYPE_DEBIT_NORMAL
            : self::TYPE_CREDIT_NORMAL;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(AccountMapping::class, 'account_id');
    }

    public function voucherEntries(): HasMany
    {
        return $this->hasMany(AccountingVoucherEntry::class, 'account_id');
    }

    public function incomeCategories(): HasMany
    {
        return $this->hasMany(AccountingIncomeCategory::class, 'account_id');
    }

    public function restrictedFunds(): HasMany
    {
        return $this->hasMany(AccountingRestrictedFund::class, 'account_id');
    }

    public function recurringIncomes(): HasMany
    {
        return $this->hasMany(AccountingRecurringIncome::class, 'income_account_id');
    }

    public function incomeEntries(): HasMany
    {
        return $this->hasMany(AccountingIncomeEntry::class, 'income_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
