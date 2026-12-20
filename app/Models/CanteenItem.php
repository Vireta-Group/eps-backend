<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CanteenItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_items';

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_OUT_OF_STOCK = 'out_of_stock';

    public const STATUS_SEASONAL = 'seasonal';

    public const STATUS_DISCONTINUED = 'discontinued';

    public const ITEM_TYPES = ['food', 'beverage', 'packaged', 'stationery'];

    public const FOOD_TYPES = ['vegetarian', 'non_vegetarian', 'vegan', 'halal'];

    public const UNITS = ['piece', 'plate', 'cup', 'glass', 'packet', 'bowl'];

    public const ALLERGENS = [
        'gluten', 'dairy', 'eggs', 'nuts', 'fish_seafood', 'soy', 'sesame', 'custom',
    ];

    protected $fillable = [
        'tenant_id',
        'category_id',
        'name_bn',
        'name_en',
        'sku',
        'photo_path',
        'item_type',
        'food_type',
        'unit',
        'student_price',
        'staff_price',
        'visitor_price',
        'cost_price',
        'tax_rate',
        'barcode',
        'barcode_format',
        'current_stock',
        'min_stock_alert',
        'status',
        'available_days',
        'available_from',
        'available_to',
        'bulk_min_qty',
        'bulk_price',
        'description',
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
            'student_price' => 'decimal:2',
            'staff_price' => 'decimal:2',
            'visitor_price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'current_stock' => 'decimal:2',
            'min_stock_alert' => 'decimal:2',
            'bulk_min_qty' => 'decimal:2',
            'bulk_price' => 'decimal:2',
            'available_days' => 'array',
            'available_from' => 'datetime:H:i',
            'available_to' => 'datetime:H:i',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CanteenCategory::class, 'category_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(CanteenItemVariant::class, 'item_id');
    }

    public function nutrition(): HasOne
    {
        return $this->hasOne(CanteenItemNutrition::class, 'item_id');
    }

    public function allergens(): HasMany
    {
        return $this->hasMany(CanteenItemAllergen::class, 'item_id');
    }

    public function priceChanges(): HasMany
    {
        return $this->hasMany(CanteenPriceChange::class, 'item_id');
    }

    public function specialPrices(): HasMany
    {
        return $this->hasMany(CanteenSpecialPrice::class, 'item_id');
    }
}
