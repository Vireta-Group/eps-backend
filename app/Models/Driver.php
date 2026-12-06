<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Driver extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'drivers';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUS_SUSPENDED = 'suspended';

    public const EMPLOYMENT_TYPES = ['permanent', 'contractual', 'part_time'];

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
        'joining_date',
        'employment_type',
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

    public function licenses(): HasMany
    {
        return $this->hasMany(DriverLicense::class, 'driver_id');
    }

    public function currentLicense(): HasMany
    {
        return $this->hasMany(DriverLicense::class, 'driver_id')
            ->where('is_current', true);
    }

    public function medicalCertificates(): HasMany
    {
        return $this->hasMany(DriverMedicalCertificate::class, 'driver_id');
    }

    public function routeAssignments(): HasMany
    {
        return $this->hasMany(VehicleRouteAssignment::class, 'driver_id');
    }
}
