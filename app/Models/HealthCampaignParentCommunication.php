<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthCampaignParentCommunication extends Model
{
    use HasFactory, HasUuids;

    public const LETTER_TYPES = [
        'abnormal_result_letter' => 'Abnormal Result Letter',
    ];

    public const RESPONSE_STATUSES = [
        'pending' => 'Pending',
        'acknowledged' => 'Acknowledged',
        'meeting_requested' => 'Meeting Requested',
        'declined' => 'Declined',
        'concerned' => 'Concerned',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'participant_id',
        'result_id',
        'followup_id',
        'student_id',
        'letter_type',
        'letter_number',
        'parent_name',
        'student_name',
        'class_name',
        'section_name',
        'findings_summary',
        'recommended_action',
        'doctor_suggestion',
        'letter_payload',
        'letter_generated_at',
        'notified_at',
        'notification_result',
        'response_status',
        'response_notes',
        'responded_at',
        'responded_by',
        'meeting_scheduled_at',
        'meeting_notes',
        'meeting_scheduled_by',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'letter_payload' => 'array',
            'letter_generated_at' => 'datetime',
            'notified_at' => 'datetime',
            'notification_result' => 'array',
            'responded_at' => 'datetime',
            'meeting_scheduled_at' => 'datetime',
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

    public function followup(): BelongsTo
    {
        return $this->belongsTo(HealthCampaignFollowup::class, 'followup_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }

    public function meetingScheduler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'meeting_scheduled_by');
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
