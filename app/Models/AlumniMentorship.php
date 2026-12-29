<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniMentorship extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_mentorships';

    public const STATUS_PENDING_MENTOR_APPROVAL = 'pending_mentor_approval';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING_MENTOR_APPROVAL => 'Pending Mentor Approval',
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_DECLINED => 'Declined',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'program_id',
        'mentor_id',
        'mentee_application_id',
        'mentee_alumni_id',
        'mentee_account_id',
        'status',
        'requested_at',
        'mentor_approved_at',
        'mentor_declined_at',
        'decline_reason',
        'started_at',
        'completed_at',
        'rating',
        'rating_comment',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'mentor_approved_at' => 'datetime',
            'mentor_declined_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'rating' => 'integer',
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

    public function mentor(): BelongsTo
    {
        return $this->belongsTo(AlumniMentor::class, 'mentor_id');
    }

    public function menteeApplication(): BelongsTo
    {
        return $this->belongsTo(AlumniMenteeApplication::class, 'mentee_application_id');
    }

    public function menteeAlumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'mentee_alumni_id');
    }

    public function menteeAccount(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'mentee_account_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(AlumniMentorshipSession::class, 'mentorship_id');
    }
}
