<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventCommunication;
use App\Models\EventEntryPass;
use App\Models\EventParticipant;
use App\Models\EventRegistrationForm;
use App\Services\Event\EventRegistrationService;
use App\Services\Library\SpreadsheetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event registration: public registration form with link/QR/embed code, deadline/capacity/custom fields, internal one-click/class-wise bulk/manual/import registration, confirmations, participant list/filter/search/export, bulk actions, waiting list with auto offer and deadline, and group communication.', weight: 115)]
class EventRegistrationController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventRegistrationService $registrations,
        protected SpreadsheetService $sheets
    ) {
    }

    private function filterRules(): array
    {
        return [
            'participant_type' => ['nullable', Rule::in(array_keys(EventParticipant::TYPES))],
            'status' => ['nullable', Rule::in(EventParticipant::STATUSES)],
            'event_category' => ['nullable', 'string', 'max:60'],
            'age_group' => ['nullable', 'string', 'max:50'],
            'team_name' => ['nullable', 'string', 'max:150'],
            'payment_status' => ['nullable', Rule::in(EventParticipant::PAYMENT_STATUSES)],
            'attendance_status' => ['nullable', Rule::in(EventParticipant::ATTENDANCE_STATUSES)],
            'source' => ['nullable', Rule::in(EventParticipant::SOURCES)],
            'class_name' => ['nullable', 'string', 'max:100'],
            'section_name' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
        ];
    }

    private function participantRules(bool $creating): array
    {
        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:150'],
            'participant_type' => ['nullable', Rule::in(array_keys(EventParticipant::TYPES))],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'student_code' => ['nullable', 'string', 'max:50'],
            'student_id' => ['nullable', 'uuid'],
            'photo_url' => ['nullable', 'string', 'max:500'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'section_name' => ['nullable', 'string', 'max:100'],
            'age_group' => ['nullable', 'string', 'max:50'],
            'team_name' => ['nullable', 'string', 'max:150'],
            'event_category' => ['nullable', 'string', 'max:60'],
            'tshirt_size' => ['nullable', 'string', 'max:20'],
            'food_preference' => ['nullable', Rule::in(EventParticipant::FOOD_PREFERENCES)],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'emergency_contact_relation' => ['nullable', 'string', 'max:80'],
            'custom_field_values' => ['nullable', 'array'],
            'consent_accepted' => ['nullable', 'boolean'],
            'payment_status' => ['nullable', Rule::in(EventParticipant::PAYMENT_STATUSES)],
            'payment_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'seat_number' => ['nullable', 'string', 'max:30'],
            'pass_type' => ['nullable', Rule::in(array_keys(EventEntryPass::TYPES))],
            'notes' => ['nullable', 'string'],
            'user_id' => ['nullable', 'uuid'],
        ];
    }

    private function ensureParticipant(Event $event, EventParticipant $participant): void
    {
        if ($participant->event_id !== $event->id) {
            abort(404);
        }
    }

    // ===== Registration Form =====

    public function formShow(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view the event registration form.', 403);
        }

        $form = $this->registrations->defaultForm($event, $request->user());

        return response()->json([
            'status' => 'success',
            'data' => $this->registrations->formPayload($form),
        ]);
    }

    public function formSave(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to configure the event registration form.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EventRegistrationForm::STATUSES)],
            'opens_at' => ['nullable', 'date'],
            'closes_at' => ['nullable', 'date'],
            'capacity_limit' => ['nullable', 'integer', 'min:1'],
            'fee_amount' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'max:8'],
            'allow_waiting_list' => ['nullable', 'boolean'],
            'waiting_confirm_deadline_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'require_consent' => ['nullable', 'boolean'],
            'consent_text' => ['nullable', 'string', 'max:5000'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'cancellation_policy' => ['nullable', 'string', 'max:5000'],
            'custom_fields' => ['nullable', 'array'],
            'custom_fields.*.label' => ['nullable', 'string', 'max:150'],
            'custom_fields.*.key' => ['nullable', 'string', 'max:80'],
            'custom_fields.*.type' => ['nullable', 'string', 'max:30'],
            'custom_fields.*.required' => ['nullable', 'boolean'],
            'custom_fields.*.placeholder' => ['nullable', 'string', 'max:150'],
            'custom_fields.*.options' => ['nullable', 'array'],
        ]);

        try {
            $form = $this->registrations->saveForm($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Registration form saved.',
            'data' => $this->registrations->formPayload($form),
        ]);
    }

    public function formShare(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to share the event registration form.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'share' => $this->registrations->sharePayload($event, $this->registrations->defaultForm($event, $request->user())),
                'event' => [
                    'id' => $event->id,
                    'name_en' => $event->name_en,
                    'code' => $event->code,
                ],
            ],
        ]);
    }

    // ===== Internal / Manual Registration =====

    public function prefill(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $this->registrations->prefillForUser($event, $request->user()),
        ]);
    }

    public function oneClick(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        $validated = $request->validate([
            'age_group' => ['nullable', 'string', 'max:50'],
            'team_name' => ['nullable', 'string', 'max:150'],
            'event_category' => ['nullable', 'string', 'max:60'],
            'tshirt_size' => ['nullable', 'string', 'max:20'],
            'food_preference' => ['nullable', Rule::in(EventParticipant::FOOD_PREFERENCES)],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'emergency_contact_relation' => ['nullable', 'string', 'max:80'],
            'custom_field_values' => ['nullable', 'array'],
            'consent_accepted' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->registrations->oneClickRegister($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ], 201);
    }

    public function storeManual(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to register participants for events.', 403);
        }

        $validated = $request->validate($this->participantRules(true));

        try {
            $result = $this->registrations->manualRegister($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ], 201);
    }

    public function classBulk(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to perform class-wise bulk registration.', 403);
        }

        $validated = $request->validate([
            'school_class_id' => ['required', 'uuid'],
            'school_section_id' => ['nullable', 'uuid'],
            'age_group' => ['nullable', 'string', 'max:50'],
            'team_name' => ['nullable', 'string', 'max:150'],
            'event_category' => ['nullable', 'string', 'max:60'],
            'tshirt_size' => ['nullable', 'string', 'max:20'],
            'food_preference' => ['nullable', Rule::in(EventParticipant::FOOD_PREFERENCES)],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'emergency_contact_relation' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $result = $this->registrations->classBulkRegister($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Class-wise bulk registration completed.',
            'data' => $result,
        ]);
    }

    // ===== Participant Management =====

    public function index(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event participants.', 403);
        }

        $validated = $request->validate($this->filterRules() + [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->registrations->listParticipants($event, $validated, $perPage),
        ]);
    }

    public function show(Request $request, Event $event, EventParticipant $participant): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureParticipant($event, $participant);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event participants.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->registrations->confirmationPayload(
                $participant->load(['event', 'form', 'entryPass'])
            ),
        ]);
    }

    public function update(Request $request, Event $event, EventParticipant $participant): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureParticipant($event, $participant);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update event participants.', 403);
        }

        $validated = $request->validate($this->participantRules(false));

        try {
            $participant = $this->registrations->updateParticipant($participant, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Participant updated.',
            'data' => $this->registrations->participantPayload($participant),
        ]);
    }

    public function confirm(Request $request, Event $event, EventParticipant $participant): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureParticipant($event, $participant);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to confirm event registrations.', 403);
        }

        try {
            $result = $this->registrations->confirmWaiting($participant, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function cancel(Request $request, Event $event, EventParticipant $participant): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureParticipant($event, $participant);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to cancel event registrations.', 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $this->registrations->cancelParticipant($participant, $request->user(), $validated['reason'] ?? null);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Registration cancelled.',
            'data' => $result,
        ]);
    }

    public function waitingList(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view the waiting list.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->registrations->waitingList($event),
        ]);
    }

    public function bulkAction(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to perform bulk participant actions.', 403);
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['confirm', 'cancel', 'email'])],
            'participant_ids' => ['required', 'array', 'min:1'],
            'participant_ids.*' => ['uuid'],
            'reason' => ['nullable', 'string', 'max:500'],
            'channel' => ['nullable', Rule::in(EventCommunication::CHANNELS)],
            'type' => ['nullable', Rule::in(EventCommunication::TYPES)],
            'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->registrations->bulkAction($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bulk action completed.',
            'data' => $result,
        ]);
    }

    public function export(Request $request, Event $event)
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to export event participants.', 403);
        }

        $validated = $request->validate($this->filterRules() + [
            'format' => ['nullable', Rule::in(['csv', 'xlsx', 'pdf'])],
        ]);
        $format = $validated['format'] ?? 'csv';
        unset($validated['format']);

        if ($format === 'pdf') {
            return response()->json([
                'status' => 'success',
                'data' => $this->registrations->participantsPrintData($event, $validated),
            ]);
        }

        $data = $this->registrations->exportParticipantsData($event, $validated);
        $filename = 'event_participants_'.strtolower((string) $event->code).'.'.$format;

        if ($format === 'xlsx') {
            $path = $this->sheets->buildXlsx($data['headers'], $data['rows']);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        return response($this->sheets->csvBytes($data['headers'], $data['rows']), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function importTemplate(Request $request, Event $event)
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to download the import template.', 403);
        }

        $validated = $request->validate([
            'format' => ['nullable', Rule::in(['csv', 'xlsx'])],
        ]);
        $format = $validated['format'] ?? 'csv';
        $filename = 'event_registrations_import_template.'.$format;

        if ($format === 'xlsx') {
            $path = $this->sheets->buildXlsx(EventRegistrationService::IMPORT_COLUMNS);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        return response($this->sheets->csvBytes(EventRegistrationService::IMPORT_COLUMNS), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function import(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to import event participants.', 403);
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:10240'],
        ]);

        try {
            $result = $this->registrations->importParticipants($event, $request->user(), $validated['file']);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Import completed.',
            'data' => $result,
        ]);
    }

    public function communicate(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to send participant communications.', 403);
        }

        $validated = $request->validate([
            'channel' => ['required', Rule::in(EventCommunication::CHANNELS)],
            'type' => ['nullable', Rule::in(EventCommunication::TYPES)],
            'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['required', 'string'],
            'filters' => ['nullable', 'array'],
            'recipient_ids' => ['nullable', 'array'],
            'recipient_ids.*' => ['uuid'],
        ]);

        try {
            $communication = $this->registrations->sendCommunication($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Communication sent.',
            'data' => $this->registrations->communicationPayload($communication),
        ]);
    }

    public function communications(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view participant communications.', 403);
        }

        $validated = $request->validate([
            'type' => ['nullable', Rule::in(EventCommunication::TYPES)],
            'channel' => ['nullable', Rule::in(EventCommunication::CHANNELS)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 20);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->registrations->listCommunications($event, $validated, $perPage),
        ]);
    }
}
