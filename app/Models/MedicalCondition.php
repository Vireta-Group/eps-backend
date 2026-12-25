<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MedicalCondition extends Model
{
    use HasFactory, HasUuids;

    public const CONDITION_KEYS = [
        'asthma' => 'Asthma',
        'diabetes' => 'Diabetes (Type 1 / 2)',
        'epilepsy' => 'Epilepsy / Seizure',
        'heart_condition' => 'Heart Condition',
        'sickle_cell' => 'Sickle Cell Disease',
        'adhd_autism' => 'ADHD / Autism',
        'mental_health' => 'Mental Health Condition',
        'custom' => 'Custom Condition',
    ];

    public const SEVERITIES = [
        'mild' => 'Mild',
        'moderate' => 'Moderate',
        'severe' => 'Severe',
    ];

    public const CONDITION_TYPES = [
        'chronic' => 'Chronic',
        'acute' => 'Acute',
        'physical' => 'Physical',
        'mental' => 'Mental',
        'developmental' => 'Developmental',
        'other' => 'Other',
    ];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'condition_name',
        'condition_type',
        'description',
        'management_plan',
        'doctor_name',
        'doctor_contact',
        'medication',
        'is_active',
        'condition_key',
        'severity',
        'triggers',
        'action_plan',
        'action_plan_document_url',
        'details',
        'share_with_teacher',
        'share_with_canteen',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
            'details' => 'array',
            'share_with_teacher' => 'boolean',
            'share_with_canteen' => 'boolean',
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

    public function conditionShares(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(HealthConditionShare::class, 'medical_condition_id');
    }
}
