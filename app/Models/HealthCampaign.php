<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthCampaign extends Model
{
    use HasFactory, HasUuids;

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

    public const ORGANIZER_TYPES = [
        'school' => 'School (Self Conducted)',
        'government_health' => 'Government Health Department',
        'ngo' => 'NGO / Organization',
        'hospital_partner' => 'Hospital Partner',
        'joint' => 'Joint (Multiple)',
    ];

    public const TARGET_GROUPS = [
        'all_students' => 'All Students',
        'class_range' => 'Specific Class Range',
        'gender' => 'Specific Gender',
        'all_staff' => 'All Staff',
        'custom' => 'Custom Group',
    ];

    public const STATUSES = [
        'draft' => 'Draft',
        'pending_approval' => 'Pending Approval',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'ongoing' => 'Ongoing',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];

    public const CHECKLIST_TEMPLATE = [
        'parent_consent_form' => 'Parent Consent Form Send & Collect',
        'venue_setup' => 'Venue Setup',
        'equipment_ready' => 'Equipment Ready',
        'medicine_stock' => 'Medicine/Vaccine Stock Confirm',
        'doctor_worker_confirmed' => 'Doctor/Health Worker Confirmed',
        'student_list_prepared' => 'Student List Prepare',
        'staff_assignment' => 'Staff Assignment',
        'emergency_kit_ready' => 'Emergency Kit Ready',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_code',
        'name',
        'campaign_type',
        'description',
        'organizer_type',
        'organizer_name',
        'campaign_date',
        'start_time',
        'end_time',
        'venue',
        'target_group',
        'target_class_ids',
        'target_gender',
        'target_criteria',
        'expected_participants',
        'doctor_name',
        'doctor_qualification',
        'health_worker_name',
        'service_organization',
        'required_equipment',
        'required_medicines',
        'consent_required',
        'budget_estimate',
        'risks',
        'benefits',
        'consent_description',
        'status',
        'submitted_at',
        'submitted_by',
        'approved_at',
        'approved_by',
        'rejected_at',
        'rejected_by',
        'rejection_reason',
        'announcement_sent_at',
        'announcement_result',
        'reminder_7d_sent_at',
        'reminder_1d_sent_at',
        'reminder_morning_sent_at',
        'reminder_log',
        'completed_at',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'campaign_date' => 'date:Y-m-d',
            'target_class_ids' => 'array',
            'target_criteria' => 'array',
            'expected_participants' => 'integer',
            'required_equipment' => 'array',
            'required_medicines' => 'array',
            'consent_required' => 'boolean',
            'budget_estimate' => 'decimal:2',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'announcement_sent_at' => 'datetime',
            'announcement_result' => 'array',
            'reminder_7d_sent_at' => 'datetime',
            'reminder_1d_sent_at' => 'datetime',
            'reminder_morning_sent_at' => 'datetime',
            'reminder_log' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(HealthCampaignApproval::class, 'campaign_id');
    }

    public function checklistItems(): HasMany
    {
        return $this->hasMany(HealthCampaignChecklistItem::class, 'campaign_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(HealthCampaignParticipant::class, 'campaign_id');
    }

    public function consents(): HasMany
    {
        return $this->hasMany(HealthCampaignConsent::class, 'campaign_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(HealthCampaignResult::class, 'campaign_id');
    }

    public function followups(): HasMany
    {
        return $this->hasMany(HealthCampaignFollowup::class, 'campaign_id');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(HealthCampaignCertificate::class, 'campaign_id');
    }

    public function parentCommunications(): HasMany
    {
        return $this->hasMany(HealthCampaignParentCommunication::class, 'campaign_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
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
