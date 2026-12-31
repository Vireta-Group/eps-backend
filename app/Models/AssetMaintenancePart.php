<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetMaintenancePart extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_maintenance_parts';

    protected $fillable = [
        'tenant_id',
        'cost_record_id',
        'request_id',
        'part_name',
        'description',
        'part_number',
        'quantity',
        'unit_price',
        'total_price',
        'supplier_name',
        'supplier_vendor_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'total_price' => 'decimal:2',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function costRecord(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceCostRecord::class, 'cost_record_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceRequest::class, 'request_id');
    }

    public function supplierVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'supplier_vendor_id');
    }
}
