<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthVaccinationCampaign extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'health_vaccination_campaigns';

    public const CAMPAIGN_TYPES = [
        'mass_vaccination' => 'Mass Vaccination',
        'deworming' => 'Deworming Program',
        'eye_checkup' => 'Eye Checkup Camp',
        'dental_checkup' => 'Dental Checkup Camp',
        'blood_group_test' => 'Blood Group Test',
        'blood_donation' => 'Blood Donation',
        'nutrition_survey' => 'Nutrition Survey',
        'mental_health_awareness' => 'Mental Health Awareness',
        'hygiene_education' => 'Hygiene Education',
        'health_screening' => 'Health Screening',
        'covid_flu_vaccination' => 'COVID / Flu Vaccination',
        'custom' => 'Custom Campaign',
    ];

    public const TARGET_GROUPS = [
        'all_students' => 'All Students',
        'class_range' => 'Specific Class / Class Range',
        'gender' => 'Specific Gender',
        'all_staff' => 'All Staff',
        'custom' => 'Custom Group',
    ];

    public const ORGANIZER_TYPES = [
        'school' => 'School',
        'government_health' => 'Government Health Department',
        'ngo' => 'NGO / Organization',
        'hospital_partner' => 'Hospital Partner',
        'joint' => 'Joint (Multiple)',
    ];

    public const STATUSES = [
        'planned' => 'Planned',
        'ongoing' => 'Ongoing',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];

    public const VERIFICATION_STATUSES = [
        'pending' => 'Pending',
        'verified' => 'Verified',
        'rejected' => 'Rejected',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_code',
        'name',
        'campaign_type',
        'description',
        'vaccine_names',
        'target_group',
        'target_class_ids',
        'target_gender',
        'target_criteria',
        'start_date',
        'end_date',
        'venue',
        'organizer_type',
        'organizer_name',
        'service_provider_name',
        'provider_doctor_name',
        'provider_doctor_qualification',
        'required_equipment',
        'required_medicines',
        'consent_required',
        'budget_estimate',
        'campaign_status',
        'verification_status',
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
            'vaccine_names' => 'array',
            'target_class_ids' => 'array',
            'target_criteria' => 'array',
            'required_equipment' => 'array',
            'required_medicines' => 'array',
            'consent_required' => 'boolean',
            'budget_estimate' => 'decimal:2',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function vaccinations(): HasMany
    {
        return $this->hasMany(VaccinationRecord::class, 'campaign_id');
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
