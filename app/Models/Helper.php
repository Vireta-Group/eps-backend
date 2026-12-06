<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Helper extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'helpers';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'tenant_id',
        'name_en',
        'name_bn',
        'photo_path',
        'date_of_birth',
        'nid_number',
        'phone_primary',
        'phone_alternative',
        'present_address',
        'permanent_address',
        'emergency_contact_name',
        'emergency_contact_phone',
        'blood_group',
        'employee_id',
        'assigned_vehicle_id',
        'assigned_route_id',
        'training_certificate_path',
        'joining_date',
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
            'date_of_birth' => 'date:Y-m-d',
            'joining_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function assignedVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'assigned_vehicle_id');
    }

    public function assignedRoute(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'assigned_route_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(HelperAssignment::class, 'helper_id');
    }

    public function routeAssignments(): HasMany
    {
        return $this->hasMany(VehicleRouteAssignment::class, 'helper_id');
    }
}
