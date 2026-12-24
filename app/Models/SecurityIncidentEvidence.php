<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityIncidentEvidence extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_incident_evidence';

    public const TYPES = [
        'photo' => 'Photo',
        'video_clip' => 'Video Clip',
        'document' => 'Document',
        'other' => 'Other',
    ];

    protected $fillable = [
        'tenant_id',
        'incident_id',
        'camera_id',
        'evidence_type',
        'title',
        'description',
        'file_url',
        'clip_start_at',
        'clip_end_at',
        'is_preserved',
        'tamper_hash',
        'hash_algorithm',
        'shared_with',
        'share_reference',
        'shared_at',
        'shared_by',
        'download_count',
        'last_downloaded_at',
        'last_downloaded_by',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'clip_start_at' => 'datetime',
            'clip_end_at' => 'datetime',
            'is_preserved' => 'boolean',
            'shared_at' => 'datetime',
            'download_count' => 'integer',
            'last_downloaded_at' => 'datetime',
        ];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(SecurityIncident::class, 'incident_id');
    }

    public function camera(): BelongsTo
    {
        return $this->belongsTo(CctvCamera::class, 'camera_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function sharer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by');
    }
}
