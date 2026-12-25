<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthRestBed;
use App\Models\HealthRestRecord;
use App\Models\HealthVisit;
use App\Services\Health\HealthRestRoomService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 1: Rest Room Management - medical room rest bed availability tracking (general/observation/recovery/isolation beds), assign resting patient from a visit or direct patient lookup, parent and class-teacher sickness notification, rest duration monitoring, active resting board and discharge recording.', weight: 118)]
class HealthRestRoomController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthRestRoomService $restRoom
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access rest room management.', 403);
        }

        return null;
    }

    protected function bedValidationRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'bed_number' => [$required, 'string', 'max:30'],
            'room_name' => ['nullable', 'string', 'max:100'],
            'bed_type' => ['nullable', Rule::in(array_keys(HealthRestBed::TYPES))],
            'status' => ['sometimes', Rule::in(array_keys(HealthRestBed::STATUSES))],
            'notes' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ];
    }

    // ===== Meta =====

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->restRoom->meta(),
        ]);
    }

    // ===== Beds =====

    public function bedsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(HealthRestBed::STATUSES))],
            'bed_type' => ['nullable', Rule::in(array_keys(HealthRestBed::TYPES))],
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->restRoom->listBeds($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function bedsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->bedValidationRules(true));

        try {
            $data = $this->restRoom->createBed($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Rest bed created.',
        ], 201);
    }

    public function bedsShow(Request $request, string $bed): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->restRoom->showBed($request->user()->tenant_id, $bed),
        ]);
    }

    public function bedsUpdate(Request $request, string $bed): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->bedValidationRules(false));

        try {
            $data = $this->restRoom->updateBed($request->user()->tenant_id, $bed, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Rest bed updated.',
        ]);
    }

    public function bedsDestroy(Request $request, string $bed): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->restRoom->deleteBed($request->user()->tenant_id, $bed);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Rest bed deleted.',
        ]);
    }

    // ===== Rest Records =====

    public function restRecordsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(HealthRestRecord::STATUSES))],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'bed_id' => ['nullable', 'uuid'],
            'visit_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->restRoom->listRestRecords($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function restRecordsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'bed_id' => ['nullable', 'uuid'],
            'visit_id' => ['nullable', 'uuid'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'patient_code' => ['nullable', 'string', 'max:50'],
            'patient_name' => ['nullable', 'string', 'max:150'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'section_name' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'string', 'max:100'],
            'expected_duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->restRoom->assignRest($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Patient assigned to rest bed.',
        ], 201);
    }

    public function restRecordsShow(Request $request, string $rest): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->restRoom->showRestRecord($request->user()->tenant_id, $rest),
        ]);
    }

    public function activeRest(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->restRoom->activeRest($request->user()->tenant_id),
        ]);
    }

    public function restDischarge(Request $request, string $rest): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'discharge_notes' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->restRoom->dischargeRest($request->user()->tenant_id, $rest, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Patient discharged from rest bed.',
        ]);
    }
}
