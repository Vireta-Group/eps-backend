<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CanteenCategory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_categories';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive'; // inactive হলে সব Item hide

    public const DEFAULT_CATEGORIES = [
        'breakfast', 'lunch', 'snacks', 'dinner', 'beverages',
        'fast_food', 'sweets_dessert', 'fruits_salad', 'stationery',
    ];

    protected $fillable = [
        'tenant_id',
        'name_bn',
        'name_en',
        'icon',
        'color',
        'display_order',
        'available_from',
        'available_to',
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
            'available_from' => 'datetime:H:i',
            'available_to' => 'datetime:H:i',
            'display_order' => 'integer',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CanteenItem::class, 'category_id');
    }
}
