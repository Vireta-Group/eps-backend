<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenProductionEntry extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_production_entries';

    protected $fillable = [
        'tenant_id',
        'recipe_id',
        'quantity_produced',
        'total_material_cost',
        'note',
        'produced_by',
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
            'quantity_produced' => 'integer',
            'total_material_cost' => 'decimal:2',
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
}
