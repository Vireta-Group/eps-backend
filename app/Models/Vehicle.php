<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Vehicle extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'vehicles';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ON_TRIP = 'on_trip';

    public const STATUS_ON_MAINTENANCE = 'on_maintenance';

    public const STATUS_PARKED = 'parked';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUS_DISPOSED = 'disposed';

    public const VEHICLE_TYPES = ['bus_large', 'mini_bus', 'microbus', 'van', 'cng_auto', 'custom'];

    public const FUEL_TYPES = ['diesel', 'petrol', 'cng', 'electric', 'hybrid'];

    public const OWNERSHIP_TYPES = ['owned', 'rented', 'leased'];

    protected $fillable = [
        'tenant_id',
        'vehicle_name',
        'vehicle_type',
        'registration_number',
        'chassis_number',
        'engine_number',
        'manufacturer',
        'model',
        'manufacturing_year',
        'color',
        'fuel_type',
        'engine_capacity_cc',
        'seating_capacity',
        'student_capacity',
        'ownership_type',
        'purchase_date',
        'purchase_price',
        'current_market_value',
        'insurance_company',
        'insurance_policy_number',
        'gps_device_id',
        'expected_mileage_kmpl',
        'status',
        'has_expired_documents',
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
            'purchase_date' => 'date:Y-m-d',
            'purchase_price' => 'decimal:2',
            'current_market_value' => 'decimal:2',
            'expected_mileage_kmpl' => 'decimal:2',
            'has_expired_documents' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(VehicleDocument::class, 'vehicle_id');
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(VehicleStatusLog::class, 'vehicle_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(VehiclePhoto::class, 'vehicle_id');
    }

    public function routeAssignments(): HasMany
    {
        return $this->hasMany(VehicleRouteAssignment::class, 'vehicle_id');
    }

    public function maintenanceSchedules(): HasMany
    {
        return $this->hasMany(VehicleMaintenanceSchedule::class, 'vehicle_id');
    }

    public function maintenanceRecords(): HasMany
    {
        return $this->hasMany(VehicleMaintenanceRecord::class, 'vehicle_id');
    }

    public function fuelEntries(): HasMany
    {
        return $this->hasMany(FuelEntry::class, 'vehicle_id');
    }

    public function fuelBudgets(): HasMany
    {
        return $this->hasMany(FuelBudget::class, 'vehicle_id');
    }

    public function trips(): HasMany
    {
        return $this->hasMany(TransportTrip::class, 'vehicle_id');
    }

    public function charterTrips(): HasMany
    {
        return $this->hasMany(TransportCharterTrip::class, 'vehicle_id');
    }

    public function rentContracts(): HasMany
    {
        return $this->hasMany(VehicleRentContract::class, 'vehicle_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(TransportExpense::class, 'vehicle_id');
    }

    public function depreciationSetting(): HasOne
    {
        return $this->hasOne(VehicleDepreciationSetting::class, 'vehicle_id');
    }
}
