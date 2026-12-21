<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingRestrictedFund extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_restricted_funds';

    public const TYPE_SCHOLARSHIP = 'scholarship';

    public const TYPE_INFRASTRUCTURE = 'infrastructure';

    public const TYPE_CUSTOM = 'custom';

    public const TYPES = [self::TYPE_SCHOLARSHIP, self::TYPE_INFRASTRUCTURE, self::TYPE_CUSTOM];

    protected $fillable = [
        'tenant_id',
        'name',
        'fund_type',
        'account_id',
        'purpose',
        'total_received',
        'total_used',
        'balance',
        'is_active',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'total_received' => 'decimal:2',
            'total_used' => 'decimal:2',
            'balance' => 'decimal:2',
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

    public function usages(): HasMany
    {
        return $this->hasMany(AccountingRestrictedFundUsage::class, 'fund_id');
    }

    public function incomeEntries(): HasMany
    {
        return $this->hasMany(AccountingIncomeEntry::class, 'fund_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
