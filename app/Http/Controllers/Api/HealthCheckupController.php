<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthCheckup;
use App\Models\HealthCheckupSchedule;
use App\Services\Health\HealthCheckupService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 2: Health Checkup Management - annual/general/eye/dental/hearing/nutritional/mental health checkup schedules by class, section, or selected students with record generation, checkup records with findings and recommendations, consent capture, done/pending/absent/deferred status with reason, parent notification, and checkup summary reports.', weight: 125)]
class HealthCheckupController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthCheckupService $checkups
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access health checkup management.', 403);
        }

        return null;
    }

    protected function scheduleValidationRules(bool $creating = false): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'title' => ['nullable', 'string', 'max:200'],
            'checkup_type' => [$required, Rule::in(array_keys(HealthCheckupSchedule::CHECKUP_TYPES))],
            'schedule_date' => [$required, 'date'],
            'end_date' => $creating ? ['nullable', 'date', 'after_or_equal:schedule_date'] : ['nullable', 'date'],
            'school_class_id' => ['nullable', 'uuid'],
            'school_section_id' => ['nullable', 'uuid'],
            'target_scope' => ['nullable', Rule::in(array_keys(HealthCheckupSchedule::TARGET_SCOPES))],
            'target_student_ids' => ['nullable', 'array'],
            'target_student_ids.*' => ['uuid'],
            'examiner_name' => ['nullable', 'string', 'max:150'],
            'examiner_id' => ['nullable', 'uuid'],
            'venue' => ['nullable', 'string', 'max:200'],
            'consent_required' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in(array_keys(HealthCheckupSchedule::STATUSES))],
            'instructions' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ];
    }

    protected function checkupValidationRules(bool $creating = false): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'student_id' => [$required, 'string', 'max:64'],
            'schedule_id' => ['nullable', 'uuid'],
            'checkup_date' => [$required, 'date'],
            'checkup_type' => [$required, Rule::in(array_keys(HealthCheckupSchedule::CHECKUP_TYPES))],
            'doctor_name' => ['nullable', 'string', 'max:150'],
            'examiner_name' => ['nullable', 'string', 'max:150'],
            'examiner_id' => ['nullable', 'uuid'],
            'findings' => ['nullable', 'string'],
            'findings_level' => ['nullable', Rule::in(array_keys(HealthCheckupService::FINDINGS_LEVELS))],
            'recommendations' => ['nullable', 'string'],
            'follow_up_date' => ['nullable', 'date'],
            'referral_required' => ['nullable', 'boolean'],
            'report_url' => ['nullable', 'string'],
            'status' => ['nullable', Rule::in(array_keys(HealthCheckupService::RECORD_STATUSES))],
            'status_reason' => ['nullable', 'string'],
            'consent_required' => ['nullable', 'boolean'],
            'consent_given' => ['nullable', 'boolean'],
            'consent_by' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string'],
        ];
    }

    protected function summaryFilters(Request $request): array
    {
        $allowed = [
            'checkup_type', 'schedule_id', 'date_from', 'date_to', 'status',
            'class_id', 'section_id', 'gender', 'search', 'student_id',
        ];
        $validated = $request->validate([
            'checkup_type' => ['nullable', Rule::in(array_keys(HealthCheckupSchedule::CHECKUP_TYPES))],
            'schedule_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(array_keys(HealthCheckupService::RECORD_STATUSES))],
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'search' => ['nullable', 'string', 'max:150'],
            'student_id' => ['nullable', 'string', 'max:64'],
        ]);

        return array_intersect_key($validated, array_flip($allowed));
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->checkups->meta(),
        ]);
    }

    // ===== Schedules =====

    public function schedulesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'checkup_type' => ['nullable', Rule::in(array_keys(HealthCheckupSchedule::CHECKUP_TYPES))],
            'status' => ['nullable', Rule::in(array_keys(HealthCheckupSchedule::STATUSES))],
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->checkups->listSchedules($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function scheduleStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->scheduleValidationRules(true));

        try {
            $data = $this->checkups->createSchedule($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checkup schedule created successfully.',
            'data' => $data,
        ], 201);
    }

    public function scheduleShow(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->checkups->showSchedule($request->user()->tenant_id, $schedule),
        ]);
    }

    public function scheduleUpdate(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->scheduleValidationRules());

        try {
            $data = $this->checkups->updateSchedule($request->user()->tenant_id, $schedule, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checkup schedule updated successfully.',
            'data' => $data,
        ]);
    }

    public function scheduleDestroy(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->checkups->deleteSchedule($request->user()->tenant_id, $schedule);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checkup schedule deleted successfully.',
            'data' => $data,
        ]);
    }

    public function scheduleGenerate(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'checkup_date' => ['nullable', 'date'],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['uuid'],
        ]);

        try {
            $data = $this->checkups->generateScheduleRecords($request->user()->tenant_id, $schedule, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checkup records generated successfully.',
            'data' => $data,
        ]);
    }

    // ===== Checkups =====

    public function checkupsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'student_id' => ['nullable', 'string', 'max:64'],
            'schedule_id' => ['nullable', 'uuid'],
            'checkup_type' => ['nullable', Rule::in(array_keys(HealthCheckupSchedule::CHECKUP_TYPES))],
            'status' => ['nullable', Rule::in(array_keys(HealthCheckupService::RECORD_STATUSES))],
            'findings_level' => ['nullable', Rule::in(array_keys(HealthCheckupService::FINDINGS_LEVELS))],
            'referral_required' => ['nullable', 'boolean'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        try {
            $data = $this->checkups->listCheckups($request->user()->tenant_id, $validated, $perPage);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function checkupStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->checkupValidationRules(true));

        try {
            $data = $this->checkups->createCheckup($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checkup record created successfully.',
            'data' => $data,
        ], 201);
    }

    public function checkupShow(Request $request, string $checkup): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->checkups->showCheckup($request->user()->tenant_id, $checkup),
        ]);
    }

    public function checkupUpdate(Request $request, string $checkup): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->checkupValidationRules());

        try {
            $data = $this->checkups->updateCheckup($request->user()->tenant_id, $checkup, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checkup record updated successfully.',
            'data' => $data,
        ]);
    }

    public function checkupDestroy(Request $request, string $checkup): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checkup record deleted successfully.',
            'data' => $this->checkups->deleteCheckup($request->user()->tenant_id, $checkup),
        ]);
    }

    public function checkupStatus(Request $request, string $checkup): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(HealthCheckupService::RECORD_STATUSES))],
            'status_reason' => ['nullable', 'required_if:status,absent,deferred', 'string'],
            'checkup_date' => ['nullable', 'date'],
            'findings' => ['nullable', 'string'],
            'findings_level' => ['nullable', Rule::in(array_keys(HealthCheckupService::FINDINGS_LEVELS))],
            'recommendations' => ['nullable', 'string'],
            'follow_up_date' => ['nullable', 'date'],
            'referral_required' => ['nullable', 'boolean'],
            'report_url' => ['nullable', 'string'],
            'consent_given' => ['nullable', 'boolean'],
            'consent_by' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->checkups->updateStatus($request->user()->tenant_id, $checkup, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checkup status updated successfully.',
            'data' => $data,
        ]);
    }

    public function notifyParent(Request $request, string $checkup): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->checkups->notifyParent($request->user()->tenant_id, $checkup, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Parent notified about checkup findings.',
            'data' => $data,
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->checkups->summary($request->user()->tenant_id, $this->summaryFilters($request)),
        ]);
    }
}
