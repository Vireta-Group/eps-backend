<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CanteenRecipe extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_recipes';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'tenant_id',
        'item_id',
        'serving_size',
        'yield_quantity',
        'computed_cost',
        'notes',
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
            'yield_quantity' => 'integer',
            'computed_cost' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CanteenItem::class, 'item_id');
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(CanteenRecipeIngredient::class, 'recipe_id');
    }

    public function productionEntries(): HasMany
    {
        return $this->hasMany(CanteenProductionEntry::class, 'recipe_id');
    }
}
