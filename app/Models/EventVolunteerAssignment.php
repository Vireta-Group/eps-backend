<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventVolunteerAssignment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_volunteer_assignments';

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_REPLACED = 'replaced';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACCEPTED,
        self::STATUS_DECLINED,
        self::STATUS_REPLACED,
        self::STATUS_CANCELLED,
        self::STATUS_COMPLETED,
    ];

    public const ACTIVE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACCEPTED,
        self::STATUS_COMPLETED,
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'role_id',
        'volunteer_id',
        'application_id',
        'shift_id',
        'status',
        'assigned_at',
        'responded_at',
        'decline_reason',
        'reporting_time',
        'assigned_by',
        'notification_sent_at',
        'absent_alert_sent_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'responded_at' => 'datetime',
            'reporting_time' => 'datetime',
            'notification_sent_at' => 'datetime',
            'absent_alert_sent_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerRole::class, 'role_id');
    }

    public function volunteer(): BelongsTo
    {
        return $this->belongsTo(EventVolunteer::class, 'volunteer_id');
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerApplication::class, 'application_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerShift::class, 'shift_id');
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
