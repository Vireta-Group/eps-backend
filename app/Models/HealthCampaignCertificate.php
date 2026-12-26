<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthCampaignCertificate extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'participant_id',
        'result_id',
        'student_id',
        'certificate_code',
        'recipient_name',
        'recipient_type',
        'class_name',
        'section_name',
        'roll_number',
        'campaign_name',
        'campaign_type',
        'service_received',
        'result_summary',
        'findings_status',
        'campaign_date',
        'doctor_name',
        'authority_name',
        'authority_designation',
        'authority_signature',
        'issued_at',
        'issued_by',
        'issued_by_name',
        'sent_to_parent_at',
        'notification_result',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'campaign_date' => 'date:Y-m-d',
            'issued_at' => 'datetime',
            'sent_to_parent_at' => 'datetime',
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

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
