<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniMentorshipProgram extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_mentorship_programs';

    public const TYPE_CAREER = 'career_mentorship';

    public const TYPE_ACADEMIC = 'academic_mentorship';

    public const TYPE_ENTREPRENEURSHIP = 'entrepreneurship_mentorship';

    public const TYPE_STUDY_ABROAD = 'study_abroad_guidance';

    public const TYPE_SKILL_DEVELOPMENT = 'skill_development';

    public const TYPE_GENERAL_LIFE_ADVICE = 'general_life_advice';

    public const TYPES = [
        self::TYPE_CAREER => 'Career Mentorship',
        self::TYPE_ACADEMIC => 'Academic Mentorship',
        self::TYPE_ENTREPRENEURSHIP => 'Entrepreneurship Mentorship',
        self::TYPE_STUDY_ABROAD => 'Study Abroad Guidance',
        self::TYPE_SKILL_DEVELOPMENT => 'Skill Development',
        self::TYPE_GENERAL_LIFE_ADVICE => 'General Life Advice',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_PAUSED => 'Paused',
        self::STATUS_CLOSED => 'Closed',
    ];

    protected $fillable = [
        'tenant_id',
        'title',
        'program_type',
        'description',
        'objectives',
        'status',
        'start_date',
        'end_date',
        'max_mentors',
        'max_mentees',
        'settings',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'max_mentors' => 'integer',
            'max_mentees' => 'integer',
            'settings' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function mentors(): HasMany
    {
        return $this->hasMany(AlumniMentor::class, 'program_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(AlumniMenteeApplication::class, 'program_id');
    }

    public function mentorships(): HasMany
    {
        return $this->hasMany(AlumniMentorship::class, 'program_id');
    }
}
