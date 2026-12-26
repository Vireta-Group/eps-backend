<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HealthCampaignParticipant extends Model
{
    use HasFactory, HasUuids;

    public const TYPES = [
        'student' => 'Student',
        'staff' => 'Staff',
        'custom' => 'Custom Participant',
    ];

    public const CONSENT_STATUSES = [
        'pending' => 'Pending',
        'consented' => 'Consented',
        'not_consented' => 'Not Consented',
        'not_required' => 'Not Required',
    ];

    public const PARTICIPATION_STATUSES = [
        'scheduled' => 'Scheduled',
        'present' => 'Present (Participated)',
        'absent' => 'Absent',
        'excluded' => 'Excluded',
        'deferred' => 'Deferred',
    ];

    public const CHECK_IN_METHODS = [
        'qr' => 'QR Scan',
        'manual' => 'Manual',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'participant_type',
        'participant_id',
        'participant_code',
        'participant_name',
        'class_name',
        'section_name',
        'roll_number',
        'gender',
        'department',
        'designation',
        'mobile',
        'guardian_name',
        'guardian_mobile',
        'consent_status',
        'participation_status',
        'batch_group',
        'scheduled_time',
        'token_number',
        'token_code',
        'check_in_method',
        'checked_in_at',
        'completed_at',
        'parent_notified_at',
        'notification_result',
        'excluded_reason',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'token_number' => 'integer',
            'checked_in_at' => 'datetime',
            'completed_at' => 'datetime',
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

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'participant_id');
    }

    public function consent(): HasOne
    {
        return $this->hasOne(HealthCampaignConsent::class, 'participant_id');
    }

    public function result(): HasOne
    {
        return $this->hasOne(HealthCampaignResult::class, 'participant_id');
    }

    public function followups(): HasMany
    {
        return $this->hasMany(HealthCampaignFollowup::class, 'participant_id');
    }

    public function certificate(): HasOne
    {
        return $this->hasOne(HealthCampaignCertificate::class, 'participant_id');
    }

    public function parentCommunication(): HasOne
    {
        return $this->hasOne(HealthCampaignParentCommunication::class, 'participant_id');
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
