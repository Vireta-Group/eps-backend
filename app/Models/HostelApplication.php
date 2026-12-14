<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelApplication extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_applications';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_WAITLISTED = 'waitlisted';

    public const STATUS_ASSIGNED = 'assigned';

    public const BED_PREFERENCES = ['bunk_upper', 'bunk_lower', 'window_side', 'door_side', 'ground_floor'];

    protected $fillable = [
        'tenant_id',
        'application_number',
        'student_id',
        'academic_year_id',
        'preferred_building_id',
        'room_type_preference_id',
        'bed_preference',
        'meal_plan_preference',
        'special_requirements',
        'roommate_preference',
        'application_reason',
        'parent_consent_path',
        'emergency_medical',
        'status',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
        'rejection_reason',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'academic_year_id');
    }

    public function preferredBuilding(): BelongsTo
    {
        return $this->belongsTo(HostelBuilding::class, 'preferred_building_id');
    }

    public function roomTypePreference(): BelongsTo
    {
        return $this->belongsTo(HostelRoomType::class, 'room_type_preference_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(HostelAllocation::class, 'application_id');
    }
}
