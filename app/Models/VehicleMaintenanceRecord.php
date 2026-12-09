<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehicleMaintenanceRecord extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'vehicle_maintenance_records';

    public const TYPES = ['oil_change', 'tyre_change', 'brake_service', 'engine_service', 'battery_check', 'ac_service', 'full_service', 'custom'];

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'tenant_id',
        'vehicle_id',
        'maintenance_type',
        'custom_type',
        'maintenance_date',
        'odometer_reading',
        'description',
        'parts',
        'parts_cost',
        'labor_cost',
        'total_cost',
        'service_center',
        'invoice_path',
        'work_order_number',
        'next_due_odometer',
        'next_due_date',
        'status',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'maintenance_date' => 'date:Y-m-d',
            'parts' => 'array',
            'parts_cost' => 'decimal:2',
            'labor_cost' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'next_due_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }
}
