<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthStockEntry extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'pending_approval' => 'Pending Approval',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];

    protected $fillable = [
        'tenant_id',
        'entry_code',
        'medicine_id',
        'supplier_id',
        'supplier_name',
        'purchase_date',
        'received_quantity',
        'unit_price',
        'total_cost',
        'batch_number',
        'manufacturing_date',
        'expiry_date',
        'invoice_number',
        'invoice_url',
        'received_by',
        'quality_check',
        'notes',
        'status',
        'submitted_by',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'batch_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date:Y-m-d',
            'manufacturing_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
            'received_quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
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

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(HealthMedicineSupplier::class, 'supplier_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(HealthMedicineBatch::class, 'batch_id');
    }
}
