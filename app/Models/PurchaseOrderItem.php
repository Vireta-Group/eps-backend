<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'purchase_order_items';

    protected $fillable = [
        'tenant_id',
        'purchase_order_id',
        'item_description',
        'unit',
        'quantity',
        'received_quantity',
        'unit_price',
        'total_amount',
        'account_id',
        'canteen_item_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'received_quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'total_amount' => 'decimal:2',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function canteenItem(): BelongsTo
    {
        return $this->belongsTo(CanteenItem::class, 'canteen_item_id');
    }
}
