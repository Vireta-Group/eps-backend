<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingAssetCategory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_asset_categories';

    public const METHOD_SLM = 'SLM';

    public const METHOD_WDV = 'WDV';

    public const METHODS = [self::METHOD_SLM, self::METHOD_WDV];

    protected $fillable = [
        'tenant_id',
        'slug',
        'name',
        'asset_account_id',
        'accumulated_depreciation_account_id',
        'depreciation_method',
        'rate_percent',
        'useful_life_years',
        'is_system',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'rate_percent' => 'decimal:2',
            'useful_life_years' => 'decimal:2',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function assetAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'asset_account_id');
    }

    public function accumulatedDepreciationAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'accumulated_depreciation_account_id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(AccountingFixedAsset::class, 'asset_category_id');
    }
}
