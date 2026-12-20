<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenPosSaleItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_pos_sale_items';

    protected $fillable = [
        'tenant_id',
        'pos_sale_id',
        'item_id',
        'variant_id',
        'combo_id',
        'quantity',
        'unit_price',
        'line_discount',
        'line_total',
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
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'line_discount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function posSale(): BelongsTo
    {
        return $this->belongsTo(CanteenPosSale::class, 'pos_sale_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CanteenItem::class, 'item_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CanteenItemVariant::class, 'variant_id');
    }

    public function combo(): BelongsTo
    {
        return $this->belongsTo(CanteenCombo::class, 'combo_id');
    }
}
