<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenStockUsage extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_stock_usages';

    protected $fillable = [
        'tenant_id',
        'raw_material_id',
        'stock_entry_id',
        'production_entry_id',
        'pos_sale_item_id',
        'usage_type',
        'quantity',
        'cost_at_usage',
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
            'quantity' => 'decimal:3',
            'cost_at_usage' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(CanteenRawMaterial::class, 'raw_material_id');
    }

    public function stockEntry(): BelongsTo
    {
        return $this->belongsTo(CanteenStockEntry::class, 'stock_entry_id');
    }

    public function productionEntry(): BelongsTo
    {
        return $this->belongsTo(CanteenProductionEntry::class, 'production_entry_id');
    }
}
