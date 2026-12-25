<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthConditionShare;
use App\Models\MedicalCondition;
use App\Services\Health\HealthConditionService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 2: Medical Condition Management - disease-specific enriched records (asthma, diabetes, epilepsy, heart condition, sickle cell, ADHD/autism, mental health) with action plan and details, sharing with class teacher / canteen / nurse / custom users, permission-controlled shared-with-me view, and share revocation.', weight: 124)]
class HealthConditionController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthConditionService $conditions
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access medical condition management.', 403);
        }

        return null;
    }

    protected function conditionValidationRules(bool $creating = false): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'condition_key' => ['nullable', Rule::in(array_keys(MedicalCondition::CONDITION_KEYS)), 'required_without:condition_name'],
            'condition_name' => ['nullable', 'string', 'max:200', 'required_without:condition_key'],
            'condition_type' => ['nullable', Rule::in(array_keys(MedicalCondition::CONDITION_TYPES))],
            'severity' => ['nullable', Rule::in(array_keys(MedicalCondition::SEVERITIES))],
            'description' => ['nullable', 'string'],
            'triggers' => ['nullable', 'string'],
            'management_plan' => ['nullable', 'string'],
            'action_plan' => ['nullable', 'string'],
            'action_plan_document_url' => ['nullable', 'string'],
            'details' => ['nullable', 'array'],
            'doctor_name' => ['nullable', 'string', 'max:150'],
            'doctor_contact' => ['nullable', 'string', 'max:50'],
            'medication' => ['nullable', 'string'],
            'share_with_teacher' => ['nullable', 'boolean'],
            'share_with_canteen' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->conditions->meta(),
        ]);
    }

    public function studentIndex(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'condition_key' => ['nullable', Rule::in(array_keys(MedicalCondition::CONDITION_KEYS))],
            'severity' => ['nullable', Rule::in(array_keys(MedicalCondition::SEVERITIES))],
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->conditions->listStudentConditions($request->user()->tenant_id, $student, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function store(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->conditionValidationRules(true));

        try {
            $data = $this->conditions->createCondition($request->user()->tenant_id, $student, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Medical condition created successfully.',
            'data' => $data,
        ], 201);
    }

    public function show(Request $request, string $condition): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->conditions->showCondition($request->user()->tenant_id, $condition),
        ]);
    }

    public function update(Request $request, string $condition): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->conditionValidationRules());

        try {
            $data = $this->conditions->updateCondition($request->user()->tenant_id, $condition, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Medical condition updated successfully.',
            'data' => $data,
        ]);
    }

    public function destroy(Request $request, string $condition): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Medical condition deleted successfully.',
            'data' => $this->conditions->deleteCondition($request->user()->tenant_id, $condition),
        ]);
    }

    public function share(Request $request, string $condition): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'share_target_type' => ['required', Rule::in(array_keys(HealthConditionShare::TARGET_TYPES))],
            'shared_with_user_id' => ['nullable', 'uuid'],
            'shared_with_name' => ['nullable', 'string', 'max:150'],
            'shared_with_role' => ['nullable', 'string', 'max:100'],
            'permission_level' => ['nullable', Rule::in(array_keys(HealthConditionShare::PERMISSION_LEVELS))],
            'can_view_action_plan' => ['nullable', 'boolean'],
            'can_view_medication' => ['nullable', 'boolean'],
            'can_view_emergency' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
            'share_with_teacher' => ['nullable', 'boolean'],
            'share_with_canteen' => ['nullable', 'boolean'],
        ]);

        try {
            $data = $this->conditions->shareCondition($request->user()->tenant_id, $condition, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Medical condition shared successfully.',
            'data' => $data,
        ], 201);
    }

    public function shares(Request $request, string $condition): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->conditions->listShares($request->user()->tenant_id, $condition),
        ]);
    }

    public function shareRevoke(Request $request, string $share): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'revoke_reason' => ['nullable', 'string'],
            'reason' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->conditions->revokeShare($request->user()->tenant_id, $share, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Condition share revoked successfully.',
            'data' => $data,
        ]);
    }

    public function sharedWithMe(Request $request): JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to view shared medical conditions.', 403);
        }

        $validated = $request->validate([
            'condition_key' => ['nullable', Rule::in(array_keys(MedicalCondition::CONDITION_KEYS))],
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'student_id' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->conditions->sharedWithMe($request->user(), $validated),
        ]);
    }
}
