<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniMentorshipSession extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_mentorship_sessions';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [
        self::STATUS_SCHEDULED => 'Scheduled',
        self::STATUS_COMPLETED => 'Completed',
    ];

    protected $fillable = [
        'tenant_id',
        'mentorship_id',
        'session_date',
        'duration_minutes',
        'topics_discussed',
        'next_steps',
        'progress_notes',
        'mentor_feedback',
        'mentee_feedback',
        'mentor_rating',
        'status',
        'completed_at',
        'logged_by',
        'logged_by_type',
    ];

    protected function casts(): array
    {
        return [
            'session_date' => 'date:Y-m-d',
            'duration_minutes' => 'integer',
            'mentor_rating' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function mentorship(): BelongsTo
    {
        return $this->belongsTo(AlumniMentorship::class, 'mentorship_id');
    }
}
