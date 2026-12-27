<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CertificateType extends Model
{
    use HasFactory, HasUuids;

    public const ISSUER_MODES = [
        'admin_only' => 'Admin Only',
        'teacher_admin' => 'Teacher & Admin',
        'custom_roles' => 'Custom Roles',
    ];

    public const DEFAULT_TYPES = [
        'participation' => [
            'name' => 'Participation Certificate',
            'code' => 'CERT-PARTICIPATION',
            'description' => 'Certificate for participation in any event, activity, or program.',
            'purpose' => 'Event, activity, competition, workshop, training or volunteer service participation.',
            'issuer_mode' => 'teacher_admin',
            'allowed_issuer_roles' => ['teacher', 'class_teacher', 'school_admin', 'principal', 'admin'],
            'approval_required' => false,
            'approver_roles' => [],
            'fee_required' => false,
            'fee_amount' => null,
            'validity_period_days' => null,
            'fields' => [
                ['field_key' => 'event_name', 'label' => 'Event / Activity Name', 'field_type' => 'text', 'is_required' => true],
                ['field_key' => 'participation_date', 'label' => 'Participation Date', 'field_type' => 'date', 'is_required' => true],
                ['field_key' => 'duration', 'label' => 'Duration', 'field_type' => 'text', 'is_required' => false],
                ['field_key' => 'role', 'label' => 'Role', 'field_type' => 'dropdown', 'options' => ['Participant', 'Performer', 'Volunteer'], 'is_required' => false],
                ['field_key' => 'organized_by', 'label' => 'Organized By', 'field_type' => 'text', 'is_required' => false],
            ],
        ],
        'achievement' => [
            'name' => 'Achievement Certificate',
            'code' => 'CERT-ACHIEVEMENT',
            'description' => 'Certificate for a specific achievement or accomplishment.',
            'purpose' => 'Academic, sports, cultural or other achievement recognition.',
            'issuer_mode' => 'teacher_admin',
            'allowed_issuer_roles' => ['teacher', 'class_teacher', 'school_admin', 'principal', 'admin'],
            'approval_required' => false,
            'approver_roles' => [],
            'fee_required' => false,
            'fee_amount' => null,
            'validity_period_days' => null,
            'fields' => [
                ['field_key' => 'achievement_title', 'label' => 'Achievement', 'field_type' => 'text', 'is_required' => true],
                ['field_key' => 'category', 'label' => 'Achievement Category', 'field_type' => 'dropdown', 'options' => ['Academic Achievement', 'Sports Achievement', 'Cultural Achievement', 'Other Achievement', 'Custom Achievement'], 'is_required' => true],
                ['field_key' => 'position', 'label' => 'Position / Rank', 'field_type' => 'text', 'is_required' => false],
                ['field_key' => 'event_name', 'label' => 'Event / Competition Name', 'field_type' => 'text', 'is_required' => false],
                ['field_key' => 'achievement_date', 'label' => 'Achievement Date', 'field_type' => 'date', 'is_required' => false],
                ['field_key' => 'award_prize', 'label' => 'Award / Prize', 'field_type' => 'text', 'is_required' => false],
            ],
        ],
        'merit' => [
            'name' => 'Merit Certificate',
            'code' => 'CERT-MERIT',
            'description' => 'Certificate for academic excellence or outstanding performance.',
            'purpose' => 'Academic excellence, outstanding performance and annual function recognition.',
            'issuer_mode' => 'teacher_admin',
            'allowed_issuer_roles' => ['teacher', 'class_teacher', 'school_admin', 'principal', 'vice_principal', 'admin'],
            'approval_required' => true,
            'approver_roles' => ['principal', 'vice_principal', 'school_admin', 'admin'],
            'fee_required' => false,
            'fee_amount' => null,
            'validity_period_days' => null,
            'fields' => [
                ['field_key' => 'merit_type', 'label' => 'Merit Type', 'field_type' => 'dropdown', 'options' => ['Academic Merit', 'Overall Merit', 'Staff Merit', 'Custom Merit'], 'is_required' => true],
                ['field_key' => 'achievement_detail', 'label' => 'Achievement / Merit Details', 'field_type' => 'multi_line', 'is_required' => true],
                ['field_key' => 'category', 'label' => 'Category', 'field_type' => 'text', 'is_required' => false],
                ['field_key' => 'event_name', 'label' => 'Event Name', 'field_type' => 'text', 'is_required' => false],
                ['field_key' => 'award_prize', 'label' => 'Award / Prize', 'field_type' => 'text', 'is_required' => false],
            ],
        ],
        'character' => [
            'name' => 'Character Certificate',
            'code' => 'CERT-CHARACTER',
            'description' => 'Official document about the character and conduct of a student or staff member.',
            'purpose' => 'Admission, job application, government, legal, migration, visa or scholarship purpose.',
            'issuer_mode' => 'admin_only',
            'allowed_issuer_roles' => ['principal', 'school_admin', 'admin'],
            'approval_required' => true,
            'approver_roles' => ['principal', 'school_admin', 'admin'],
            'fee_required' => false,
            'fee_amount' => null,
            'validity_period_days' => null,
            'fields' => [
                ['field_key' => 'date_of_birth', 'label' => 'Date of Birth', 'field_type' => 'date', 'is_required' => false],
                ['field_key' => 'class_or_designation', 'label' => 'Class / Designation', 'field_type' => 'text', 'is_required' => true],
                ['field_key' => 'duration_of_study', 'label' => 'Duration of Study / Service', 'field_type' => 'text', 'is_required' => false],
                ['field_key' => 'conduct', 'label' => 'Conduct', 'field_type' => 'dropdown', 'options' => ['Excellent', 'Good', 'Satisfactory'], 'is_required' => true],
                ['field_key' => 'character_description', 'label' => 'Character Description', 'field_type' => 'multi_line', 'is_required' => false],
                ['field_key' => 'recommendation_statement', 'label' => 'Recommendation Statement', 'field_type' => 'multi_line', 'is_required' => false],
            ],
        ],
        'completion' => [
            'name' => 'Completion Certificate',
            'code' => 'CERT-COMPLETION',
            'description' => 'Certificate for completing a course, program or training.',
            'purpose' => 'Academic year, training program, special course, workshop, skill development, online course or internship completion.',
            'issuer_mode' => 'teacher_admin',
            'allowed_issuer_roles' => ['teacher', 'class_teacher', 'school_admin', 'principal', 'admin'],
            'approval_required' => false,
            'approver_roles' => [],
            'fee_required' => false,
            'fee_amount' => null,
            'validity_period_days' => null,
            'fields' => [
                ['field_key' => 'program_name', 'label' => 'Program / Course Name', 'field_type' => 'text', 'is_required' => true],
                ['field_key' => 'start_date', 'label' => 'Start Date', 'field_type' => 'date', 'is_required' => false],
                ['field_key' => 'end_date', 'label' => 'End Date', 'field_type' => 'date', 'is_required' => false],
                ['field_key' => 'topics_covered', 'label' => 'Topics Covered', 'field_type' => 'multi_line', 'is_required' => false],
                ['field_key' => 'performance_grade', 'label' => 'Performance Grade', 'field_type' => 'text', 'is_required' => false],
            ],
        ],
    ];

    protected $fillable = [
        'tenant_id',
        'name',
        'code',
        'system_key',
        'description',
        'purpose',
        'issuer_mode',
        'allowed_issuer_roles',
        'approval_required',
        'approver_roles',
        'fee_required',
        'fee_amount',
        'validity_period_days',
        'default_template_id',
        'metadata',
        'is_system',
        'is_active',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'allowed_issuer_roles' => 'array',
            'approval_required' => 'boolean',
            'approver_roles' => 'array',
            'fee_required' => 'boolean',
            'fee_amount' => 'decimal:2',
            'validity_period_days' => 'integer',
            'metadata' => 'array',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function fields(): HasMany
    {
        return $this->hasMany(CertificateTypeField::class, 'certificate_type_id')->orderBy('sort_order');
    }

    public function templates(): HasMany
    {
        return $this->hasMany(CertificateTemplate::class, 'certificate_type_id');
    }

    public function defaultTemplate(): BelongsTo
    {
        return $this->belongsTo(CertificateTemplate::class, 'default_template_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
