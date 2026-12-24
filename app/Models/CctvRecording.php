<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvRecording extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_recordings';

    public const STATUSES = ['available', 'archived', 'deleted'];

    public const STORAGE_TYPES = ['local', 'cloud'];

    protected $fillable = [
        'tenant_id',
        'camera_id',
        'recording_schedule_id',
        'started_at',
        'ended_at',
        'duration_seconds',
        'file_url',
        'file_size_mb',
        'storage_type',
        'quality',
        'fps',
        'compression',
        'is_preserved',
        'preserved_at',
        'preserved_by',
        'preserve_label',
        'status',
        'deleted_at',
        'deletion_reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_seconds' => 'integer',
            'file_size_mb' => 'decimal:2',
            'fps' => 'integer',
            'is_preserved' => 'boolean',
            'preserved_at' => 'datetime',
            'deleted_at' => 'datetime',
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

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(CctvRecordingSchedule::class, 'recording_schedule_id');
    }

    public function preserver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'preserved_by');
    }
}
