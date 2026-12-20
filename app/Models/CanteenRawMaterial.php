<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CanteenRawMaterial extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_raw_materials';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const CATEGORIES = ['vegetables', 'meat_fish', 'dry_goods', 'dairy', 'spices', 'beverages', 'packaging', 'custom'];

    public const UNITS = ['kg', 'gram', 'liter', 'ml', 'piece', 'dozen', 'packet', 'box'];

    protected $fillable = [
        'tenant_id',
        'name_bn',
        'name_en',
        'category',
        'custom_category',
        'unit',
        'current_stock',
        'min_stock_level',
        'max_stock_level',
        'avg_cost_per_unit',
        'storage_location',
        'is_perishable',
        'shelf_life_days',
        'supplier_name',
        'supplier_phone',
        'status',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'current_stock' => 'decimal:3',
            'min_stock_level' => 'decimal:3',
            'max_stock_level' => 'decimal:3',
            'avg_cost_per_unit' => 'decimal:2',
            'is_perishable' => 'boolean',
            'shelf_life_days' => 'integer',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function stockEntries(): HasMany
    {
        return $this->hasMany(CanteenStockEntry::class, 'raw_material_id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(CanteenStockAdjustment::class, 'raw_material_id');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(CanteenStockUsage::class, 'raw_material_id');
    }

    public function variances(): HasMany
    {
        return $this->hasMany(CanteenStockVariance::class, 'raw_material_id');
    }
}
