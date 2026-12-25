<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HealthVisit extends Model
{
    use HasFactory, HasUuids;

    public const PATIENT_TYPES = [
        'student' => 'Student',
        'teacher' => 'Teacher',
        'staff' => 'Staff',
        'visitor' => 'Visitor',
    ];

    public const VISIT_TYPES = [
        'walk_in' => 'Walk-in',
        'referred' => 'Referred',
        'emergency' => 'Emergency',
        'routine_checkup' => 'Routine Checkup',
        'follow_up' => 'Follow-up Visit',
    ];

    public const STATUSES = [
        'active' => 'Active',
        'completed' => 'Completed',
        'referred_out' => 'Referred Out',
        'emergency_transport' => 'Emergency Transport',
    ];

    public const TEMPERATURE_UNITS = [
        'C' => 'Celsius',
        'F' => 'Fahrenheit',
    ];

    protected $fillable = [
        'tenant_id',
        'visit_code',
        'visit_date',
        'visit_time',
        'patient_type',
        'patient_id',
        'patient_code',
        'patient_name',
        'patient_photo_url',
        'patient_gender',
        'patient_dob',
        'blood_group',
        'known_allergies',
        'chronic_conditions',
        'school_class_id',
        'class_name',
        'school_section_id',
        'section_name',
        'department',
        'designation',
        'visit_type',
        'referred_by',
        'referred_by_name',
        'chief_complaint',
        'symptom_duration',
        'temperature',
        'temperature_unit',
        'bp_systolic',
        'bp_diastolic',
        'pulse_rate',
        'respiratory_rate',
        'oxygen_saturation',
        'blood_glucose',
        'weight_kg',
        'height_cm',
        'bmi',
        'status',
        'attended_by',
        'notes',
        'completed_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'visit_date' => 'date:Y-m-d',
            'patient_dob' => 'date:Y-m-d',
            'known_allergies' => 'array',
            'chronic_conditions' => 'array',
            'temperature' => 'decimal:1',
            'bp_systolic' => 'integer',
            'bp_diastolic' => 'integer',
            'pulse_rate' => 'integer',
            'respiratory_rate' => 'integer',
            'oxygen_saturation' => 'decimal:2',
            'blood_glucose' => 'decimal:2',
            'weight_kg' => 'decimal:1',
            'height_cm' => 'decimal:1',
            'bmi' => 'decimal:1',
            'completed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function queueEntry(): HasOne
    {
        return $this->hasOne(HealthVisitQueue::class, 'visit_id');
    }

    public function diagnosis(): HasOne
    {
        return $this->hasOne(HealthDiagnosis::class, 'visit_id');
    }

    public function treatment(): HasOne
    {
        return $this->hasOne(HealthTreatment::class, 'visit_id');
    }

    public function prescriptions(): HasMany
    {
        return $this->hasMany(HealthPrescription::class, 'visit_id');
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(HealthReferral::class, 'visit_id');
    }

    public function restRecords(): HasMany
    {
        return $this->hasMany(HealthRestRecord::class, 'visit_id');
    }

    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    public function attendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attended_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
