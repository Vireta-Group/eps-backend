<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\SecurityGate;
use App\Models\SecurityGateLog;
use App\Models\SecurityLateSlip;
use App\Models\SecurityStaffLocationAssignment;
use App\Models\SecurityStudentRelease;
use App\Services\Security\SecurityGateService;
use App\Services\Security\SecurityLateService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'Gate management: gate hardware/terminal setup, multiple gates, staff work locations, gate logs, student and staff entry/exit with late levels, attendance sync, offline sync, late slips, student release verification, dashboard, daily summary and late/early/unauthorized reports.', weight: 116)]
class SecurityGateController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected SecurityGateService $gates,
        protected SecurityLateService $late
    ) {
    }

    // ===== Meta =====

    public function meta(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to access security gates.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->meta(),
        ]);
    }

    // ===== Gate Settings =====

    public function settingsShow(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view gate settings.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->settings($request->user()->tenant_id),
        ]);
    }

    public function settingsUpdate(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to update gate settings.', 403);
        }

        $validated = $request->validate([
            'school_start_time' => ['sometimes', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'school_end_time' => ['sometimes', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'staff_start_time' => ['sometimes', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'staff_end_time' => ['sometimes', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'late_grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:240'],
            'very_late_minutes' => ['sometimes', 'integer', 'min:0', 'max:240'],
            'extremely_late_minutes' => ['sometimes', 'integer', 'min:0', 'max:480'],
            'staff_late_grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:240'],
            'staff_overtime_after_minutes' => ['sometimes', 'integer', 'min:0', 'max:480'],
            'early_departure_grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:240'],
            'working_hours_standard' => ['sometimes', 'numeric', 'min:0', 'max:24'],
            'auto_mark_attendance' => ['sometimes', 'boolean'],
            'parent_entry_notification' => ['sometimes', 'boolean'],
            'late_slip_required' => ['sometimes', 'boolean'],
            'late_parent_meeting_threshold' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'unauthorized_exit_alert' => ['sometimes', 'boolean'],
            'offline_sync_enabled' => ['sometimes', 'boolean'],
            'notification_channels' => ['sometimes', 'array'],
            'notification_channels.*' => ['string', Rule::in(['sms', 'email', 'push', 'whatsapp'])],
            'notes' => ['nullable', 'string'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->updateSettings($request->user()->tenant_id, $validated, $request->user()),
            'message' => 'Gate settings updated.',
        ]);
    }

    // ===== Gates =====

    public function gatesIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view gates.', 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'gate_type' => ['nullable', Rule::in(array_keys(SecurityGate::TYPES))],
            'status' => ['nullable', Rule::in(SecurityGate::STATUSES)],
            'is_default' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->listGates($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function gatesStore(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to create gates.', 403);
        }

        $validated = $request->validate($this->gateRules(false));

        try {
            $gate = $this->gates->createGate($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->gateData($gate),
            'message' => 'Gate created.',
        ], 201);
    }

    public function gatesShow(Request $request, SecurityGate $gate): JsonResponse
    {
        $this->ensureSecurityTenant($request, $gate->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view gates.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->gateData($gate),
        ]);
    }

    public function gatesUpdate(Request $request, SecurityGate $gate): JsonResponse
    {
        $this->ensureSecurityTenant($request, $gate->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to update gates.', 403);
        }

        $validated = $request->validate($this->gateRules(true));

        try {
            $gate = $this->gates->updateGate($request->user()->tenant_id, $gate, $validated);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->gateData($gate),
            'message' => 'Gate updated.',
        ]);
    }

    public function gatesDestroy(Request $request, SecurityGate $gate): JsonResponse
    {
        $this->ensureSecurityTenant($request, $gate->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to delete gates.', 403);
        }

        $this->gates->deleteGate($request->user()->tenant_id, $gate);

        return response()->json([
            'status' => 'success',
            'message' => 'Gate deleted.',
        ]);
    }

    public function gatesSetDefault(Request $request, SecurityGate $gate): JsonResponse
    {
        $this->ensureSecurityTenant($request, $gate->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to change the default gate.', 403);
        }

        $gate = $this->gates->setDefaultGate($request->user()->tenant_id, $gate);

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->gateData($gate),
            'message' => 'Default gate updated.',
        ]);
    }

    protected function gateRules(bool $updating): array
    {
        $presence = $updating ? ['sometimes', 'required'] : ['required'];

        return [
            'name' => [...$presence, 'string', 'max:150'],
            'code' => [...$presence, 'string', 'max:50'],
            'gate_type' => [...$presence, Rule::in(array_keys(SecurityGate::TYPES))],
            'location_type' => ['sometimes', Rule::in(array_keys(SecurityGate::LOCATION_TYPES))],
            'building_name' => ['nullable', 'string', 'max:150'],
            'campus_name' => ['nullable', 'string', 'max:150'],
            'supports_qr' => ['nullable', 'boolean'],
            'supports_rfid' => ['nullable', 'boolean'],
            'supports_fingerprint' => ['nullable', 'boolean'],
            'supports_manual' => ['nullable', 'boolean'],
            'has_ip_camera' => ['nullable', 'boolean'],
            'has_display_screen' => ['nullable', 'boolean'],
            'has_boom_barrier' => ['nullable', 'boolean'],
            'has_turnstile' => ['nullable', 'boolean'],
            'offline_mode_enabled' => ['nullable', 'boolean'],
            'device_identifier' => ['nullable', 'string', 'max:100'],
            'ip_camera_url' => ['nullable', 'string', 'max:500'],
            'status' => ['sometimes', Rule::in(SecurityGate::STATUSES)],
            'is_default' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ];
    }

    // ===== Staff Work Locations =====

    public function staffLocationsIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view staff work locations.', 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'staff_type' => ['nullable', Rule::in(['teacher', 'employee'])],
            'primary_gate_id' => ['nullable', 'uuid'],
            'is_active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->listStaffLocations($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function staffLocationsStore(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to assign staff locations.', 403);
        }

        $validated = $request->validate([
            'staff_type' => ['nullable', Rule::in(['teacher', 'employee'])],
            'staff_id' => ['nullable', 'string', 'max:100'],
            'staff_code' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'uuid'],
            'primary_gate_id' => ['nullable', 'uuid'],
            'work_location' => ['nullable', 'string', 'max:200'],
            'is_active' => ['nullable', 'boolean'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $assignment = $this->gates->createStaffLocation($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->assignmentData($assignment),
            'message' => 'Staff work location assigned.',
        ], 201);
    }

    public function staffLocationsUpdate(Request $request, SecurityStaffLocationAssignment $assignment): JsonResponse
    {
        $this->ensureSecurityTenant($request, $assignment->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to update staff work locations.', 403);
        }

        $validated = $request->validate([
            'staff_type' => ['sometimes', Rule::in(['teacher', 'employee'])],
            'staff_id' => ['nullable', 'string', 'max:100'],
            'staff_code' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'uuid'],
            'primary_gate_id' => ['nullable', 'uuid'],
            'work_location' => ['nullable', 'string', 'max:200'],
            'is_active' => ['nullable', 'boolean'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $assignment = $this->gates->updateStaffLocation($request->user()->tenant_id, $assignment, $validated);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->assignmentData($assignment),
            'message' => 'Staff work location updated.',
        ]);
    }

    public function staffLocationsDestroy(Request $request, SecurityStaffLocationAssignment $assignment): JsonResponse
    {
        $this->ensureSecurityTenant($request, $assignment->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to remove staff work locations.', 403);
        }

        $this->gates->deleteStaffLocation($assignment);

        return response()->json([
            'status' => 'success',
            'message' => 'Staff work location removed.',
        ]);
    }

    // ===== Lookup =====

    public function lookup(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to look up students or staff.', 403);
        }

        $validated = $request->validate([
            'person_type' => ['nullable', Rule::in(['student', 'staff'])],
            'code' => ['nullable', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:150'],
            'staff_type' => ['nullable', Rule::in(['teacher', 'employee'])],
        ]);

        try {
            $data = $this->gates->lookup($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    // ===== Gate Logs =====

    public function logsIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view gate logs.', 403);
        }

        $validated = $request->validate([
            'person_type' => ['nullable', Rule::in(['student', 'staff'])],
            'person_id' => ['nullable', 'uuid'],
            'student_id' => ['nullable', 'uuid'],
            'gate_id' => ['nullable', 'uuid'],
            'log_type' => ['nullable', Rule::in(['entry', 'exit'])],
            'status' => ['nullable', Rule::in(['normal', 'late', 'reentry', 'early_departure', 'unauthorized_exit', 'after_hours_exit'])],
            'method' => ['nullable', Rule::in(SecurityGateLog::METHODS)],
            'late_level' => ['nullable', Rule::in(SecurityGateLog::LATE_LEVELS)],
            'exit_type' => ['nullable', Rule::in(['normal', 'early_departure', 'unauthorized'])],
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->listLogs($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function logsShow(Request $request, SecurityGateLog $log): JsonResponse
    {
        $this->ensureSecurityTenant($request, $log->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view gate logs.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->gates->logData($log),
        ]);
    }

    // ===== Student Entry / Exit =====

    public function studentEntry(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to record student entry.', 403);
        }

        $validated = $request->validate($this->studentEntryRules());

        try {
            $result = $this->gates->recordStudentEntry($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Entry recorded.',
        ]);
    }

    public function studentExit(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to record student exit.', 403);
        }

        $validated = $request->validate($this->studentEntryRules() + [
            'left_by_bus' => ['nullable', 'boolean'],
            'picked_by_parent' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->gates->recordStudentExit($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Exit recorded.',
        ]);
    }

    protected function studentEntryRules(): array
    {
        return [
            'student_id' => ['nullable', 'string', 'max:100'],
            'student_code' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:100'],
            'gate_id' => ['nullable', 'uuid'],
            'method' => ['nullable', Rule::in(SecurityGateLog::METHODS)],
            'occurred_at' => ['nullable', 'date'],
            'gate_pass_id' => ['nullable', 'uuid'],
            'is_reentry' => ['nullable', 'boolean'],
            'offline_uuid' => ['nullable', 'string', 'max:64'],
            'reason' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ];
    }

    // ===== Staff Entry / Exit =====

    public function staffEntry(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to record staff entry.', 403);
        }

        $validated = $request->validate($this->staffEntryRules());

        try {
            $result = $this->gates->recordStaffEntry($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Staff entry recorded.',
        ]);
    }

    public function staffExit(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to record staff exit.', 403);
        }

        $validated = $request->validate($this->staffEntryRules() + [
            'gate_pass_id' => ['nullable', 'uuid'],
        ]);

        try {
            $result = $this->gates->recordStaffExit($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Staff exit recorded.',
        ]);
    }

    protected function staffEntryRules(): array
    {
        return [
            'staff_type' => ['nullable', Rule::in(['teacher', 'employee'])],
            'staff_id' => ['nullable', 'string', 'max:100'],
            'staff_code' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'uuid'],
            'gate_id' => ['nullable', 'uuid'],
            'method' => ['nullable', Rule::in(SecurityGateLog::METHODS)],
            'occurred_at' => ['nullable', 'date'],
            'academic_year_id' => ['nullable', 'uuid'],
            'offline_uuid' => ['nullable', 'string', 'max:64'],
            'reason' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ];
    }

    // ===== Offline Sync =====

    public function offlineSync(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to sync offline gate events.', 403);
        }

        $validated = $request->validate([
            'events' => ['required', 'array', 'min:1'],
            'events.*.offline_uuid' => ['required', 'string', 'max:64'],
            'events.*.event_type' => ['required', Rule::in(['student_entry', 'student_exit', 'staff_entry', 'staff_exit'])],
            'events.*.payload' => ['nullable', 'array'],
        ]);

        $result = $this->gates->syncOffline($request->user()->tenant_id, $validated['events'], $request->user());

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => sprintf('%d synced, %d duplicate, %d failed.', $result['synced'], $result['duplicate'], $result['failed']),
        ]);
    }

    // ===== Late Slips =====

    public function lateSlipsIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view late slips.', 403);
        }

        $validated = $request->validate([
            'student_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(SecurityLateSlip::STATUSES)],
            'late_level' => ['nullable', Rule::in(SecurityGateLog::LATE_LEVELS)],
            'gate_id' => ['nullable', 'uuid'],
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'month' => ['nullable', 'string', 'max:20'],
            'parent_meeting_required' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->late->listLateSlips($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function lateSlipsStore(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to issue late slips.', 403);
        }

        $validated = $request->validate([
            'student_id' => ['nullable', 'string', 'max:100'],
            'student_code' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:100'],
            'gate_log_id' => ['nullable', 'uuid'],
            'gate_id' => ['nullable', 'uuid'],
            'arrival_time' => ['nullable', 'date'],
            'late_level' => ['nullable', Rule::in(SecurityGateLog::LATE_LEVELS)],
            'reason' => ['nullable', 'string'],
            'gate_staff_signature' => ['nullable', 'string', 'max:150'],
            'parent_meeting_required' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->late->createLateSlip($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Late slip issued.',
        ], 201);
    }

    public function lateSlipsShow(Request $request, SecurityLateSlip $slip): JsonResponse
    {
        $this->ensureSecurityTenant($request, $slip->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view late slips.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->late->slipData($slip),
        ]);
    }

    public function lateSlipsConfirm(Request $request, SecurityLateSlip $slip): JsonResponse
    {
        $this->ensureSecurityTenant($request, $slip->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to confirm late slips.', 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->late->confirmLateSlip($slip, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Late slip confirmed.',
        ]);
    }

    public function lateSlipsPrint(Request $request, SecurityLateSlip $slip): JsonResponse
    {
        $this->ensureSecurityTenant($request, $slip->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to print late slips.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->late->printLateSlip($slip),
        ]);
    }

    // ===== Student Releases =====

    public function releasesIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view student release records.', 403);
        }

        $validated = $request->validate([
            'student_id' => ['nullable', 'uuid'],
            'gate_pass_id' => ['nullable', 'uuid'],
            'gate_id' => ['nullable', 'uuid'],
            'id_verified' => ['nullable', 'boolean'],
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->late->listReleases($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function releasesStore(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to verify student releases.', 403);
        }

        $validated = $request->validate([
            'student_id' => ['nullable', 'string', 'max:100'],
            'student_code' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:100'],
            'gate_log_id' => ['nullable', 'uuid'],
            'gate_pass_id' => ['nullable', 'uuid'],
            'gate_id' => ['nullable', 'uuid'],
            'released_at' => ['nullable', 'date'],
            'released_to_name' => ['required', 'string', 'max:150'],
            'relation' => ['required', 'string', 'max:80'],
            'id_type' => ['nullable', 'string', 'max:40'],
            'id_number' => ['nullable', 'string', 'max:80'],
            'id_verified' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string'],
            'parent_contact' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string'],
            'method' => ['nullable', Rule::in(SecurityGateLog::METHODS)],
        ]);

        try {
            $result = $this->late->createRelease($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Student release record created.',
        ], 201);
    }

    public function releasesShow(Request $request, SecurityStudentRelease $release): JsonResponse
    {
        $this->ensureSecurityTenant($request, $release->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view student release records.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->late->releaseData($release),
        ]);
    }

    // ===== Dashboard & Reports =====

    public function dashboard(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view the gate dashboard.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->late->dashboard($request->user()->tenant_id),
        ]);
    }

    public function dailySummary(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view the daily gate summary.', 403);
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->late->dailySummary($request->user()->tenant_id, $validated['date'] ?? null),
        ]);
    }

    public function lateReport(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view the late entry report.', 403);
        }

        $validated = $request->validate([
            'month' => ['nullable', 'string', 'max:20'],
            'type' => ['nullable', Rule::in(['all', 'student', 'staff'])],
            'student_id' => ['nullable', 'uuid'],
            'staff_id' => ['nullable', 'uuid'],
            'school_class_id' => ['nullable', 'uuid'],
            'school_section_id' => ['nullable', 'uuid'],
        ]);

        try {
            $data = $this->late->lateReport($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function earlyDepartureReport(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view the early departure report.', 403);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'person_type' => ['nullable', Rule::in(['student', 'staff'])],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->late->earlyDepartureReport($request->user()->tenant_id, $validated),
        ]);
    }

    public function unauthorizedExitReport(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view the unauthorized exit report.', 403);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'gate_id' => ['nullable', 'uuid'],
            'person_type' => ['nullable', Rule::in(['student', 'staff'])],
            'school_class_id' => ['nullable', 'uuid'],
            'school_section_id' => ['nullable', 'uuid'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->late->unauthorizedExitReport($request->user()->tenant_id, $validated),
        ]);
    }
}
