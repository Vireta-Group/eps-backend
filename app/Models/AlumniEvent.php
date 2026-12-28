<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniEvent extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_events';

    public const TYPE_ANNUAL_REUNION = 'annual_reunion';

    public const TYPE_PRIZE_GIVING = 'prize_giving_ceremony';

    public const TYPE_FOUNDATION_ANNIVERSARY = 'school_foundation_anniversary';

    public const TYPE_SPECIAL_LECTURE = 'special_lecture';

    public const TYPE_CAREER_TALK = 'career_talk';

    public const TYPE_SPORTS_EVENT = 'sports_event';

    public const TYPE_CULTURAL_PROGRAM = 'cultural_program';

    public const TYPES = [
        self::TYPE_ANNUAL_REUNION => 'Annual Reunion',
        self::TYPE_PRIZE_GIVING => 'Prize Giving Ceremony',
        self::TYPE_FOUNDATION_ANNIVERSARY => 'School Foundation Anniversary',
        self::TYPE_SPECIAL_LECTURE => 'Special Lecture',
        self::TYPE_CAREER_TALK => 'Career Talk',
        self::TYPE_SPORTS_EVENT => 'Sports Event',
        self::TYPE_CULTURAL_PROGRAM => 'Cultural Program',
    ];

    public const TARGET_ALL = 'all';

    public const TARGET_BATCH = 'batch';

    public const TARGET_LOCATION = 'location';

    public const TARGET_INDUSTRY = 'industry';

    public const TARGETS = [
        self::TARGET_ALL => 'All Alumni',
        self::TARGET_BATCH => 'Specific Batch',
        self::TARGET_LOCATION => 'Specific Location',
        self::TARGET_INDUSTRY => 'Specific Industry',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'title',
        'description',
        'event_type',
        'start_at',
        'end_at',
        'venue',
        'venue_address',
        'cover_image_url',
        'target_type',
        'target_batch_id',
        'target_location',
        'target_industry',
        'rsvp_deadline',
        'status',
        'invitation_message',
        'invitation_sent_at',
        'reminder_sent_at',
        'reminder_count',
        'completed_at',
        'cancelled_at',
        'cancel_reason',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'rsvp_deadline' => 'datetime',
            'invitation_sent_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'reminder_count' => 'integer',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AlumniBatch::class, 'target_batch_id');
    }

    public function invitees(): HasMany
    {
        return $this->hasMany(AlumniEventInvitee::class, 'event_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
