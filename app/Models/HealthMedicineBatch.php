<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthMedicineBatch extends Model
{
    use HasFactory, HasUuids;

    public const QUALITY_CHECKS = [
        'ok' => 'OK',
        'issue' => 'Issue',
    ];

    protected $fillable = [
        'tenant_id',
        'medicine_id',
        'batch_number',
        'supplier_name',
        'purchase_date',
        'manufacturing_date',
        'expiry_date',
        'received_quantity',
        'current_quantity',
        'unit_price',
        'total_cost',
        'invoice_number',
        'invoice_url',
        'received_by',
        'quality_check',
        'notes',
        'created_by',
        'supplier_id',
        'stock_entry_id',
        'is_expired',
        'flagged_expired_at',
        'disposed_quantity',
        'returned_quantity',
        'priority_dispense',
        'near_expiry_action',
        'near_expiry_action_at',
        'near_expiry_action_by',
    ];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date:Y-m-d',
            'manufacturing_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
            'received_quantity' => 'decimal:2',
            'current_quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'is_expired' => 'boolean',
            'flagged_expired_at' => 'datetime',
            'disposed_quantity' => 'decimal:2',
            'returned_quantity' => 'decimal:2',
            'priority_dispense' => 'boolean',
            'near_expiry_action_at' => 'datetime',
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

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(HealthMedicineSupplier::class, 'supplier_id');
    }

    public function stockEntry(): BelongsTo
    {
        return $this->belongsTo(HealthStockEntry::class, 'stock_entry_id');
    }

    public function expiryAlerts(): HasMany
    {
        return $this->hasMany(HealthExpiryAlert::class, 'batch_id');
    }

    public function disposals(): HasMany
    {
        return $this->hasMany(HealthDisposal::class, 'batch_id');
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(HealthStockMovement::class, 'batch_id');
    }
}
