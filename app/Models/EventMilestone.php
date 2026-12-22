<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventMilestone extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_milestones';

    public const TYPES = [
        'venue_booking_confirmed' => 'Venue Booking Confirmed',
        'budget_approved' => 'Budget Approved',
        'invitations_sent' => 'Invitations Sent',
        'registration_closed' => 'Registration Closed',
        'rehearsal_done' => 'Rehearsal Done',
        'event_day' => 'Event Day',
        'post_event_report_submitted' => 'Post-event Report Submitted',
        'custom' => 'Custom Milestone',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_COMPLETED];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'title',
        'milestone_type',
        'description',
        'target_date',
        'completed_at',
        'status',
        'is_critical_path',
        'depends_on_id',
        'sequence',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'target_date' => 'datetime',
            'completed_at' => 'datetime',
            'is_critical_path' => 'boolean',
            'sequence' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function dependsOn(): BelongsTo
    {
        return $this->belongsTo(EventMilestone::class, 'depends_on_id');
    }

    public function isDelayed(): bool
    {
        return $this->status !== self::STATUS_COMPLETED
            && $this->target_date !== null
            && $this->target_date->isPast();
    }
}
