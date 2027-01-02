<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HomeworkAssignment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'homework_assignments';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_CLOSED = 'closed';

    public const TYPE_WRITTEN = 'written';

    public const TYPE_PROJECT = 'project';

    public const TYPE_PRESENTATION = 'presentation';

    public const TYPE_RESEARCH = 'research';

    public const TYPES = [
        self::TYPE_WRITTEN,
        self::TYPE_PROJECT,
        self::TYPE_PRESENTATION,
        self::TYPE_RESEARCH,
    ];

    public const SUBMISSION_TEXT = 'text';

    public const SUBMISSION_FILE = 'file';

    public const SUBMISSION_BOTH = 'both';

    public const SUBMISSION_TYPES = [
        self::SUBMISSION_TEXT,
        self::SUBMISSION_FILE,
        self::SUBMISSION_BOTH,
    ];

    protected $fillable = [
        'tenant_id',
        'academic_year_id',
        'school_class_id',
        'school_section_id',
        'subject_id',
        'teacher_id',
        'title',
        'description',
        'instructions',
        'homework_type',
        'assigned_date',
        'due_date',
        'due_time',
        'total_marks',
        'attachment_files',
        'rubric',
        'submission_type',
        'allowed_file_types',
        'max_file_size_kb',
        'late_submission_rules',
        'allow_late_submission',
        'late_penalty_percent',
        'allow_resubmit',
        'status',
        'published_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'assigned_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'total_marks' => 'decimal:2',
            'attachment_files' => 'array',
            'rubric' => 'array',
            'allowed_file_types' => 'array',
            'max_file_size_kb' => 'integer',
            'allow_late_submission' => 'boolean',
            'late_penalty_percent' => 'decimal:2',
            'allow_resubmit' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function schoolSection(): BelongsTo
    {
        return $this->belongsTo(SchoolSection::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(HomeworkSubmission::class, 'homework_id');
    }
}
