<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvMaintenanceRecord extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_maintenance_records';

    public const MAINTENANCE_TYPES = [
        'inspection' => 'Inspection',
        'cleaning' => 'Cleaning',
        'repair' => 'Repair',
        'replacement' => 'Replacement',
        'firmware_update' => 'Firmware Update',
        'other' => 'Other',
    ];

    protected $fillable = [
        'tenant_id',
        'camera_id',
        'maintenance_type',
        'description',
        'performed_at',
        'performed_by',
        'cost',
        'next_maintenance_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'performed_at' => 'date',
            'next_maintenance_at' => 'date',
            'cost' => 'decimal:2',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function camera(): BelongsTo
    {
        return $this->belongsTo(CctvCamera::class, 'camera_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
