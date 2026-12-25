<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthCheckupSchedule extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'health_checkup_schedules';

    public const CHECKUP_TYPES = [
        'general' => 'General Health Checkup',
        'eye' => 'Eye Examination',
        'dental' => 'Dental Checkup',
        'hearing' => 'Hearing Test',
        'nutritional' => 'Nutritional Assessment',
        'mental_health' => 'Mental Health Screening',
        'reproductive' => 'Reproductive Health',
    ];

    public const TARGET_SCOPES = [
        'all_students' => 'All Students',
        'class' => 'Specific Class',
        'section' => 'Specific Class & Section',
        'selected_students' => 'Selected Students',
    ];

    public const STATUSES = [
        'scheduled' => 'Scheduled',
        'in_progress' => 'In Progress',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'schedule_code',
        'title',
        'checkup_type',
        'schedule_date',
        'end_date',
        'school_class_id',
        'school_section_id',
        'target_scope',
        'target_student_ids',
        'examiner_name',
        'examiner_id',
        'venue',
        'consent_required',
        'status',
        'instructions',
        'notes',
        'is_demo',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'is_demo',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'target_student_ids' => 'array',
            'consent_required' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function schoolSection(): BelongsTo
    {
        return $this->belongsTo(SchoolSection::class);
    }

    public function examiner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'examiner_id');
    }

    public function checkups(): HasMany
    {
        return $this->hasMany(HealthCheckup::class, 'schedule_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
