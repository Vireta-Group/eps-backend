<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenItemVariant extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_item_variants';

    protected $fillable = [
        'tenant_id',
        'item_id',
        'variant_name',
        'price',
        'staff_price',
        'cost_price',
        'sku',
        'barcode',
        'is_available',
        'display_order',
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
            'price' => 'decimal:2',
            'staff_price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'display_order' => 'integer',
            'is_available' => 'boolean',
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
