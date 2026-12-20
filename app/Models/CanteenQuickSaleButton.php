<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenQuickSaleButton extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_quick_sale_buttons';

    protected $fillable = [
        'tenant_id',
        'item_id',
        'variant_id',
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
            'display_order' => 'integer',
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

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CanteenItemVariant::class, 'variant_id');
    }
}
