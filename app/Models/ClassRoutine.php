<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClassRoutine extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'class_routines';

    public const STATUS_ACTIVE = 'active';

    protected $fillable = [
        'tenant_id',
        'academic_year_id',
        'school_class_id',
        'school_section_id',
        'day_of_week',
        'period_no',
        'period_name',
        'period_name_bn',
        'start_time',
        'end_time',
        'subject_id',
        'teacher_id',
        'substitute_teacher_id',
        'room',
        'is_break',
        'is_assembly',
        'is_online',
        'online_platform',
        'online_class_url',
        'substitute_note',
        'change_note',
        'changed_at',
        'is_published',
        'status',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'period_no' => 'integer',
            'is_break' => 'boolean',
            'is_assembly' => 'boolean',
            'is_online' => 'boolean',
            'is_published' => 'boolean',
            'changed_at' => 'datetime',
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

    public function substituteTeacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class, 'substitute_teacher_id');
    }
}
