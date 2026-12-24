<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventVolunteerApplication extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_volunteer_applications';

    public const AVAILABILITY_PRE_EVENT = 'pre_event';

    public const AVAILABILITY_EVENT_DAY = 'event_day';

    public const AVAILABILITY_POST_EVENT = 'post_event';

    public const AVAILABILITY_ALL_DAYS = 'all_days';

    public const AVAILABILITIES = [
        self::AVAILABILITY_PRE_EVENT => 'Pre-event (Setup Day)',
        self::AVAILABILITY_EVENT_DAY => 'Event Day',
        self::AVAILABILITY_POST_EVENT => 'Post-event (Cleanup)',
        self::AVAILABILITY_ALL_DAYS => 'All Days',
    ];

    public const PREFERRED_ROLES = [
        'registration_reception' => 'Registration / Reception',
        'guest_management' => 'Guest Management',
        'stage_management' => 'Stage Management',
        'food_service' => 'Food Service',
        'security_crowd_control' => 'Security / Crowd Control',
        'photography' => 'Photography',
        'technical_support' => 'Technical Support',
        'transport_coordination' => 'Transport Coordination',
        'medical_first_aid' => 'Medical / First Aid',
        'any_role' => 'Any Role',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_SELECTED = 'selected';

    public const STATUS_WAITLISTED = 'waitlisted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_SELECTED,
        self::STATUS_WAITLISTED,
        self::STATUS_REJECTED,
        self::STATUS_WITHDRAWN,
    ];

    public const SOURCE_INTERNAL = 'internal';

    public const SOURCE_PUBLIC = 'public';

    protected $fillable = [
        'tenant_id',
        'event_id',
        'recruitment_id',
        'volunteer_id',
        'user_id',
        'student_id',
        'name',
        'phone',
        'email',
        'photo_url',
        'availability',
        'preferred_role',
        'previous_experience',
        'special_skills',
        'emergency_contact_name',
        'emergency_contact_phone',
        'tshirt_size',
        'status',
        'waitlist_position',
        'review_notes',
        'reviewed_by',
        'reviewed_at',
        'selection_notified_at',
        'source',
        'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'waitlist_position' => 'integer',
            'reviewed_at' => 'datetime',
            'selection_notified_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function recruitment(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerRecruitment::class, 'recruitment_id');
    }

    public function volunteer(): BelongsTo
    {
        return $this->belongsTo(EventVolunteer::class, 'volunteer_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EventVolunteerAssignment::class, 'application_id');
    }
}
