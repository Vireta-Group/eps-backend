<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventAttendanceLog;
use App\Models\EventCommitteeMember;
use App\Models\EventCommunication;
use App\Models\EventEntryPass;
use App\Models\EventParticipant;
use App\Models\EventTask;
use App\Models\EventMilestone;
use App\Models\EventTicketType;
use App\Models\EventPromoCode;
use App\Models\EventTicketOrder;
use App\Models\EventIssuedTicket;
use App\Models\EventTicketRefund;
use App\Models\EventTicketScan;
use App\Models\EventVolunteerRecruitment;
use App\Models\EventVolunteerApplication;
use App\Models\EventVolunteerAssignment;
use App\Models\EventVolunteerAttendance;
use App\Models\EventVolunteerShiftSwapRequest;
use App\Models\EventVolunteerCertificate;
use App\Models\EventExpense;
use App\Models\EventOtherIncome;
use App\Models\EventPettyCash;
use App\Models\EventVarianceAnalysis;
use App\Models\EventVendor;
use App\Models\EventVendorDispute;
use App\Models\EventVendorPayment;
use App\Models\EventFeedbackResponse;
use App\Models\EventReport;
use App\Services\Event\EventBudgetService;
use App\Services\Event\EventChecklistService;
use App\Services\Event\EventExpenseService;
use App\Services\Event\EventFeedbackService;
use App\Services\Event\EventPlanningService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event planning: event CRUD with auto code, approval workflow (organizer -> department head -> principal), duplication, committee, budget planning & revisions, tasks & dependencies, team dashboard, timeline/Gantt/milestones, event day minute schedule, checklists & templates.', weight: 115)]
class EventController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventPlanningService $events
    ) {
    }

    private function eventRules(bool $creating): array
    {
        $rules = [
            'name_en' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'],
            'name_bn' => ['nullable', 'string', 'max:200'],
            'event_type' => [$creating ? 'required' : 'sometimes', Rule::in(array_keys(Event::TYPES))],
            'category' => [$creating ? 'required' : 'sometimes', Rule::in(array_keys(Event::CATEGORIES))],
            'scale' => ['nullable', Rule::in(array_keys(Event::SCALES))],
            'description' => ['nullable', 'string'],
            'objectives' => ['nullable', 'string'],
            'expected_outcome' => ['nullable', 'string'],
            'start_at' => [$creating ? 'required' : 'sometimes', 'date'],
            'end_at' => [$creating ? 'required' : 'sometimes', 'nullable', 'date'],
            'is_multi_day' => ['nullable', 'boolean'],
            'venue_type' => ['nullable', Rule::in(array_keys(Event::VENUE_TYPES))],
            'venue_room' => ['nullable', 'string', 'max:150'],
            'venue_name' => ['nullable', 'string', 'max:200'],
            'venue_address' => ['nullable', 'string'],
            'online_platform' => ['nullable', 'string', 'max:100'],
            'online_link' => ['nullable', 'string', 'max:500'],
            'expected_attendees' => ['nullable', 'integer', 'min:0'],
            'max_capacity' => ['nullable', 'integer', 'min:0'],
            'organizer_id' => ['nullable', 'uuid'],
            'organizer_name' => ['nullable', 'string', 'max:150'],
            'visibility' => ['nullable', Rule::in(Event::VISIBILITIES)],
            'cover_image' => ['nullable', 'string', 'max:500'],
            'banner_image' => ['nullable', 'string', 'max:500'],
            'banner_design' => ['nullable', 'array'],
            'committee_members' => ['nullable', 'array'],
            'committee_members.*.user_id' => ['nullable', 'uuid'],
            'committee_members.*.name' => ['nullable', 'string', 'max:150'],
            'committee_members.*.role' => ['nullable', 'string', 'max:120'],
            'committee_members.*.phone' => ['nullable', 'string', 'max:30'],
            'committee_members.*.email' => ['nullable', 'email', 'max:150'],
            'committee_members.*.responsibilities' => ['nullable', 'string'],
            'committee_members.*.is_lead' => ['nullable', 'boolean'],
            'skip_default_checklists' => ['nullable', 'boolean'],
        ];

        if ($creating && isset($rules['end_at'])) {
            $rules['end_at'] = ['required', 'date', 'after_or_equal:start_at'];
        }

        return $rules;
    }

    public function meta(Request $request): JsonResponse
    {
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to access event management.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'event_types' => collect(Event::TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
                'categories' => collect(Event::CATEGORIES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
                'scales' => collect(Event::SCALES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
                'venue_types' => collect(Event::VENUE_TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
                'statuses' => Event::STATUSES,
                'approval_statuses' => Event::APPROVAL_STATUSES,
                'visibilities' => Event::VISIBILITIES,
                'task_categories' => EventTask::CATEGORIES,
                'task_priorities' => EventTask::PRIORITIES,
                'task_statuses' => EventTask::STATUSES,
                'assignee_types' => EventTask::ASSIGNEE_TYPES,
                'milestone_types' => EventMilestone::TYPES,
                'budget_categories' => collect(EventBudgetService::DEFAULT_STRUCTURE)->map(fn ($definition, $key) => [
                    'value' => $key,
                    'label' => $definition['label'],
                    'sub_items' => $definition['items'],
                ])->values(),
                'default_checklists' => collect(EventChecklistService::DEFAULTS)->map(fn ($definition, $type) => [
                    'type' => $type,
                    'title' => $definition['title'],
                    'item_count' => array_sum(array_map('count', $definition['sections'])),
                ])->values(),
                'participant_types' => collect(EventParticipant::TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
                'participant_statuses' => EventParticipant::STATUSES,
                'registration_sources' => EventParticipant::SOURCES,
                'payment_statuses' => EventParticipant::PAYMENT_STATUSES,
                'attendance_statuses' => EventParticipant::ATTENDANCE_STATUSES,
                'food_preferences' => EventParticipant::FOOD_PREFERENCES,
                'pass_types' => collect(EventEntryPass::TYPES)->map(fn ($label, $key) => [
                    'value' => $key,
                    'label' => $label,
                    'color' => EventEntryPass::COLORS[$key] ?? '#64748b',
                    'access_levels' => EventEntryPass::ACCESS_LEVELS[$key] ?? [],
                ])->values(),
                'pass_statuses' => EventEntryPass::STATUSES,
                'scan_results' => collect(EventAttendanceLog::RESULTS)->map(fn ($key) => [
                    'value' => $key,
                    'color' => EventAttendanceLog::COLORS[$key] ?? '#64748b',
                ])->values(),
                'communication_channels' => EventCommunication::CHANNELS,
                'communication_types' => EventCommunication::TYPES,
                'ticket_type_statuses' => EventTicketType::STATUSES,
                'promo_code_types' => EventPromoCode::TYPES,
                'ticket_payment_statuses' => EventTicketOrder::PAYMENT_STATUSES,
                'ticket_channels' => EventTicketOrder::CHANNELS,
                'ticket_buyer_types' => EventTicketOrder::BUYER_TYPES,
                'ticket_payment_methods' => EventTicketOrder::PAYMENT_METHODS,
                'issued_ticket_statuses' => EventIssuedTicket::STATUSES,
                'ticket_refund_statuses' => EventTicketRefund::STATUSES,
                'ticket_scan_results' => EventTicketScan::RESULTS,
                'volunteer_recruitment_statuses' => EventVolunteerRecruitment::STATUSES,
                'volunteer_availabilities' => EventVolunteerApplication::AVAILABILITIES,
                'volunteer_preferred_roles' => EventVolunteerApplication::PREFERRED_ROLES,
                'volunteer_application_statuses' => EventVolunteerApplication::STATUSES,
                'volunteer_assignment_statuses' => EventVolunteerAssignment::STATUSES,
                'volunteer_attendance_methods' => EventVolunteerAttendance::METHODS,
                'volunteer_swap_statuses' => EventVolunteerShiftSwapRequest::STATUSES,
                'volunteer_certificate_types' => EventVolunteerCertificate::TYPES,
                'expense_statuses' => EventExpense::STATUSES,
                'expense_payment_methods' => EventExpense::PAYMENT_METHODS,
                'expense_payee_types' => EventExpense::PAYEE_TYPES,
                'expense_phases' => EventExpense::PHASES,
                'expense_budget_status_colors' => EventExpenseService::STATUS_COLORS,
                'petty_cash_statuses' => EventPettyCash::STATUSES,
                'vendor_categories' => collect(EventVendor::CATEGORIES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
                'vendor_payment_terms' => EventVendor::PAYMENT_TERMS,
                'vendor_payment_statuses' => EventVendorPayment::STATUSES,
                'vendor_payment_types' => EventVendorPayment::PAYMENT_TYPES,
                'vendor_dispute_statuses' => EventVendorDispute::STATUSES,
                'other_income_types' => EventOtherIncome::TYPES,
                'other_income_payment_methods' => EventOtherIncome::PAYMENT_METHODS,
                'variance_types' => EventVarianceAnalysis::TYPES,
                'feedback_rating_categories' => EventFeedbackService::RATING_CATEGORIES,
                'feedback_sentiments' => EventFeedbackResponse::SENTIMENTS,
                'feedback_attend_options' => EventFeedbackResponse::ATTEND_OPTIONS,
                'report_statuses' => EventReport::STATUSES,
                'report_types' => EventReport::TYPES,
            ],
        ]);
    }

    public function calendar(Request $request): JsonResponse
    {
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view the event calendar.', 403);
        }

        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'event_type' => ['nullable', Rule::in(array_keys(Event::TYPES))],
            'category' => ['nullable', Rule::in(array_keys(Event::CATEGORIES))],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->events->calendar($request->user()->tenant_id, $validated),
        ]);
    }

    public function stats(Request $request): JsonResponse
    {
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event statistics.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->events->stats($request->user()->tenant_id),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view events.', 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::in(Event::STATUSES)],
            'approval_status' => ['nullable', Rule::in(Event::APPROVAL_STATUSES)],
            'event_type' => ['nullable', Rule::in(array_keys(Event::TYPES))],
            'category' => ['nullable', Rule::in(array_keys(Event::CATEGORIES))],
            'scale' => ['nullable', Rule::in(array_keys(Event::SCALES))],
            'visibility' => ['nullable', Rule::in(Event::VISIBILITIES)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'sort_by' => ['nullable', Rule::in(['start_at', 'created_at', 'name_en', 'code', 'status'])],
            'sort_dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->events->listEvents($request->user()->tenant_id, $validated),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create events.', 403);
        }

        $validated = $request->validate($this->eventRules(true));

        try {
            $event = $this->events->createEvent($request->user()->tenant_id, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event created.',
            'data' => $this->events->showEvent($event),
        ], 201);
    }

    public function show(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view events.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->events->showEvent($event),
        ]);
    }

    public function update(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update events.', 403);
        }

        $rules = $this->eventRules(false);
        if ($request->filled('start_at')) {
            $rules['end_at'] = ['sometimes', 'nullable', 'date', 'after_or_equal:start_at'];
        }
        $validated = $request->validate($rules);

        try {
            $updated = $this->events->updateEvent($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event updated.',
            'data' => $this->events->showEvent($updated->fresh()),
        ]);
    }

    public function destroy(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete events.', 403);
        }

        $this->events->deleteEvent($event);

        return response()->json([
            'status' => 'success',
            'message' => 'Event deleted.',
        ]);
    }

    public function submit(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $user = $request->user();

        if (! $this->canManageEvents($user)) {
            return $this->eventError('You are not allowed to submit events for approval.', 403);
        }
        if (! $this->isEventAdmin($user)
            && $event->organizer_id !== $user->id
            && $event->created_by !== $user->id) {
            return $this->eventError('Only the event organizer or an admin can submit this event for approval.', 403);
        }

        $validated = $request->validate([
            'department_head_id' => ['nullable', 'uuid'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->events->submitForApproval($event, $user, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event submitted for approval.',
            'data' => $this->events->showEvent($updated),
        ]);
    }

    public function departmentReview(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canReviewAsDepartmentHead($request->user())) {
            return $this->eventError('You are not allowed to perform department head review.', 403);
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['forward', 'reject'])],
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validated['decision'] === 'reject' && empty($validated['comments'])) {
            return $this->eventError('Rejection reason (comments) is required.', 422, [
                'errors' => ['comments' => ['Rejection reason (comments) is required.']],
            ]);
        }

        try {
            $updated = $this->events->departmentReview(
                $event,
                $request->user(),
                $validated['decision'] === 'forward',
                $validated['comments'] ?? null
            );
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $validated['decision'] === 'forward'
                ? 'Event forwarded to principal for final approval.'
                : 'Event rejected and returned to organizer.',
            'data' => $this->events->showEvent($updated),
        ]);
    }

    public function approve(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canFinalApproveEvent($request->user())) {
            return $this->eventError('Only the principal can give final approval to an event.', 403);
        }

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->events->approveEvent($event, $request->user(), $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event approved and moved to planning phase.',
            'data' => $this->events->showEvent($updated),
        ]);
    }

    public function reject(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $user = $request->user();

        if (! $this->canReviewAsDepartmentHead($user) && ! $this->canFinalApproveEvent($user)) {
            return $this->eventError('You are not allowed to reject events.', 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->events->rejectEvent($event, $user, $validated['reason']);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event rejected with reason and returned to organizer.',
            'data' => $this->events->showEvent($updated),
        ]);
    }

    public function updateStatus(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to change event status.', 403);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(Event::STATUSES)],
            'cancelled_reason' => ['nullable', 'string', 'max:2000'],
            'postponed_reason' => ['nullable', 'string', 'max:2000'],
            'new_start_at' => ['nullable', 'date'],
            'new_end_at' => ['nullable', 'date', 'after_or_equal:new_start_at'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->events->updateStatus($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event status updated.',
            'data' => $this->events->showEvent($updated),
        ]);
    }

    public function duplicate(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to duplicate events.', 403);
        }

        $validated = $request->validate([
            'name_en' => ['nullable', 'string', 'max:200'],
            'name_bn' => ['nullable', 'string', 'max:200'],
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after_or_equal:start_at'],
            'copy_budget_structure' => ['nullable', 'boolean'],
            'copy_tasks' => ['nullable', 'boolean'],
            'copy_checklist' => ['nullable', 'boolean'],
            'copy_volunteer_roles' => ['nullable', 'boolean'],
            'organizer_id' => ['nullable', 'uuid'],
            'organizer_name' => ['nullable', 'string', 'max:150'],
            'visibility' => ['nullable', Rule::in(Event::VISIBILITIES)],
        ]);

        try {
            $copy = $this->events->duplicateEvent($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event duplicated.',
            'data' => $copy,
        ], 201);
    }

    public function approvalLogs(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event approval logs.', 403);
        }

        $logs = $event->approvalLogs()->with('actor:id,name_en,name_bn')->get();

        return response()->json([
            'status' => 'success',
            'data' => $logs,
        ]);
    }

    public function storeCommitteeMember(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event committee members.', 403);
        }

        $validated = $request->validate([
            'user_id' => ['nullable', 'uuid'],
            'name' => ['nullable', 'string', 'max:150'],
            'role' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'responsibilities' => ['nullable', 'string'],
            'is_lead' => ['nullable', 'boolean'],
        ]);

        try {
            $member = $this->events->addCommitteeMember($event, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Committee member added.',
            'data' => $member,
        ], 201);
    }

    public function updateCommitteeMember(Request $request, Event $event, EventCommitteeMember $member): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($member->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event committee members.', 403);
        }

        $validated = $request->validate([
            'user_id' => ['nullable', 'uuid'],
            'name' => ['nullable', 'string', 'max:150'],
            'role' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'responsibilities' => ['nullable', 'string'],
            'is_lead' => ['nullable', 'boolean'],
        ]);

        try {
            $updated = $this->events->updateCommitteeMember($member, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Committee member updated.',
            'data' => $updated,
        ]);
    }

    public function deleteCommitteeMember(Request $request, Event $event, EventCommitteeMember $member): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($member->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event committee members.', 403);
        }

        $this->events->deleteCommitteeMember($member);

        return response()->json([
            'status' => 'success',
            'message' => 'Committee member removed.',
        ]);
    }
}
