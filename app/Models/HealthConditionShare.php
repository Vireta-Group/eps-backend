<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthConditionShare extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'health_condition_shares';

    public const TARGET_TYPES = [
        'teacher' => 'Class Teacher / Teacher',
        'canteen_staff' => 'Canteen Staff',
        'canteen_manager' => 'Canteen Manager',
        'school_nurse' => 'School Nurse',
        'all_staff' => 'All Staff',
        'custom' => 'Custom User',
    ];

    public const PERMISSION_LEVELS = [
        'view' => 'View Only',
        'care_plan' => 'Care Plan Access',
        'full' => 'Full Medical Details',
    ];

    public const TEACHER_TARGETS = ['teacher', 'all_staff'];

    public const CANTEEN_TARGETS = ['canteen_staff', 'canteen_manager', 'all_staff'];

    public const ROLE_GROUPS = [
        'teacher' => ['teacher', 'class_teacher', 'department_head', 'principal', 'vice_principal', 'school_admin'],
        'canteen_staff' => ['canteen_staff', 'canteen_manager', 'canteen_supervisor', 'canteen'],
        'canteen_manager' => ['canteen_manager', 'canteen_supervisor', 'canteen'],
        'school_nurse' => ['school_nurse', 'nurse', 'medical_officer', 'doctor', 'first_aid_officer'],
        'all_staff' => ['teacher', 'class_teacher', 'canteen_staff', 'canteen_manager', 'canteen_supervisor', 'school_nurse', 'nurse', 'medical_officer', 'principal', 'vice_principal', 'school_admin'],
    ];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'medical_condition_id',
        'share_target_type',
        'shared_with_user_id',
        'shared_with_name',
        'shared_with_role',
        'permission_level',
        'can_view_action_plan',
        'can_view_medication',
        'can_view_emergency',
        'notes',
        'shared_by',
        'shared_at',
        'revoked_at',
        'revoked_by',
        'revoke_reason',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'can_view_action_plan' => 'boolean',
            'can_view_medication' => 'boolean',
            'can_view_emergency' => 'boolean',
            'is_active' => 'boolean',
            'shared_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function condition(): BelongsTo
    {
        return $this->belongsTo(MedicalCondition::class, 'medical_condition_id');
    }

    public function sharedWith(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_with_user_id');
    }

    public function sharedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
