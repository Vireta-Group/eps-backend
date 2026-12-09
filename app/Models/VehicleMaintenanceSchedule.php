<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehicleMaintenanceSchedule extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'vehicle_maintenance_schedules';

    public const TYPES = ['oil_change', 'tyre_change', 'brake_service', 'engine_service', 'battery_check', 'ac_service', 'full_service', 'custom'];

    public const BASIS_KM = 'km';

    public const BASIS_TIME = 'time';

    public const BASIS_BOTH = 'both';

    protected $fillable = [
        'tenant_id',
        'vehicle_id',
        'maintenance_type',
        'custom_type',
        'basis_type',
        'interval_km',
        'interval_months',
        'next_due_odometer',
        'next_due_date',
        'is_active',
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
            'next_due_date' => 'date:Y-m-d',
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }
}
