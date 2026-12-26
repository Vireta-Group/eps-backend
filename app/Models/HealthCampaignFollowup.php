<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthCampaignFollowup extends Model
{
    use HasFactory, HasUuids;

    public const FOLLOWUP_TYPES = [
        'referral_external_doctor' => 'Referral to External Doctor',
        'repeat_checkup' => 'Repeat Checkup',
        'vaccination_catchup' => 'Vaccination Catch-up',
        'parent_counseling' => 'Parent Counseling',
        'medical_room_visit' => 'Medical Room Visit',
    ];

    public const PRIORITIES = [
        'urgent' => 'Urgent (Immediate Medical Attention)',
        'soon' => 'Soon (Within 1-2 Weeks)',
        'routine' => 'Routine (Within 1 Month)',
        'low' => 'Low (Monitoring Only)',
    ];

    public const PRIORITY_DUE_DAYS = [
        'urgent' => 1,
        'soon' => 7,
        'routine' => 30,
        'low' => 60,
    ];

    public const TRIGGER_REASONS = [
        'abnormal_result' => 'Abnormal Result',
        'incomplete_treatment' => 'Incomplete Treatment',
        'deferred_participant' => 'Deferred Participant',
        'absent_participant' => 'Absent Participant',
        'manual' => 'Manual',
    ];

    public const STATUSES = [
        'pending' => 'Pending',
        'in_progress' => 'In Progress',
        'completed' => 'Completed',
        'not_possible' => 'Not Possible',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'participant_id',
        'result_id',
        'student_id',
        'student_name',
        'class_name',
        'section_name',
        'roll_number',
        'guardian_name',
        'guardian_mobile',
        'followup_type',
        'priority',
        'trigger_reason',
        'description',
        'assigned_to',
        'assigned_to_name',
        'due_date',
        'status',
        'outcome',
        'outcome_recorded_at',
        'outcome_recorded_by',
        'parent_notified_at',
        'notification_result',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date:Y-m-d',
            'outcome_recorded_at' => 'datetime',
            'parent_notified_at' => 'datetime',
            'notification_result' => 'array',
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

    public function result(): BelongsTo
    {
        return $this->belongsTo(HealthCampaignResult::class, 'result_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function outcomeRecorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'outcome_recorded_by');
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
