<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenItemNutrition extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_item_nutritions';

    protected $fillable = [
        'tenant_id',
        'item_id',
        'serving_size',
        'calories_kcal',
        'protein_g',
        'carbohydrates_g',
        'fat_g',
        'fiber_g',
        'sugar_g',
        'sodium_mg',
        'vitamins',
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
            'calories_kcal' => 'decimal:2',
            'protein_g' => 'decimal:2',
            'carbohydrates_g' => 'decimal:2',
            'fat_g' => 'decimal:2',
            'fiber_g' => 'decimal:2',
            'sugar_g' => 'decimal:2',
            'sodium_mg' => 'decimal:2',
            'vitamins' => 'array',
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
}
