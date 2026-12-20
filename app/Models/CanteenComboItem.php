<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenComboItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_combo_items';

    protected $fillable = [
        'tenant_id',
        'combo_id',
        'item_id',
        'variant_id',
        'quantity',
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
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function combo(): BelongsTo
    {
        return $this->belongsTo(CanteenCombo::class, 'combo_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CanteenItem::class, 'item_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CanteenItemVariant::class, 'variant_id');
    }
}
