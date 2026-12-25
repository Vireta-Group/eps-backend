<?php

namespace App\Services\Health;

use App\Models\HealthConditionShare;
use App\Models\MedicalCondition;
use App\Services\Health\Concerns\HealthProfileHelpers;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Str;

class HealthConditionService
{
    use HealthProfileHelpers;

    public const DETAIL_FIELDS = [
        'asthma' => ['severity', 'triggers', 'inhaler_type', 'inhaler_location', 'action_plan', 'emergency_medication'],
        'diabetes' => ['diabetes_type', 'insulin_dependent', 'target_blood_sugar_range', 'insulin_available_at_school', 'medicine_available_at_school', 'hypoglycemia_action_plan'],
        'epilepsy' => ['seizure_type', 'frequency', 'medication', 'seizure_action_plan', 'prolonged_seizure_action'],
        'heart_condition' => ['condition_type', 'activity_restriction', 'emergency_medication', 'action_plan'],
        'sickle_cell' => ['crisis_triggers', 'pain_action_plan', 'emergency_medication', 'hydration_plan'],
        'adhd_autism' => ['support_plan', 'triggers', 'management_strategy', 'support_required', 'crisis_plan'],
        'mental_health' => ['condition_type', 'support_required', 'crisis_plan', 'triggers', 'management_strategy'],
        'custom' => ['notes', 'action_plan'],
    ];

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(): array
    {
        return [
            'condition_keys' => MedicalCondition::CONDITION_KEYS,
            'condition_types' => MedicalCondition::CONDITION_TYPES,
            'severities' => MedicalCondition::SEVERITIES,
            'detail_fields' => self::DETAIL_FIELDS,
            'share_target_types' => HealthConditionShare::TARGET_TYPES,
            'permission_levels' => HealthConditionShare::PERMISSION_LEVELS,
        ];
    }

    protected function findCondition(string $tenantId, string $id): MedicalCondition
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $condition = MedicalCondition::where('tenant_id', $tenantId)->find($id);
        if (! $condition) {
            abort(404);
        }

        return $condition;
    }

    protected function findShare(string $tenantId, string $id): HealthConditionShare
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $share = HealthConditionShare::where('tenant_id', $tenantId)->find($id);
        if (! $share) {
            abort(404);
        }

        return $share;
    }

    public function conditionPayload(MedicalCondition $condition, bool $withShares = false): array
    {
        $student = $condition->student;
        if ($student) {
            $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        }
        $shares = $withShares
            ? $condition->conditionShares()->with(['sharedWith', 'sharedBy'])->orderByDesc('shared_at')->get()
            : collect();

        return [
            'id' => $condition->id,
            'tenant_id' => $condition->tenant_id,
            'student_id' => $condition->student_id,
            'student' => $student ? $this->healthStudentSummary($student) : null,
            'condition_name' => $condition->condition_name,
            'condition_key' => $condition->condition_key,
            'condition_key_label' => MedicalCondition::CONDITION_KEYS[$condition->condition_key] ?? null,
            'condition_type' => $condition->condition_type,
            'condition_type_label' => MedicalCondition::CONDITION_TYPES[$condition->condition_type] ?? $condition->condition_type,
            'severity' => $condition->severity,
            'description' => $condition->description,
            'triggers' => $condition->triggers,
            'management_plan' => $condition->management_plan,
            'action_plan' => $condition->action_plan ?: $condition->management_plan,
            'action_plan_document_url' => $condition->action_plan_document_url,
            'details' => (array) ($condition->details ?? []),
            'doctor_name' => $condition->doctor_name,
            'doctor_contact' => $condition->doctor_contact,
            'medication' => $condition->medication,
            'share_with_teacher' => (bool) $condition->share_with_teacher,
            'share_with_canteen' => (bool) $condition->share_with_canteen,
            'is_active' => (bool) $condition->is_active,
            'shares' => $withShares ? $shares->map(fn (HealthConditionShare $share) => $this->sharePayload($share))->all() : null,
            'active_shares_count' => $condition->conditionShares()->where('is_active', true)->count(),
            'created_by' => $condition->created_by,
            'created_at' => $condition->created_at?->toIso8601String(),
            'updated_at' => $condition->updated_at?->toIso8601String(),
        ];
    }

    public function sharePayload(HealthConditionShare $share): array
    {
        $share->loadMissing(['sharedWith', 'sharedBy', 'revokedBy', 'condition']);
        $condition = $share->condition;

        return [
            'id' => $share->id,
            'tenant_id' => $share->tenant_id,
            'student_id' => $share->student_id,
            'medical_condition_id' => $share->medical_condition_id,
            'condition_name' => $condition?->condition_name,
            'share_target_type' => $share->share_target_type,
            'share_target_type_label' => HealthConditionShare::TARGET_TYPES[$share->share_target_type] ?? $share->share_target_type,
            'shared_with_user_id' => $share->shared_with_user_id,
            'shared_with_name' => $share->shared_with_name ?: $this->healthDisplayName($share->sharedWith),
            'shared_with_role' => $share->shared_with_role,
            'permission_level' => $share->permission_level,
            'permission_level_label' => HealthConditionShare::PERMISSION_LEVELS[$share->permission_level] ?? $share->permission_level,
            'can_view_action_plan' => (bool) $share->can_view_action_plan,
            'can_view_medication' => (bool) $share->can_view_medication,
            'can_view_emergency' => (bool) $share->can_view_emergency,
            'notes' => $share->notes,
            'shared_by' => $share->shared_by,
            'shared_by_name' => $this->healthDisplayName($share->sharedBy),
            'shared_at' => $share->shared_at?->toIso8601String(),
            'is_active' => (bool) $share->is_active,
            'revoked_at' => $share->revoked_at?->toIso8601String(),
            'revoked_by' => $share->revoked_by,
            'revoked_by_name' => $this->healthDisplayName($share->revokedBy),
            'revoke_reason' => $share->revoke_reason,
        ];
    }

    protected function mapConditionData(array $data, ?MedicalCondition $existing = null): array
    {
        $key = $data['condition_key'] ?? $existing?->condition_key;
        $name = $data['condition_name'] ?? $existing?->condition_name ?? (MedicalCondition::CONDITION_KEYS[$key] ?? 'Medical Condition');
        $actionPlan = array_key_exists('action_plan', $data) ? $data['action_plan'] : $existing?->action_plan;
        $managementPlan = array_key_exists('management_plan', $data)
            ? $data['management_plan']
            : ($actionPlan ?: $existing?->management_plan);
        $details = array_key_exists('details', $data) ? $data['details'] : ($existing?->details ?? []);
        if (! is_array($details)) {
            $details = [];
        }
        if (isset($data['details']) && is_array($data['details'])) {
            // Keep only schema-known fields for the selected key plus any explicitly custom keys.
            $known = self::DETAIL_FIELDS[$key ?? 'custom'] ?? self::DETAIL_FIELDS['custom'];
            $filtered = [];
            foreach ($data['details'] as $detailKey => $detailValue) {
                if (in_array($detailKey, $known, true) || in_array($detailKey, ['condition_type_sub', 'blood_sugar_range'], true)) {
                    $filtered[$detailKey] = $detailValue;
                }
            }
            $details = $filtered;
        }

        return [
            'condition_name' => $name,
            'condition_key' => $key,
            'condition_type' => $data['condition_type'] ?? $existing?->condition_type ?? 'chronic',
            'severity' => array_key_exists('severity', $data) ? $data['severity'] : $existing?->severity,
            'description' => array_key_exists('description', $data) ? $data['description'] : $existing?->description,
            'triggers' => array_key_exists('triggers', $data) ? $data['triggers'] : $existing?->triggers,
            'action_plan' => $actionPlan,
            'management_plan' => $managementPlan,
            'action_plan_document_url' => array_key_exists('action_plan_document_url', $data) ? $data['action_plan_document_url'] : $existing?->action_plan_document_url,
            'details' => $details,
            'doctor_name' => array_key_exists('doctor_name', $data) ? $data['doctor_name'] : $existing?->doctor_name,
            'doctor_contact' => array_key_exists('doctor_contact', $data) ? $data['doctor_contact'] : $existing?->doctor_contact,
            'medication' => array_key_exists('medication', $data) ? $data['medication'] : $existing?->medication,
            'share_with_teacher' => array_key_exists('share_with_teacher', $data) ? (bool) $data['share_with_teacher'] : (bool) ($existing?->share_with_teacher ?? false),
            'share_with_canteen' => array_key_exists('share_with_canteen', $data) ? (bool) $data['share_with_canteen'] : (bool) ($existing?->share_with_canteen ?? false),
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) ($existing?->is_active ?? true),
        ];
    }

    protected function ensureRoleShare(MedicalCondition $condition, string $targetType, $actor): void
    {
        $exists = HealthConditionShare::where('tenant_id', $condition->tenant_id)
            ->where('medical_condition_id', $condition->id)
            ->where('share_target_type', $targetType)
            ->whereNull('shared_with_user_id')
            ->where('is_active', true)
            ->exists();
        if ($exists) {
            return;
        }
        HealthConditionShare::create([
            'tenant_id' => $condition->tenant_id,
            'student_id' => $condition->student_id,
            'medical_condition_id' => $condition->id,
            'share_target_type' => $targetType,
            'shared_with_user_id' => null,
            'shared_with_name' => HealthConditionShare::TARGET_TYPES[$targetType] ?? $targetType,
            'shared_with_role' => $targetType,
            'permission_level' => 'care_plan',
            'can_view_action_plan' => true,
            'can_view_medication' => true,
            'can_view_emergency' => false,
            'shared_by' => $actor?->id,
            'shared_at' => now(),
            'is_active' => true,
            'created_by' => $actor?->id,
            'updated_by' => $actor?->id,
        ]);
    }

    protected function syncFlagShares(MedicalCondition $condition, $actor): void
    {
        if ($condition->share_with_teacher) {
            $this->ensureRoleShare($condition, 'teacher', $actor);
        }
        if ($condition->share_with_canteen) {
            $this->ensureRoleShare($condition, 'canteen_staff', $actor);
        }
    }

    public function listStudentConditions(string $tenantId, ?string $identifier, array $filters = []): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $query = MedicalCondition::where('tenant_id', $tenantId)->where('student_id', $student->id);
        if (! empty($filters['condition_key'])) {
            $query->where('condition_key', $filters['condition_key']);
        }
        if (! empty($filters['severity'])) {
            $query->where('severity', $filters['severity']);
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('condition_name', 'ilike', $like)->orWhere('description', 'ilike', $like);
            });
        }
        $conditions = $query->with('student')->orderByDesc('is_active')->orderBy('condition_name')->get();

        return [
            'student' => $this->healthStudentSummary($student),
            'total' => $conditions->count(),
            'conditions' => $conditions->map(fn (MedicalCondition $condition) => $this->conditionPayload($condition, true))->all(),
        ];
    }

    public function createCondition(string $tenantId, ?string $identifier, array $data, $actor): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $mapped = $this->mapConditionData($data);
        $condition = MedicalCondition::create(array_merge($mapped, [
            'tenant_id' => $tenantId,
            'student_id' => $student->id,
            'created_by' => $actor?->id,
        ]));
        $this->syncFlagShares($condition, $actor);

        return $this->conditionPayload($condition->fresh(['student']), true);
    }

    public function showCondition(string $tenantId, string $id): array
    {
        $condition = $this->findCondition($tenantId, $id);

        return $this->conditionPayload($condition, true);
    }

    public function updateCondition(string $tenantId, string $id, array $data, $actor): array
    {
        $condition = $this->findCondition($tenantId, $id);
        $mapped = $this->mapConditionData($data, $condition);
        $condition->fill($mapped);
        $condition->save();
        $this->syncFlagShares($condition, $actor);

        return $this->conditionPayload($condition->fresh(['student']), true);
    }

    public function deleteCondition(string $tenantId, string $id): array
    {
        $condition = $this->findCondition($tenantId, $id);
        $payload = $this->conditionPayload($condition, true);
        $condition->delete();

        return ['deleted' => true, 'condition' => $payload];
    }

    public function shareCondition(string $tenantId, string $id, array $data, $actor): array
    {
        $condition = $this->findCondition($tenantId, $id);
        $targetType = $data['share_target_type'] ?? 'teacher';
        if (! array_key_exists($targetType, HealthConditionShare::TARGET_TYPES)) {
            $this->fail('share_target_type', 'Invalid share target type.');
        }
        $userId = $data['shared_with_user_id'] ?? null;
        $user = null;
        if ($userId) {
            $user = $this->findTenantUser($tenantId, $userId, 'shared_with_user_id', true);
        }
        $permissionLevel = $data['permission_level'] ?? 'care_plan';
        if (! array_key_exists($permissionLevel, HealthConditionShare::PERMISSION_LEVELS)) {
            $this->fail('permission_level', 'Invalid permission level.');
        }
        $share = HealthConditionShare::where('tenant_id', $tenantId)
            ->where('medical_condition_id', $condition->id)
            ->where('share_target_type', $targetType)
            ->when($userId, fn ($q) => $q->where('shared_with_user_id', $userId), fn ($q) => $q->whereNull('shared_with_user_id'))
            ->where('is_active', true)
            ->first();
        $payload = [
            'tenant_id' => $tenantId,
            'student_id' => $condition->student_id,
            'medical_condition_id' => $condition->id,
            'share_target_type' => $targetType,
            'shared_with_user_id' => $userId ?: null,
            'shared_with_name' => $data['shared_with_name'] ?? ($user ? $this->healthDisplayName($user) : (HealthConditionShare::TARGET_TYPES[$targetType] ?? $targetType)),
            'shared_with_role' => $data['shared_with_role'] ?? ($user ? ($this->healthRoleSlugs($user)[0] ?? null) : $targetType),
            'permission_level' => $permissionLevel,
            'can_view_action_plan' => array_key_exists('can_view_action_plan', $data) ? (bool) $data['can_view_action_plan'] : true,
            'can_view_medication' => array_key_exists('can_view_medication', $data) ? (bool) $data['can_view_medication'] : true,
            'can_view_emergency' => array_key_exists('can_view_emergency', $data) ? (bool) $data['can_view_emergency'] : true,
            'notes' => $data['notes'] ?? null,
            'shared_by' => $actor?->id,
            'shared_at' => now(),
            'is_active' => true,
            'updated_by' => $actor?->id,
        ];
        if (! $share) {
            $payload['created_by'] = $actor?->id;
            $share = HealthConditionShare::create($payload);
        } else {
            $share->fill($payload);
            $share->save();
        }
        if (in_array($targetType, HealthConditionShare::TEACHER_TARGETS, true) && ! array_key_exists('share_with_teacher', $data)) {
            $condition->share_with_teacher = true;
        }
        if (in_array($targetType, HealthConditionShare::CANTEEN_TARGETS, true) && ! array_key_exists('share_with_canteen', $data)) {
            $condition->share_with_canteen = true;
        }
        $condition->save();

        return $this->sharePayload($share->fresh());
    }

    public function listShares(string $tenantId, string $conditionId): array
    {
        $condition = $this->findCondition($tenantId, $conditionId);
        $shares = $condition->conditionShares()->with(['sharedWith', 'sharedBy', 'revokedBy', 'condition'])
            ->orderByDesc('shared_at')->get();

        return [
            'condition' => $this->conditionPayload($condition),
            'total' => $shares->count(),
            'active' => $shares->where('is_active', true)->count(),
            'shares' => $shares->map(fn (HealthConditionShare $share) => $this->sharePayload($share))->all(),
        ];
    }

    public function revokeShare(string $tenantId, string $shareId, array $data, $actor): array
    {
        $share = $this->findShare($tenantId, $shareId);
        if (! $share->is_active) {
            $this->fail('share', 'Share is already revoked.');
        }
        $share->is_active = false;
        $share->revoked_at = now();
        $share->revoked_by = $actor?->id;
        $share->revoke_reason = $data['revoke_reason'] ?? ($data['reason'] ?? null);
        $share->updated_by = $actor?->id;
        $share->save();

        $condition = $share->condition;
        if ($condition) {
            $teacherExists = $condition->conditionShares()->where('is_active', true)
                ->whereIn('share_target_type', HealthConditionShare::TEACHER_TARGETS)->exists();
            $canteenExists = $condition->conditionShares()->where('is_active', true)
                ->whereIn('share_target_type', HealthConditionShare::CANTEEN_TARGETS)->exists();
            $condition->share_with_teacher = $teacherExists || ((bool) $condition->share_with_teacher && $share->share_target_type !== 'teacher');
            $condition->share_with_canteen = $canteenExists || ((bool) $condition->share_with_canteen && $share->share_target_type !== 'canteen_staff');
            if (in_array($share->share_target_type, ['teacher', 'all_staff'], true) && ! $teacherExists) {
                $condition->share_with_teacher = false;
            }
            if (in_array($share->share_target_type, ['canteen_staff', 'canteen_manager', 'all_staff'], true) && ! $canteenExists) {
                $condition->share_with_canteen = false;
            }
            $condition->save();
        }

        return $this->sharePayload($share->fresh());
    }

    public function sharedWithMe($user, array $filters = []): array
    {
        $tenantId = $user->tenant_id;
        $roleSlugs = $this->healthRoleSlugs($user);
        if ($user->user_type === 'teacher') {
            $roleSlugs[] = 'teacher';
        }
        $roleSlugs = array_values(array_unique($roleSlugs));
        $isTeacher = in_array($user->user_type, ['teacher', 'staff'], true) || (bool) array_intersect($roleSlugs, ['teacher', 'class_teacher', 'department_head', 'principal', 'vice_principal', 'school_admin', 'all_staff']);
        $isCanteen = (bool) array_intersect($roleSlugs, ['canteen_staff', 'canteen_manager', 'canteen_supervisor', 'canteen', 'all_staff']);
        $roleTargets = $roleSlugs;
        if ($isTeacher) {
            $roleTargets = array_merge($roleTargets, ['teacher']);
        }
        if ($isCanteen) {
            $roleTargets = array_merge($roleTargets, ['canteen_staff', 'canteen_manager']);
        }
        $roleSlugs = array_values(array_unique($roleTargets));

        $query = MedicalCondition::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($where) use ($user, $roleSlugs, $isTeacher, $isCanteen) {
                $where->whereHas('conditionShares', function ($shareQuery) use ($user, $roleSlugs) {
                    $shareQuery->where('is_active', true)
                        ->where(function ($target) use ($user, $roleSlugs) {
                            $target->where('shared_with_user_id', $user->id)
                                ->orWhere(function ($roleTarget) use ($roleSlugs) {
                                    $roleTarget->whereNull('shared_with_user_id')
                                        ->where(function ($roleQuery) use ($roleSlugs) {
                                            $roleQuery->whereIn('share_target_type', $roleSlugs)
                                                ->orWhere('share_target_type', 'all_staff');
                                        });
                                });
                        });
                });
                if ($isTeacher) {
                    $where->orWhere('share_with_teacher', true);
                }
                if ($isCanteen) {
                    $where->orWhere('share_with_canteen', true);
                }
            });
        if (! empty($filters['condition_key'])) {
            $query->where('condition_key', $filters['condition_key']);
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('condition_name', 'ilike', $like)->orWhere('description', 'ilike', $like);
            });
        }
        if (! empty($filters['class_id']) || ! empty($filters['section_id']) || ! empty($filters['student_id'])) {
            $query->whereHas('student', function ($studentQuery) use ($filters) {
                $this->applyHealthStudentFilters($studentQuery, $filters);
            });
        }
        $conditions = $query->with(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection'])->orderBy('condition_name')->get();
        $items = [];
        foreach ($conditions as $condition) {
            $share = $condition->conditionShares()->where('is_active', true)
                ->where(function ($q) use ($user, $roleSlugs) {
                    $q->where('shared_with_user_id', $user->id)
                        ->orWhere(function ($roleTarget) use ($roleSlugs) {
                            $roleTarget->whereNull('shared_with_user_id')
                                ->where(function ($roleQuery) use ($roleSlugs) {
                                    $roleQuery->whereIn('share_target_type', $roleSlugs)
                                        ->orWhere('share_target_type', 'all_staff');
                                });
                        });
                })->orderByRaw("case when shared_with_user_id is not null then 0 else 1 end")->first();
            $canViewAction = $share ? (bool) $share->can_view_action_plan : true;
            $canViewMedication = $share ? (bool) $share->can_view_medication : true;
            $canViewEmergency = $share ? (bool) $share->can_view_emergency : false;
            $student = $condition->student;
            $guardian = $student ? $this->primaryGuardian($student) : null;
            $item = $this->conditionPayload($condition);
            $item['action_plan'] = $canViewAction ? ($condition->action_plan ?: $condition->management_plan) : null;
            $item['management_plan'] = $canViewAction ? $condition->management_plan : null;
            $item['medication'] = $canViewMedication ? $condition->medication : null;
            $item['details'] = $canViewAction ? (array) ($condition->details ?? []) : [];
            $item['emergency_contact'] = $canViewEmergency && $guardian ? [
                'name' => $guardian->name_en ?: $guardian->name_bn,
                'relationship' => $guardian->guardian_type,
                'mobile' => $guardian->mobile,
            ] : null;
            $item['permission'] = [
                'share_id' => $share?->id,
                'permission_level' => $share?->permission_level,
                'can_view_action_plan' => $canViewAction,
                'can_view_medication' => $canViewMedication,
                'can_view_emergency' => $canViewEmergency,
            ];
            $item['shared_via'] = $share ? $share->share_target_type : ($condition->share_with_teacher ? 'teacher' : 'canteen_staff');
            $items[] = $item;
        }

        return [
            'total' => count($items),
            'items' => $items,
        ];
    }
}
