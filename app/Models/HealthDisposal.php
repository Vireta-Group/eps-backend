<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthDisposal extends Model
{
    use HasFactory, HasUuids;

    public const METHODS = [
        'throw' => 'Throw',
        'return' => 'Return to Supplier',
        'destroy' => 'Destroy',
    ];

    public const ACCOUNTS_STATUSES = [
        'pending' => 'Pending',
        'posted' => 'Posted',
        'not_required' => 'Not Required',
    ];

    protected $fillable = [
        'tenant_id',
        'disposal_code',
        'medicine_id',
        'batch_id',
        'batch_number',
        'expiry_date',
        'disposal_date',
        'disposal_method',
        'quantity_disposed',
        'unit_cost',
        'total_value',
        'reason',
        'disposed_by',
        'witness_name',
        'authorization_by',
        'authorization_note',
        'accounts_write_off_status',
        'accounts_write_off_reference',
        'accounts_recorded_at',
        'accounts_recorded_by',
        'is_near_expiry_action',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date:Y-m-d',
            'disposal_date' => 'date:Y-m-d',
            'quantity_disposed' => 'decimal:2',
            'unit_cost' => 'decimal:2',
            'total_value' => 'decimal:2',
            'accounts_recorded_at' => 'datetime',
            'is_near_expiry_action' => 'boolean',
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

    public function disposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disposed_by');
    }

    public function accountsRecorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accounts_recorded_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
