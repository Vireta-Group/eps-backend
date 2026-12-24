<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventVolunteer;
use App\Models\EventVolunteerApplication;
use App\Models\EventVolunteerAssignment;
use App\Models\EventVolunteerAttendance;
use App\Models\EventVolunteerBriefing;
use App\Models\EventVolunteerCertificate;
use App\Models\EventVolunteerRating;
use App\Models\EventVolunteerRecruitment;
use App\Models\EventVolunteerRole;
use App\Models\EventVolunteerShift;
use App\Models\EventVolunteerShiftSwapRequest;
use App\Models\User;
use App\Services\Event\EventVolunteerService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event volunteer management: recruitment notice with public apply link/QR, applications with availability/preferred role/experience, selection/rejection/waitlist, volunteer profiles with past events/hours/ratings/badges, roles with gap coverage, assignments with accept/decline/replace/auto next candidate, shifts calendar/coverage, shift swap requests, attendance check-in/out with QR/manual/GPS and real-time dashboard, ratings, briefing sessions and certificates with online verification.', weight: 115)]
class EventVolunteerController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventVolunteerService $volunteers
    ) {
    }

    private function ensureApplication(Event $event, EventVolunteerApplication $application): void
    {
        if ($application->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureRole(Event $event, EventVolunteerRole $role): void
    {
        if ($role->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureAssignment(Event $event, EventVolunteerAssignment $assignment): void
    {
        if ($assignment->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureShift(Event $event, EventVolunteerShift $shift): void
    {
        if ($shift->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureSwap(Event $event, EventVolunteerShiftSwapRequest $swap): void
    {
        if ($swap->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureAttendance(Event $event, EventVolunteerAttendance $attendance): void
    {
        if ($attendance->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureRating(Event $event, EventVolunteerRating $rating): void
    {
        if ($rating->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureBriefing(Event $event, EventVolunteerBriefing $briefing): void
    {
        if ($briefing->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureCertificate(Event $event, EventVolunteerCertificate $certificate): void
    {
        if ($certificate->event_id !== $event->id) {
            abort(404);
        }
    }

    // ===== Tenant Volunteer Directory =====

    public function volunteersIndex(Request $request): JsonResponse
    {
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteers.', 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'badge' => ['nullable', Rule::in(['first_timer', 'regular', 'super'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->listVolunteers($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function volunteerShow(Request $request, string $volunteer): JsonResponse
    {
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer profiles.', 403);
        }

        $model = $this->volunteers->findVolunteer($request->user()->tenant_id, $volunteer);

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->volunteerPayload($model, true),
        ]);
    }

    // ===== Recruitment =====

    public function recruitmentShow(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer recruitment.', 403);
        }

        $recruitment = $this->volunteers->recruitmentFor($event, $request->user());

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->recruitmentPayload($recruitment),
        ]);
    }

    public function recruitmentSave(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update volunteer recruitment.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EventVolunteerRecruitment::STATUSES)],
            'notice_title' => ['nullable', 'string', 'max:200'],
            'notice_body' => ['nullable', 'string', 'max:5000'],
            'application_deadline' => ['nullable', 'date'],
            'max_volunteers' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        $recruitment = $this->volunteers->saveRecruitment($event, $validated, $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Volunteer recruitment saved.',
            'data' => $this->volunteers->recruitmentPayload($recruitment),
        ]);
    }

    public function recruitmentShare(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to share volunteer recruitment.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->sharePayload($event),
        ]);
    }

    public function recruitmentNotice(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to send volunteer recruitment notices.', 403);
        }

        $validated = $request->validate([
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['string', Rule::in(['email', 'sms', 'push'])],
            'audience' => ['nullable', Rule::in(['all', 'students', 'staff'])],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['uuid'],
            'notice_title' => ['nullable', 'string', 'max:200'],
            'notice_body' => ['nullable', 'string', 'max:5000'],
        ]);

        try {
            $result = $this->volunteers->sendRecruitmentNotice($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    // ===== Applications =====

    public function applicationsIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer applications.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EventVolunteerApplication::STATUSES)],
            'preferred_role' => ['nullable', Rule::in(array_keys(EventVolunteerApplication::PREFERRED_ROLES))],
            'availability' => ['nullable', Rule::in(array_keys(EventVolunteerApplication::AVAILABILITIES))],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->listApplications($event, $validated, $perPage),
        ]);
    }

    public function applicationStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to add volunteer applications.', 403);
        }

        $validated = $request->validate([
            'user_id' => ['nullable', 'uuid'],
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'photo_url' => ['nullable', 'string', 'max:500'],
            'availability' => ['nullable', Rule::in(array_keys(EventVolunteerApplication::AVAILABILITIES))],
            'preferred_role' => ['nullable', Rule::in(array_keys(EventVolunteerApplication::PREFERRED_ROLES))],
            'previous_experience' => ['nullable', 'string', 'max:2000'],
            'special_skills' => ['nullable', 'string', 'max:2000'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'tshirt_size' => ['nullable', 'string', 'max:20'],
        ]);

        $actor = $request->user();
        if (! empty($validated['user_id'])) {
            $target = User::where('tenant_id', $event->tenant_id)->find($validated['user_id']);
            if (! $target) {
                return $this->eventError('Selected user not found in this school.', 422, [
                    'errors' => ['user_id' => ['Selected user not found in this school.']],
                ]);
            }
            $actor = $target;
        }
        unset($validated['user_id']);

        try {
            $result = $this->volunteers->apply($event, $validated, $actor, false);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['application'],
        ], 201);
    }

    public function applicationShow(Request $request, Event $event, EventVolunteerApplication $application): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureApplication($event, $application);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer applications.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->showApplication($application),
        ]);
    }

    public function applicationReview(Request $request, Event $event, EventVolunteerApplication $application): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureApplication($event, $application);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to review volunteer applications.', 403);
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['select', 'reject', 'waitlist'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $result = $this->volunteers->reviewApplication($application, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function applicationWithdraw(Request $request, Event $event, EventVolunteerApplication $application): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureApplication($event, $application);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to withdraw volunteer applications.', 403);
        }

        try {
            $result = $this->volunteers->withdrawApplication($application);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    // ===== Volunteer Roles =====

    public function rolesIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer roles.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'roles' => $this->volunteers->listRoles($event),
            ],
        ]);
    }

    public function roleStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create volunteer roles.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'responsibilities' => ['nullable', 'string', 'max:3000'],
            'required_skills' => ['nullable', 'string', 'max:2000'],
            'number_needed' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'shift' => ['nullable', 'string', 'max:100'],
            'location' => ['nullable', 'string', 'max:150'],
            'supervisor_id' => ['nullable', 'uuid'],
            'supervisor_name' => ['nullable', 'string', 'max:150'],
            'dress_code' => ['nullable', 'string', 'max:200'],
            'special_instructions' => ['nullable', 'string', 'max:3000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        try {
            $role = $this->volunteers->createRole($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Volunteer role created.',
            'data' => $this->volunteers->rolePayload($role),
        ], 201);
    }

    public function roleShow(Request $request, Event $event, EventVolunteerRole $role): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureRole($event, $role);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer roles.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->rolePayload($role),
        ]);
    }

    public function roleUpdate(Request $request, Event $event, EventVolunteerRole $role): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureRole($event, $role);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update volunteer roles.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'responsibilities' => ['nullable', 'string', 'max:3000'],
            'required_skills' => ['nullable', 'string', 'max:2000'],
            'number_needed' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'shift' => ['nullable', 'string', 'max:100'],
            'location' => ['nullable', 'string', 'max:150'],
            'supervisor_id' => ['nullable', 'uuid'],
            'supervisor_name' => ['nullable', 'string', 'max:150'],
            'dress_code' => ['nullable', 'string', 'max:200'],
            'special_instructions' => ['nullable', 'string', 'max:3000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        try {
            $role = $this->volunteers->updateRole($role, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Volunteer role updated.',
            'data' => $this->volunteers->rolePayload($role),
        ]);
    }

    public function roleDelete(Request $request, Event $event, EventVolunteerRole $role): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureRole($event, $role);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete volunteer roles.', 403);
        }

        try {
            $this->volunteers->deleteRole($role);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Volunteer role deleted.',
        ]);
    }

    // ===== Assignments =====

    public function assignmentsIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer assignments.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EventVolunteerAssignment::STATUSES)],
            'role_id' => ['nullable', 'uuid'],
            'shift_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->listAssignments($event, $validated, $perPage),
        ]);
    }

    public function assignmentStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to assign volunteers.', 403);
        }

        $validated = $request->validate([
            'role_id' => ['required', 'uuid'],
            'volunteer_id' => ['required', 'uuid'],
            'application_id' => ['nullable', 'uuid'],
            'shift_id' => ['nullable', 'uuid'],
            'reporting_time' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->volunteers->createAssignment($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['assignment'],
        ], 201);
    }

    public function assignmentShow(Request $request, Event $event, EventVolunteerAssignment $assignment): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureAssignment($event, $assignment);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer assignments.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->assignmentPayload($assignment),
        ]);
    }

    public function assignmentAccept(Request $request, Event $event, EventVolunteerAssignment $assignment): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureAssignment($event, $assignment);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update volunteer assignments.', 403);
        }

        try {
            $result = $this->volunteers->acceptAssignment($assignment);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['assignment'],
        ]);
    }

    public function assignmentDecline(Request $request, Event $event, EventVolunteerAssignment $assignment): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureAssignment($event, $assignment);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update volunteer assignments.', 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'decline_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $this->volunteers->declineAssignment($assignment, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function assignmentUpdate(Request $request, Event $event, EventVolunteerAssignment $assignment): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureAssignment($event, $assignment);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update volunteer assignments.', 403);
        }

        $validated = $request->validate([
            'role_id' => ['nullable', 'uuid'],
            'shift_id' => ['nullable', 'uuid'],
            'reporting_time' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->volunteers->updateAssignment($assignment, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['assignment'],
        ]);
    }

    public function assignmentReplace(Request $request, Event $event, EventVolunteerAssignment $assignment): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureAssignment($event, $assignment);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to replace volunteer assignments.', 403);
        }

        $validated = $request->validate([
            'volunteer_id' => ['nullable', 'required_without:application_id', 'uuid'],
            'application_id' => ['nullable', 'required_without:volunteer_id', 'uuid'],
            'reporting_time' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->volunteers->replaceAssignment($assignment, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function assignmentAssignNext(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to assign volunteers.', 403);
        }

        $validated = $request->validate([
            'role_id' => ['required', 'uuid'],
            'count' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        try {
            $result = $this->volunteers->assignNext($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    // ===== Shifts =====

    public function shiftsIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer shifts.', 403);
        }

        $validated = $request->validate([
            'role_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'shifts' => $this->volunteers->listShifts($event, $validated),
            ],
        ]);
    }

    public function shiftStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create volunteer shifts.', 403);
        }

        $validated = $request->validate([
            'role_id' => ['nullable', 'uuid'],
            'title' => ['required', 'string', 'max:150'],
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after:start_at'],
            'location' => ['nullable', 'string', 'max:150'],
            'required_count' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $shift = $this->volunteers->createShift($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Volunteer shift created.',
            'data' => $this->volunteers->shiftPayload($shift),
        ], 201);
    }

    public function shiftCalendar(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer shift calendar.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->shiftsCalendar($event),
        ]);
    }

    public function shiftCoverage(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer shift coverage.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->shiftsCoverage($event),
        ]);
    }

    public function shiftUpdate(Request $request, Event $event, EventVolunteerShift $shift): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureShift($event, $shift);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update volunteer shifts.', 403);
        }

        $validated = $request->validate([
            'role_id' => ['nullable', 'uuid'],
            'title' => ['sometimes', 'string', 'max:150'],
            'start_at' => ['sometimes', 'date'],
            'end_at' => ['sometimes', 'date'],
            'location' => ['nullable', 'string', 'max:150'],
            'required_count' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $shift = $this->volunteers->updateShift($shift, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Volunteer shift updated.',
            'data' => $this->volunteers->shiftPayload($shift),
        ]);
    }

    public function shiftDelete(Request $request, Event $event, EventVolunteerShift $shift): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureShift($event, $shift);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete volunteer shifts.', 403);
        }

        try {
            $this->volunteers->deleteShift($shift);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Volunteer shift deleted.',
        ]);
    }

    // ===== Shift Swap Requests =====

    public function swapsIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view shift swap requests.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EventVolunteerShiftSwapRequest::STATUSES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->listSwapRequests($event, $validated, $perPage),
        ]);
    }

    public function swapStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create shift swap requests.', 403);
        }

        $validated = $request->validate([
            'requester_assignment_id' => ['required', 'uuid'],
            'target_assignment_id' => ['nullable', 'uuid'],
            'shift_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->volunteers->createSwapRequest($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['swap_request'],
        ], 201);
    }

    public function swapReview(Request $request, Event $event, EventVolunteerShiftSwapRequest $swapRequest): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureSwap($event, $swapRequest);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to review shift swap requests.', 403);
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'response_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->volunteers->reviewSwapRequest($swapRequest, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function swapCancel(Request $request, Event $event, EventVolunteerShiftSwapRequest $swapRequest): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureSwap($event, $swapRequest);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to cancel shift swap requests.', 403);
        }

        try {
            $result = $this->volunteers->cancelSwapRequest($swapRequest);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['swap_request'],
        ]);
    }

    // ===== Attendance =====

    public function attendanceDashboard(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer attendance.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->attendanceDashboard($event),
        ]);
    }

    public function attendanceCheckIn(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to check in volunteers.', 403);
        }

        $validated = $request->validate([
            'volunteer_id' => ['nullable', 'uuid'],
            'qr_code' => ['nullable', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:255'],
            'assignment_id' => ['nullable', 'uuid'],
            'shift_id' => ['nullable', 'uuid'],
            'check_in_method' => ['nullable', Rule::in(EventVolunteerAttendance::METHODS)],
            'check_in_latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'check_in_longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'check_in_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->volunteers->checkIn($event, $validated, $request->user(), $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['attendance'],
        ], 201);
    }

    public function attendanceCheckOut(Request $request, Event $event, EventVolunteerAttendance $attendance): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureAttendance($event, $attendance);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to check out volunteers.', 403);
        }

        $validated = $request->validate([
            'check_out_method' => ['nullable', Rule::in(EventVolunteerAttendance::METHODS)],
            'check_out_latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'check_out_longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'check_out_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->volunteers->checkOut($attendance, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['attendance'],
        ]);
    }

    public function attendanceReport(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer attendance reports.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->attendanceReport($event),
        ]);
    }

    // ===== Ratings =====

    public function ratingsIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer ratings.', 403);
        }

        $validated = $request->validate([
            'volunteer_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->listRatings($event, $validated, $perPage),
        ]);
    }

    public function ratingStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to rate volunteers.', 403);
        }

        $validated = $request->validate([
            'volunteer_id' => ['required', 'uuid'],
            'assignment_id' => ['nullable', 'uuid'],
            'punctuality' => ['required', 'integer', 'min:1', 'max:5'],
            'task_completion' => ['required', 'integer', 'min:1', 'max:5'],
            'teamwork' => ['required', 'integer', 'min:1', 'max:5'],
            'initiative' => ['required', 'integer', 'min:1', 'max:5'],
            'overall' => ['nullable', 'numeric', 'min:1', 'max:5'],
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $result = $this->volunteers->storeRating($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ], 201);
    }

    public function ratingUpdate(Request $request, Event $event, EventVolunteerRating $rating): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureRating($event, $rating);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update volunteer ratings.', 403);
        }

        $validated = $request->validate([
            'punctuality' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'task_completion' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'teamwork' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'initiative' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'overall' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $result = $this->volunteers->updateRating($rating, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['rating'],
        ]);
    }

    // ===== Briefings =====

    public function briefingsIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer briefings.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'briefings' => $this->volunteers->listBriefings($event),
            ],
        ]);
    }

    public function briefingStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create volunteer briefings.', 403);
        }

        $validated = $request->validate([
            'role_id' => ['nullable', 'uuid'],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'scheduled_at' => ['required', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'location' => ['nullable', 'string', 'max:200'],
            'meeting_link' => ['nullable', 'url', 'max:500'],
        ]);

        try {
            $briefing = $this->volunteers->createBriefing($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Briefing session created.',
            'data' => $this->volunteers->briefingPayload($briefing),
        ], 201);
    }

    public function briefingUpdate(Request $request, Event $event, EventVolunteerBriefing $briefing): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureBriefing($event, $briefing);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update volunteer briefings.', 403);
        }

        $validated = $request->validate([
            'role_id' => ['nullable', 'uuid'],
            'title' => ['sometimes', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'scheduled_at' => ['sometimes', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'location' => ['nullable', 'string', 'max:200'],
            'meeting_link' => ['nullable', 'url', 'max:500'],
        ]);

        try {
            $briefing = $this->volunteers->updateBriefing($briefing, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Briefing session updated.',
            'data' => $this->volunteers->briefingPayload($briefing),
        ]);
    }

    public function briefingDelete(Request $request, Event $event, EventVolunteerBriefing $briefing): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureBriefing($event, $briefing);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete volunteer briefings.', 403);
        }

        $this->volunteers->deleteBriefing($briefing);

        return response()->json([
            'status' => 'success',
            'message' => 'Briefing session deleted.',
        ]);
    }

    public function briefingNotify(Request $request, Event $event, EventVolunteerBriefing $briefing): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureBriefing($event, $briefing);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to notify volunteers about briefings.', 403);
        }

        try {
            $result = $this->volunteers->notifyBriefing($briefing, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    // ===== Certificates =====

    public function certificatesIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer certificates.', 403);
        }

        $validated = $request->validate([
            'certificate_type' => ['nullable', Rule::in(array_keys(EventVolunteerCertificate::TYPES))],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->listCertificates($event, $validated, $perPage),
        ]);
    }

    public function certificateGenerate(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to generate volunteer certificates.', 403);
        }

        $validated = $request->validate([
            'volunteer_id' => ['required', 'uuid'],
            'assignment_id' => ['nullable', 'uuid'],
            'certificate_type' => ['nullable', Rule::in(array_keys(EventVolunteerCertificate::TYPES))],
            'title' => ['nullable', 'string', 'max:200'],
            'volunteer_name' => ['nullable', 'string', 'max:150'],
            'role_position' => ['nullable', 'string', 'max:150'],
            'total_hours' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'school_name' => ['nullable', 'string', 'max:200'],
            'school_logo' => ['nullable', 'string', 'max:500'],
            'recognition_text' => ['nullable', 'string', 'max:1000'],
            'organizer_signature' => ['nullable', 'string', 'max:150'],
            'principal_signature' => ['nullable', 'string', 'max:150'],
            'force' => ['nullable', 'boolean'],
            'notify' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->volunteers->generateCertificate($event, $validated, $request->user(), (bool) ($validated['notify'] ?? true));
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['certificate'],
        ], 201);
    }

    public function certificateBulkGenerate(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to generate volunteer certificates.', 403);
        }

        $validated = $request->validate([
            'volunteer_ids' => ['nullable', 'array'],
            'volunteer_ids.*' => ['uuid'],
            'certificate_type' => ['nullable', Rule::in(array_keys(EventVolunteerCertificate::TYPES))],
            'notify' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->volunteers->bulkGenerateCertificates($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function certificateShow(Request $request, Event $event, EventVolunteerCertificate $certificate): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureCertificate($event, $certificate);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view volunteer certificates.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->certificatePayload($certificate, true),
        ]);
    }

    public function certificatePrint(Request $request, Event $event, EventVolunteerCertificate $certificate): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureCertificate($event, $certificate);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to print volunteer certificates.', 403);
        }

        $fresh = $certificate->fresh();

        return response()->json([
            'status' => 'success',
            'data' => [
                'certificate' => $this->volunteers->certificatePayload($fresh, true),
                'print_html' => $this->volunteers->printCertificateHtml($fresh),
            ],
        ]);
    }

    public function certificateDownload(Request $request, Event $event, EventVolunteerCertificate $certificate): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureCertificate($event, $certificate);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to download volunteer certificates.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->volunteers->downloadCertificate($certificate),
        ]);
    }

    public function certificateEmail(Request $request, Event $event, EventVolunteerCertificate $certificate): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureCertificate($event, $certificate);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to email volunteer certificates.', 403);
        }

        try {
            $result = $this->volunteers->emailCertificate($certificate);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['certificate'],
        ]);
    }
}
