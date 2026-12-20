<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenStockEntry extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_stock_entries';

    public const QC_PASS = 'pass';

    public const QC_FAIL = 'fail';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id',
        'raw_material_id',
        'quantity',
        'unit_price',
        'total_cost',
        'batch_number',
        'manufacturing_date',
        'expiry_date',
        'supplier_name',
        'invoice_number',
        'invoice_path',
        'quality_check',
        'quality_notes',
        'storage_location',
        'status',
        'approved_by',
        'approved_at',
        'remaining_quantity',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
        'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'remaining_quantity' => 'decimal:3',
            'manufacturing_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
            'approved_at' => 'datetime',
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
}
