<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthCampaignConsent extends Model
{
    use HasFactory, HasUuids;

    public const CONSENT_STATUSES = [
        'pending' => 'Pending',
        'consented' => 'Consented',
        'not_consented' => 'Not Consented',
    ];

    public const METHODS = [
        'digital' => 'Digital Consent (App)',
        'physical_form' => 'Physical Form Scan Upload',
    ];

    public const CHANNELS = [
        'app' => 'Parent App',
        'paper_form' => 'Physical Form',
        'upload' => 'Scanned Upload',
        'staff_entry' => 'Staff Entry',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'participant_id',
        'consent_status',
        'consent_method',
        'parent_name',
        'parent_signature',
        'consent_date',
        'form_file_url',
        'responded_at',
        'responded_by',
        'response_channel',
        'last_reminder_sent_at',
        'reminder_count',
        'reminder_result',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'consent_date' => 'date:Y-m-d',
            'responded_at' => 'datetime',
            'last_reminder_sent_at' => 'datetime',
            'reminder_count' => 'integer',
            'reminder_result' => 'array',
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

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }
}
