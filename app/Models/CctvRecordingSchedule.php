<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CctvRecordingSchedule extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_recording_schedules';

    public const RECORDING_TYPES = [
        'continuous' => 'Continuous Recording',
        'schedule' => 'Schedule Based',
        'motion' => 'Motion Detection',
        'event' => 'Event Triggered',
    ];

    public const SCHEDULE_MODES = [
        'school_hours' => 'School Hours',
        'night_mode' => 'Night Mode (Motion Detection Only)',
        'custom' => 'Custom Schedule',
    ];

    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public const DEFAULT_SCHOOL_START = '07:00';

    public const DEFAULT_SCHOOL_END = '19:00';

    protected $fillable = [
        'tenant_id',
        'camera_id',
        'name',
        'recording_type',
        'schedule_mode',
        'start_time',
        'end_time',
        'custom_days',
        'event_types',
        'notes',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'custom_days' => 'array',
            'event_types' => 'array',
            'is_active' => 'boolean',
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

    public function recordings(): HasMany
    {
        return $this->hasMany(CctvRecording::class, 'recording_schedule_id');
    }
}
