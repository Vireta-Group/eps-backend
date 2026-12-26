<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthCampaignResult extends Model
{
    use HasFactory, HasUuids;

    public const SERVICE_TYPES = [
        'vaccination' => 'Vaccination',
        'eye_test' => 'Eye Test',
        'dental_checkup' => 'Dental Checkup',
        'blood_test' => 'Blood Test',
        'growth_bmi' => 'Growth / BMI Measurement',
        'general_checkup' => 'General Checkup',
        'custom' => 'Custom Service',
    ];

    public const FINDINGS_STATUSES = [
        'normal' => 'Normal',
        'abnormal' => 'Abnormal',
        'requires_followup' => 'Requires Follow-up',
    ];

    public const ACTION_REQUIRED = [
        'none' => 'None',
        'parent_notification' => 'Parent Notification',
        'referral' => 'Referral',
        'followup_checkup' => 'Follow-up Checkup',
    ];

    public const CAMPAIGN_SERVICE_MAP = [
        'mass_vaccination' => 'vaccination',
        'deworming' => 'vaccination',
        'covid_flu_vaccination' => 'vaccination',
        'eye_checkup' => 'eye_test',
        'dental_checkup' => 'dental_checkup',
        'blood_group_test' => 'blood_test',
        'blood_donation' => 'blood_test',
        'nutrition_survey' => 'growth_bmi',
        'health_screening' => 'general_checkup',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'participant_id',
        'student_id',
        'service_type',
        'service_received',
        'vaccine_name',
        'dose_number',
        'batch_number',
        'vaccine_expiry_date',
        'checkup_type',
        'test_performed',
        'visual_acuity_right',
        'visual_acuity_left',
        'color_vision',
        'dental_cavity',
        'dental_alignment',
        'gum_health',
        'blood_group',
        'hemoglobin',
        'blood_sugar',
        'height_cm',
        'weight_kg',
        'bmi',
        'bmi_status',
        'measurements',
        'findings_status',
        'findings_details',
        'notes',
        'action_required',
        'recorded_by',
        'recorded_by_name',
        'recorded_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'vaccine_expiry_date' => 'date:Y-m-d',
            'hemoglobin' => 'decimal:1',
            'blood_sugar' => 'decimal:1',
            'height_cm' => 'decimal:1',
            'weight_kg' => 'decimal:1',
            'bmi' => 'decimal:1',
            'measurements' => 'array',
            'recorded_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(HealthCampaign::class, 'campaign_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(HealthCampaignParticipant::class, 'participant_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
