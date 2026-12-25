<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudentHealthProfile extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'student_health_profiles';

    public const GENERAL_HEALTH_STATUSES = [
        'healthy' => 'Healthy',
        'under_observation' => 'Under Observation',
        'chronic_condition' => 'Chronic Condition',
        'special_need' => 'Special Need',
    ];

    public const HEALTH_CATEGORIES = [
        'normal' => 'Normal',
        'under_monitoring' => 'Under Monitoring',
        'chronic_condition' => 'Chronic Condition',
        'physical_disability' => 'Physical Disability',
        'learning_disability' => 'Learning Disability',
        'mental_health_concern' => 'Mental Health Concern',
        'multiple_conditions' => 'Multiple Conditions',
    ];

    public const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    public const BMI_CATEGORIES = [
        'underweight' => 'Underweight',
        'normal' => 'Normal',
        'overweight' => 'Overweight',
        'obese' => 'Obese',
    ];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'blood_group',
        'height_cm',
        'weight_kg',
        'bmi',
        'bmi_status',
        'general_health_status',
        'health_category',
        'primary_physician_name',
        'primary_physician_phone',
        'primary_physician_specialty',
        'primary_physician_hospital',
        'health_insurance_provider',
        'health_insurance_policy_number',
        'health_insurance_expiry_date',
        'health_insurance_coverage',
        'organ_donor',
        'organ_donor_consent_by',
        'organ_donor_consent_at',
        'emergency_medical_info',
        'preferred_hospital',
        'special_instructions',
        'current_medications',
        'chronic_conditions_summary',
        'qr_token',
        'qr_generated_at',
        'qr_scanned_count',
        'last_qr_scanned_at',
        'last_measurement_date',
        'notes',
        'is_demo',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'is_demo',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'height_cm' => 'decimal:1',
            'weight_kg' => 'decimal:1',
            'bmi' => 'decimal:1',
            'organ_donor' => 'boolean',
            'health_insurance_expiry_date' => 'date:Y-m-d',
            'organ_donor_consent_at' => 'datetime',
            'qr_generated_at' => 'datetime',
            'last_qr_scanned_at' => 'datetime',
            'last_measurement_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
            'qr_scanned_count' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function conditionShares(): HasMany
    {
        return $this->hasMany(HealthConditionShare::class, 'student_id', 'student_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
