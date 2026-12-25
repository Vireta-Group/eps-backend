<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthDoctor extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'active' => 'Active',
        'inactive' => 'Inactive',
    ];

    protected $fillable = [
        'tenant_id',
        'doctor_code',
        'name',
        'photo_url',
        'qualification',
        'specialty',
        'registration_number',
        'mobile',
        'email',
        'address',
        'chamber_info',
        'status',
        'notes',
        'created_by',
        'updated_by',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(HealthDoctorSchedule::class, 'doctor_id');
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(HealthAppointment::class, 'doctor_id');
    }
}
