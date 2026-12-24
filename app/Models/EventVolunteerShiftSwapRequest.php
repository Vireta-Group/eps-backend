<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventVolunteerShiftSwapRequest extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_volunteer_shift_swap_requests';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'shift_id',
        'requester_assignment_id',
        'target_assignment_id',
        'reason',
        'status',
        'reviewed_by',
        'reviewed_at',
        'response_notes',
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerShift::class, 'shift_id');
    }

    public function requesterAssignment(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerAssignment::class, 'requester_assignment_id');
    }

    public function targetAssignment(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerAssignment::class, 'target_assignment_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
