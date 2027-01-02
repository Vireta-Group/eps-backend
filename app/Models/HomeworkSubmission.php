<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HomeworkSubmission extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'homework_submissions';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_LATE_SUBMITTED = 'late_submitted';

    public const STATUS_GRADED = 'graded';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SUBMITTED,
        self::STATUS_LATE_SUBMITTED,
        self::STATUS_GRADED,
    ];

    protected $fillable = [
        'tenant_id',
        'homework_id',
        'student_id',
        'status',
        'submission_text',
        'files',
        'submitted_at',
        'is_late',
        'marks_obtained',
        'grade',
        'feedback',
        'annotated_file',
        'graded_at',
        'graded_by',
        'resubmit_count',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'files' => 'array',
            'submitted_at' => 'datetime',
            'is_late' => 'boolean',
            'marks_obtained' => 'decimal:2',
            'graded_at' => 'datetime',
            'resubmit_count' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function homework(): BelongsTo
    {
        return $this->belongsTo(HomeworkAssignment::class, 'homework_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function gradedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'graded_by');
    }
}
