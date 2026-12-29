<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetCategory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_categories';

    public const METHOD_SLM = 'SLM';

    public const METHOD_WDV = 'WDV';

    public const METHODS = [
        self::METHOD_SLM => 'Straight Line Method (SLM)',
        self::METHOD_WDV => 'Written Down Value (WDV)',
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUSES = [
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_INACTIVE => 'Inactive',
    ];

    protected $fillable = [
        'tenant_id',
        'parent_id',
        'name_en',
        'name_bn',
        'code',
        'depreciation_rate',
        'depreciation_method',
        'useful_life_years',
        'min_asset_value',
        'icon',
        'color',
        'status',
        'is_default',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'depreciation_rate' => 'decimal:2',
            'useful_life_years' => 'decimal:2',
            'min_asset_value' => 'decimal:2',
            'is_default' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(AssetCategory::class, 'parent_id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class, 'category_id');
    }
}
