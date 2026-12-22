<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventAttendanceLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_attendance_logs';

    public const RESULT_VALID = 'valid';

    public const RESULT_INVALID = 'invalid';

    public const RESULT_ALREADY_USED = 'already_used';

    public const RESULT_EXPIRED = 'expired';

    public const RESULTS = [
        self::RESULT_VALID,
        self::RESULT_INVALID,
        self::RESULT_ALREADY_USED,
        self::RESULT_EXPIRED,
    ];

    public const COLORS = [
        self::RESULT_VALID => '#16a34a',
        self::RESULT_INVALID => '#dc2626',
        self::RESULT_ALREADY_USED => '#f59e0b',
        self::RESULT_EXPIRED => '#111827',
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'gate_id',
        'gate_name',
        'participant_id',
        'pass_id',
        'scanned_code',
        'result',
        'scanned_by',
        'device_info',
        'photo_url',
        'scanned_at',
        'is_offline_sync',
        'offline_captured_at',
        'message',
    ];

    protected function casts(): array
    {
        return [
            'scanned_at' => 'datetime',
            'is_offline_sync' => 'boolean',
            'offline_captured_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(EventEntryGate::class, 'gate_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(EventParticipant::class, 'participant_id');
    }

    public function pass(): BelongsTo
    {
        return $this->belongsTo(EventEntryPass::class, 'pass_id');
    }

    public function scanner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by');
    }
}
