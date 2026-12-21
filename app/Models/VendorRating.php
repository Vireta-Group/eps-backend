<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorRating extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'vendor_ratings';

    protected $fillable = [
        'tenant_id',
        'vendor_id',
        'purchase_order_id',
        'quality',
        'delivery_time',
        'price',
        'service',
        'overall_rating',
        'comment',
        'rated_by',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'quality' => 'decimal:2',
            'delivery_time' => 'decimal:2',
            'price' => 'decimal:2',
            'service' => 'decimal:2',
            'overall_rating' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }
}
