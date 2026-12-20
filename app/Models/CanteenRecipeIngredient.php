<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenRecipeIngredient extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_recipe_ingredients';

    protected $fillable = [
        'tenant_id',
        'recipe_id',
        'raw_material_id',
        'quantity_per_serving',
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
            'quantity_per_serving' => 'decimal:3',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(CanteenRecipe::class, 'recipe_id');
    }

    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(CanteenRawMaterial::class, 'raw_material_id');
    }
}
