<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniMentor extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_mentors';

    public const PREFERRED_CURRENT_STUDENTS = 'current_students';

    public const PREFERRED_RECENT_GRADUATES = 'recent_graduates';

    public const PREFERRED_ANY_ALUMNI = 'any_alumni';

    public const PREFERRED_MENTEES = [
        self::PREFERRED_CURRENT_STUDENTS => 'Current Students',
        self::PREFERRED_RECENT_GRADUATES => 'Recent Graduates',
        self::PREFERRED_ANY_ALUMNI => 'Any Alumni',
    ];

    public const COMMUNICATION_ONLINE = 'online';

    public const COMMUNICATION_IN_PERSON = 'in_person';

    public const COMMUNICATION_BOTH = 'both';

    public const COMMUNICATION_PREFERENCES = [
        self::COMMUNICATION_ONLINE => 'Online (Zoom/Meet)',
        self::COMMUNICATION_IN_PERSON => 'In-person',
        self::COMMUNICATION_BOTH => 'Both',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
        self::STATUS_INACTIVE => 'Inactive',
    ];

    protected $fillable = [
        'tenant_id',
        'program_id',
        'alumni_id',
        'account_id',
        'full_name',
        'email',
        'phone',
        'photo_url',
        'current_profession',
        'expertise',
        'mentorship_areas',
        'monthly_availability',
        'preferred_mentee',
        'communication_preference',
        'languages',
        'industry',
        'bio',
        'status',
        'approved_badge',
        'is_public',
        'reviewed_by',
        'reviewed_at',
        'review_note',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'mentorship_areas' => 'array',
            'languages' => 'array',
            'approved_badge' => 'boolean',
            'is_public' => 'boolean',
            'reviewed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(AlumniMentorshipProgram::class, 'program_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'account_id');
    }

    public function mentorships(): HasMany
    {
        return $this->hasMany(AlumniMentorship::class, 'mentor_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
