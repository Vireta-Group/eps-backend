<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthStockMovement extends Model
{
    use HasFactory, HasUuids;

    public const MOVEMENT_TYPES = [
        'opening' => 'Opening Stock',
        'purchase' => 'Purchase / Stock Entry',
        'dispensing' => 'Dispensing',
        'disposal' => 'Disposal',
        'return_to_supplier' => 'Return to Supplier',
        'write_off' => 'Write-off',
        'adjustment' => 'Adjustment',
    ];

    protected $fillable = [
        'tenant_id',
        'medicine_id',
        'batch_id',
        'movement_type',
        'quantity_in',
        'quantity_out',
        'balance_after',
        'unit_cost',
        'total_cost',
        'reference_type',
        'reference_id',
        'reference_code',
        'movement_date',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity_in' => 'decimal:2',
            'quantity_out' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'unit_cost' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'movement_date' => 'date:Y-m-d',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function medicine(): BelongsTo
    {
        return $this->belongsTo(HealthMedicine::class, 'medicine_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(HealthMedicineBatch::class, 'batch_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
