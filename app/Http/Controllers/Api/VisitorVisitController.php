<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\VisitorMeetingRoom;
use App\Models\VisitorSetting;
use App\Models\VisitorVerification;
use App\Models\VisitorVisit;
use App\Services\Security\VisitorVisitService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'Visitor visits: walk-in registration, pre-registration and quick-find/confirm, host notification and response/timeout, security decision, meeting room booking/availability, badge printing/customization/reprint/return, entry/exit, live visitor dashboard, overstay reminder/alert/extension workflow, historical reports/analytics/export and scheduled alerts.', weight: 116)]
class VisitorVisitController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected VisitorVisitService $visits
    ) {
    }

    // ===== Meeting Rooms =====

    public function meetingRoomsIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view meeting rooms.', 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'is_available' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 50);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->visits->listMeetingRooms($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function meetingRoomsStore(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to create meeting rooms.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'location' => ['nullable', 'string', 'max:200'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'is_available' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->visits->createMeetingRoom($request->user()->tenant_id, $validated, $request->user()),
            'message' => 'Meeting room created.',
        ], 201);
    }

    public function meetingRoomsUpdate(Request $request, string $room): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to update meeting rooms.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'location' => ['nullable', 'string', 'max:200'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'is_available' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->visits->updateMeetingRoom($request->user()->tenant_id, $room, $validated),
            'message' => 'Meeting room updated.',
        ]);
    }

    public function meetingRoomsDestroy(Request $request, string $room): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to delete meeting rooms.', 403);
        }

        try {
            $this->visits->deleteMeetingRoom($request->user()->tenant_id, $room);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Meeting room deleted.',
        ]);
    }

    public function meetingRoomsAvailability(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to check meeting room availability.', 403);
        }

        $validated = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after:from'],
            'exclude_visit_id' => ['nullable', 'uuid'],
        ]);

        try {
            $data = $this->visits->roomAvailability(
                $request->user()->tenant_id,
                $validated['from'],
                $validated['to'],
                $validated['exclude_visit_id'] ?? null
            );
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    // ===== Pre-registration & Quick Find =====

    public function preRegistrationsIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view pre-registrations.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(VisitorVisit::STATUSES)],
            'host_user_id' => ['nullable', 'uuid'],
            'host_type' => ['nullable', Rule::in(array_keys(VisitorVisit::HOST_TYPES))],
            'visitor_id' => ['nullable', 'uuid'],
            'purpose' => ['nullable', Rule::in(array_keys(VisitorVisit::PURPOSES))],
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
            'data' => $this->visits->listPreRegistrations($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function preRegistrationsStore(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to pre-register visitors.', 403);
        }

        $validated = $request->validate($this->visitBaseRules(true));

        try {
            $data = $this->visits->createPreRegistration($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }
        if (! empty($data['entry_denied'])) {
            return $this->securityError($data['message'] ?? 'Entry denied: visitor is blacklisted.', 422, ['data' => $data]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => $data['message'] ?? 'Visitor pre-registered.',
        ], 201);
    }

    public function quickFind(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to search pre-registrations.', 403);
        }

        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:150'],
            'search' => ['nullable', 'string', 'max:150'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'id_number' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'date'],
            'all_dates' => ['nullable', 'boolean'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->visits->quickFind($request->user()->tenant_id, $validated),
        ]);
    }

    public function confirmPreRegistration(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to confirm pre-registrations.', 403);
        }

        $validated = $request->validate([
            'entry_gate_id' => ['nullable', 'uuid'],
            'verification_result' => ['nullable', Rule::in(VisitorVerification::RESULTS)],
            'allowed_list_match' => ['nullable', 'boolean'],
            'id_number' => ['nullable', 'string', 'max:100'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'name_en' => ['nullable', 'string', 'max:150'],
            'items_brought' => ['nullable', 'array'],
            'items_brought.*' => ['string', 'max:150'],
            'vehicle_number' => ['nullable', 'string', 'max:60'],
            'waiting_area' => ['nullable', 'string', 'max:150'],
            'security_notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->visits->confirmPreRegistration($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }
        if (! empty($data['entry_denied'])) {
            return $this->securityError('Visitor is blacklisted. Entry denied and security alerted.', 422, ['data' => $data]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => $data['message'] ?? 'Pre-registration confirmed.',
        ]);
    }

    // ===== Walk-in Registration =====

    public function walkIn(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to register walk-in visitors.', 403);
        }

        $rules = array_merge($this->visitBaseRules(false), [
            'visitor_id' => ['nullable', 'uuid'],
            'verification_result' => ['nullable', Rule::in(VisitorVerification::RESULTS)],
            'id_valid' => ['nullable', 'boolean'],
            'allowed_list_match' => ['nullable', 'boolean'],
            'is_suspicious' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);
        $rules['expected_visit_at'] = ['nullable', 'date'];
        $validated = $request->validate($rules);

        try {
            $data = $this->visits->registerWalkIn($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }
        if (! empty($data['entry_denied'])) {
            return $this->securityError($data['message'] ?? 'Entry denied: visitor is blacklisted.', 422, ['data' => $data]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => $data['message'] ?? 'Visitor registered.',
        ], 201);
    }

    protected function visitBaseRules(bool $requireExpectedAt): array
    {
        $rules = [
            'visitor_id' => ['nullable', 'uuid'],
            'name_en' => ['required_without:visitor_id', 'nullable', 'string', 'max:150'],
            'name' => ['nullable', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:150'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'id_type' => ['nullable', Rule::in(array_keys(\App\Models\Visitor::ID_TYPES))],
            'id_number' => ['nullable', 'string', 'max:100'],
            'id_photo_url' => ['nullable', 'string', 'max:500'],
            'photo_url' => ['nullable', 'string', 'max:500'],
            'organization' => ['nullable', 'string', 'max:150'],
            'expected_visit_at' => [$requireExpectedAt ? 'required' : 'nullable', 'date'],
            'host_type' => ['required', Rule::in(array_keys(VisitorVisit::HOST_TYPES))],
            'host_id' => ['nullable', 'string', 'max:100'],
            'student_id' => ['nullable', 'string', 'max:100'],
            'teacher_id' => ['nullable', 'string', 'max:100'],
            'staff_id' => ['nullable', 'string', 'max:100'],
            'employee_id' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'uuid'],
            'department_id' => ['nullable', 'string', 'max:100'],
            'relation' => ['required', Rule::in(array_keys(VisitorVisit::RELATIONS))],
            'purpose' => ['required', Rule::in(array_keys(VisitorVisit::PURPOSES))],
            'custom_purpose' => ['nullable', 'required_if:purpose,custom', 'string', 'max:200'],
            'vehicle_number' => ['nullable', 'string', 'max:60'],
            'items_brought' => ['nullable', 'array'],
            'items_brought.*' => ['string', 'max:150'],
            'entry_gate_id' => ['nullable', 'uuid'],
            'meeting_room_id' => ['nullable', 'uuid'],
            'meeting_room_from' => ['nullable', 'date'],
            'meeting_room_to' => ['nullable', 'date'],
            'alternate_host_user_id' => ['nullable', 'uuid'],
            'waiting_area' => ['nullable', 'string', 'max:150'],
            'security_notes' => ['nullable', 'string'],
        ];

        return $rules;
    }

    // ===== Visits =====

    public function visitsIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view visitor visits.', 403);
        }

        $validated = $this->validateVisitFilters($request);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->visits->listVisits($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function visitsShow(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view visitor visits.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->visits->visitShow($request->user()->tenant_id, $visit),
        ]);
    }

    public function hostResponse(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to respond to visitor notifications.', 403);
        }

        $validated = $request->validate([
            'response' => ['required', Rule::in(['approved', 'denied', 'wait'])],
            'notes' => ['nullable', 'string'],
            'waiting_area' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->visits->hostResponse($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => $data['message'] ?? 'Host response recorded.',
        ]);
    }

    public function securityDecision(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to make security decisions.', 403);
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'denied', 'wait'])],
            'notes' => ['nullable', 'string'],
            'waiting_area' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->visits->securityDecision($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => $data['message'] ?? 'Security decision recorded.',
        ]);
    }

    public function entry(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to record visitor entry.', 403);
        }

        $validated = $request->validate([
            'entry_gate_id' => ['nullable', 'uuid'],
            'entry_time' => ['nullable', 'date'],
            'visit_duration_limit_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'security_notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->visits->markEntry($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }
        if (! empty($data['entry_denied'])) {
            return $this->securityError($data['message'] ?? 'Entry denied: visitor is blacklisted.', 422, ['data' => $data]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => $data['message'] ?? 'Visitor entry recorded.',
        ]);
    }

    public function exit(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to record visitor exit.', 403);
        }

        $validated = $request->validate([
            'exit_time' => ['nullable', 'date'],
            'security_notes' => ['nullable', 'string'],
            'badge_returned' => ['nullable', 'boolean'],
        ]);

        try {
            $data = $this->visits->markExit($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => $data['message'] ?? 'Visitor exit recorded.',
        ]);
    }

    public function bookRoom(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to book meeting rooms.', 403);
        }

        $validated = $request->validate([
            'meeting_room_id' => ['nullable', 'uuid'],
            'meeting_room_from' => ['nullable', 'date'],
            'meeting_room_to' => ['nullable', 'date'],
        ]);

        try {
            $data = $this->visits->bookRoom($request->user()->tenant_id, $visit, $validated);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Meeting room booking updated.',
        ]);
    }

    public function badgePrint(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to print visitor badges.', 403);
        }

        $validated = $request->validate([
            'printer_type' => ['nullable', Rule::in(VisitorSetting::PRINTER_TYPES)],
            'badge_size' => ['nullable', Rule::in(VisitorSetting::BADGE_SIZES)],
            'notes' => ['nullable', 'string'],
            'template' => ['nullable', 'array'],
        ]);

        try {
            $data = $this->visits->printBadge($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visitor badge printed.',
        ]);
    }

    public function badgeReturn(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to record badge returns.', 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->visits->returnBadge($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => $data['message'] ?? 'Badge return recorded.',
        ]);
    }

    public function extensionRequest(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to request visit extensions.', 403);
        }

        $validated = $request->validate([
            'minutes' => ['required', 'integer', 'min:1', 'max:720'],
            'reason' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->visits->requestExtension($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => $data['message'] ?? 'Extension request submitted.',
        ]);
    }

    public function extensionDecision(Request $request, string $visit): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to approve visit extensions.', 403);
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->visits->decideExtension($request->user()->tenant_id, $visit, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => $data['message'] ?? 'Extension decision recorded.',
        ]);
    }

    // ===== Dashboard & Reports =====

    public function dashboard(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view the visitor dashboard.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->visits->currentDashboard($request->user()->tenant_id),
        ]);
    }

    public function analyticsReport(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view visitor reports.', 403);
        }

        $validated = $this->validateVisitFilters($request);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->visits->analytics($request->user()->tenant_id, $validated),
        ]);
    }

    public function exportReport(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to export visitor reports.', 403);
        }

        $validated = $this->validateVisitFilters($request);
        unset($validated['per_page']);
        $format = $validated['format'] ?? 'excel';

        $data = $this->visits->exportVisits($request->user()->tenant_id, $validated);
        $data['format'] = $format;

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    protected function validateVisitFilters(Request $request): array
    {
        return $request->validate([
            'status' => ['nullable', Rule::in(VisitorVisit::STATUSES)],
            'visitor_id' => ['nullable', 'uuid'],
            'host_user_id' => ['nullable', 'uuid'],
            'host_type' => ['nullable', Rule::in(array_keys(VisitorVisit::HOST_TYPES))],
            'host_id' => ['nullable', 'string', 'max:100'],
            'purpose' => ['nullable', Rule::in(array_keys(VisitorVisit::PURPOSES))],
            'relation' => ['nullable', Rule::in(array_keys(VisitorVisit::RELATIONS))],
            'entry_gate_id' => ['nullable', 'uuid'],
            'meeting_room_id' => ['nullable', 'uuid'],
            'badge_returned' => ['nullable', 'boolean'],
            'is_preregistered' => ['nullable', 'boolean'],
            'is_overstay' => ['nullable', 'boolean'],
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'format' => ['nullable', Rule::in(['excel', 'csv', 'pdf'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }
}
