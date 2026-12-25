<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthPurchaseRequestItem extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'purchase_request_id',
        'medicine_id',
        'medicine_name',
        'current_stock',
        'min_stock_level',
        'reorder_quantity',
        'preferred_supplier_id',
        'preferred_supplier_name',
        'estimated_unit_cost',
        'estimated_cost',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'current_stock' => 'decimal:2',
            'min_stock_level' => 'decimal:2',
            'reorder_quantity' => 'decimal:2',
            'estimated_unit_cost' => 'decimal:2',
            'estimated_cost' => 'decimal:2',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(HealthPurchaseRequest::class, 'purchase_request_id');
    }

    public function medicine(): BelongsTo
    {
        return $this->belongsTo(HealthMedicine::class, 'medicine_id');
    }

    public function preferredSupplier(): BelongsTo
    {
        return $this->belongsTo(HealthMedicineSupplier::class, 'preferred_supplier_id');
    }
}
