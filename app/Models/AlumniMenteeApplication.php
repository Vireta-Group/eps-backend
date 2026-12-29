<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniMenteeApplication extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_mentee_applications';

    public const APPLICANT_STUDENT = 'student';

    public const APPLICANT_YOUNG_ALUMNI = 'young_alumni';

    public const APPLICANT_TYPES = [
        self::APPLICANT_STUDENT => 'Current Student',
        self::APPLICANT_YOUNG_ALUMNI => 'Young Alumni',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_MENTOR_APPROVED = 'mentor_approved';

    public const STATUS_MENTOR_DECLINED = 'mentor_declined';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_MATCHED => 'Matched',
        self::STATUS_MENTOR_APPROVED => 'Mentor Approved',
        self::STATUS_MENTOR_DECLINED => 'Mentor Declined',
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'program_id',
        'applicant_type',
        'alumni_id',
        'account_id',
        'applicant_name',
        'applicant_email',
        'applicant_phone',
        'current_class_or_year',
        'organization',
        'mentorship_type',
        'goals',
        'preferred_mentor_industry',
        'availability',
        'preferred_mentor_id',
        'status',
        'matched_mentor_id',
        'matched_at',
    ];

    protected function casts(): array
    {
        return [
            'matched_at' => 'datetime',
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

    public function preferredMentor(): BelongsTo
    {
        return $this->belongsTo(AlumniMentor::class, 'preferred_mentor_id');
    }

    public function matchedMentor(): BelongsTo
    {
        return $this->belongsTo(AlumniMentor::class, 'matched_mentor_id');
    }

    public function mentorships(): HasMany
    {
        return $this->hasMany(AlumniMentorship::class, 'mentee_application_id');
    }
}
