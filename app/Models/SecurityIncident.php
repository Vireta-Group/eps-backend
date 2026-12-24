<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SecurityIncident extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_incidents';

    public const TYPES = [
        'unauthorized_entry' => 'Unauthorized Entry',
        'suspicious_activity' => 'Suspicious Activity',
        'physical_altercation' => 'Physical Altercation',
        'theft_vandalism' => 'Theft/Vandalism',
        'accident_injury' => 'Accident/Injury',
        'fire_smoke' => 'Fire/Smoke',
        'medical_emergency' => 'Medical Emergency',
        'security_breach' => 'Security Breach',
        'custom' => 'Custom',
    ];

    public const SEVERITIES = ['low', 'medium', 'high', 'critical'];

    public const STATUSES = ['open', 'under_investigation', 'resolved', 'closed'];

    protected $fillable = [
        'tenant_id',
        'incident_code',
        'occurred_at',
        'camera_id',
        'location',
        'incident_type',
        'custom_type',
        'description',
        'involved_person',
        'reported_by',
        'severity',
        'video_clip_start_at',
        'video_clip_end_at',
        'photo_evidence_url',
        'action_taken',
        'status',
        'investigator_id',
        'investigation_started_at',
        'final_report',
        'final_report_generated_at',
        'resolved_at',
        'closed_at',
        'resolution_notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'video_clip_start_at' => 'datetime',
            'video_clip_end_at' => 'datetime',
            'investigation_started_at' => 'datetime',
            'final_report_generated_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function camera(): BelongsTo
    {
        return $this->belongsTo(CctvCamera::class, 'camera_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function investigator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'investigator_id');
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(SecurityIncidentEvidence::class, 'incident_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(SecurityIncidentNote::class, 'incident_id');
    }

    public function followups(): HasMany
    {
        return $this->hasMany(SecurityIncidentFollowup::class, 'incident_id');
    }
}
