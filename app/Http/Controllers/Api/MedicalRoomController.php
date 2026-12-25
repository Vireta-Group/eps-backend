<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthDiagnosis;
use App\Models\HealthTreatment;
use App\Models\HealthVisit;
use App\Models\HealthVisitQueue;
use App\Services\Health\MedicalRoomService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 1: Medical Room Management - patient visit registration with auto-filled health snapshot and allergy alerts, real-time visit queue with tokens and estimated wait time, visit history with frequent visitor pattern detection, diagnosis & treatment recording (injection permission guard), rest room bed management with parent/class-teacher notification and discharge.', weight: 117)]
class MedicalRoomController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected MedicalRoomService $room
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access medical room management.', 403);
        }

        return null;
    }

    protected function visitValidationRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'patient_type' => [$required, Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'patient_code' => ['nullable', 'string', 'max:50'],
            'visit_type' => [$required, Rule::in(array_keys(HealthVisit::VISIT_TYPES))],
            'visit_date' => ['nullable', 'date'],
            'visit_time' => ['nullable', 'string', 'max:8'],
            'referred_by' => ['nullable', 'uuid'],
            'referred_by_name' => ['nullable', 'string', 'max:150'],
            'chief_complaint' => [$required, 'string'],
            'symptom_duration' => ['nullable', 'string', 'max:100'],
            'temperature' => ['nullable', 'numeric', 'min:30', 'max:115'],
            'temperature_unit' => ['nullable', Rule::in(array_keys(HealthVisit::TEMPERATURE_UNITS))],
            'bp_systolic' => ['nullable', 'integer', 'min:40', 'max:300'],
            'bp_diastolic' => ['nullable', 'integer', 'min:20', 'max:200'],
            'pulse_rate' => ['nullable', 'integer', 'min:20', 'max:250'],
            'respiratory_rate' => ['nullable', 'integer', 'min:5', 'max:80'],
            'oxygen_saturation' => ['nullable', 'numeric', 'min:50', 'max:100'],
            'blood_glucose' => ['nullable', 'numeric', 'min:20', 'max:800'],
            'weight_kg' => ['nullable', 'numeric', 'min:1', 'max:300'],
            'height_cm' => ['nullable', 'numeric', 'min:30', 'max:250'],
            'attended_by' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string'],
            'add_to_queue' => ['nullable', 'boolean'],
            'priority' => ['nullable', Rule::in(array_keys(HealthVisitQueue::PRIORITIES))],
        ];
    }

    // ===== Meta & Lookup =====

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->room->meta(),
        ]);
    }

    public function lookup(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'q' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->room->lookupPatients($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    // ===== Visits =====

    public function visitsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'visit_type' => ['nullable', Rule::in(array_keys(HealthVisit::VISIT_TYPES))],
            'status' => ['nullable', Rule::in(array_keys(HealthVisit::STATUSES))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'diagnosis' => ['nullable', 'string', 'max:150'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->room->listVisits($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function visitsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->visitValidationRules(true));

        try {
            $data = $this->room->createVisit($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Patient visit registered.',
        ], 201);
    }

    public function visitsShow(Request $request, string $visit): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->room->showVisit($request->user()->tenant_id, $visit),
        ]);
    }

    public function visitsUpdate(Request $request, string $visit): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->visitValidationRules(false));

        try {
            $data = $this->room->updateVisit($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visit updated.',
        ]);
    }

    public function visitsStatus(Request $request, string $visit): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(HealthVisit::STATUSES))],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->room->updateVisitStatus($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visit status updated.',
        ]);
    }

    public function patientHistory(Request $request, string $patientType, string $patient): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        if (! array_key_exists($patientType, HealthVisit::PATIENT_TYPES)) {
            return $this->healthError('Invalid patient type.', 422);
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'visit_type' => ['nullable', Rule::in(array_keys(HealthVisit::VISIT_TYPES))],
            'status' => ['nullable', Rule::in(array_keys(HealthVisit::STATUSES))],
            'diagnosis' => ['nullable', 'string', 'max:150'],
            'order' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        try {
            $data = $this->room->patientHistory($request->user()->tenant_id, $patientType, $patient, $validated, $perPage);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    // ===== Visit Queue =====

    public function queueIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(array_keys(HealthVisitQueue::STATUSES))],
            'priority' => ['nullable', Rule::in(array_keys(HealthVisitQueue::PRIORITIES))],
            'avg_minutes' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->room->listQueue($request->user()->tenant_id, $validated),
        ]);
    }

    public function queueStore(Request $request, string $visit): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'queue_date' => ['nullable', 'date'],
            'priority' => ['nullable', Rule::in(array_keys(HealthVisitQueue::PRIORITIES))],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->room->enqueueVisit($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visit added to queue.',
        ], 201);
    }

    public function queueCall(Request $request, string $queue): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->room->callQueue($request->user()->tenant_id, $queue, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Token called.',
        ]);
    }

    public function queueStart(Request $request, string $queue): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->room->startQueue($request->user()->tenant_id, $queue, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visit started.',
        ]);
    }

    public function queueComplete(Request $request, string $queue): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->room->completeQueue($request->user()->tenant_id, $queue, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Queue token completed.',
        ]);
    }

    public function queueCancel(Request $request, string $queue): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->room->cancelQueue($request->user()->tenant_id, $queue, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Queue token cancelled.',
        ]);
    }

    // ===== Diagnosis =====

    public function diagnosisShow(Request $request, string $visit): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->room->getDiagnosis($request->user()->tenant_id, $visit),
        ]);
    }

    public function diagnosisSave(Request $request, string $visit): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'primary_diagnosis' => ['required', 'string', 'max:255'],
            'icd_code' => ['nullable', 'string', 'max:20'],
            'secondary_diagnosis' => ['nullable', 'string'],
            'category' => ['required', Rule::in(array_keys(HealthDiagnosis::CATEGORIES))],
            'severity' => ['nullable', Rule::in(array_keys(HealthDiagnosis::SEVERITIES))],
            'clinical_notes' => ['nullable', 'string'],
            'differential_diagnosis' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->room->saveDiagnosis($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Diagnosis saved.',
        ]);
    }

    // ===== Treatment =====

    public function treatmentShow(Request $request, string $visit): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->room->getTreatment($request->user()->tenant_id, $visit),
        ]);
    }

    public function treatmentSave(Request $request, string $visit): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'treatment_plan' => ['nullable', 'string'],
            'treatment_type' => ['required', Rule::in(array_keys(HealthTreatment::TYPES))],
            'procedure_type' => ['nullable', Rule::in(array_keys(HealthTreatment::PROCEDURES))],
            'procedure_name' => ['nullable', 'string', 'max:200'],
            'treatment_notes' => ['nullable', 'string'],
            'response_to_treatment' => ['nullable', 'string'],
            'follow_up_required' => ['nullable', 'boolean'],
            'follow_up_date' => ['nullable', 'date'],
            'rest_duration_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
        ]);

        try {
            $data = $this->room->saveTreatment($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Treatment saved.',
        ]);
    }
}
