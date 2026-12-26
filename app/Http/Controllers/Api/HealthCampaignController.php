<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthCampaign;
use App\Models\HealthCampaignConsent;
use App\Models\HealthCampaignParticipant;
use App\Services\Health\HealthCampaignService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 4: Health Campaign Management - campaign planning with type/organizer/target/date/venue/doctor/equipment/medicine/consent/budget, principal approval workflow with history, preparation checklist, announcements and reminders (7-day/1-day/morning), participant list generation and token assignment, consent collection and auto-exclusion, QR/manual check-in, live tracking dashboard, result entry with bulk CSV template/import, auto follow-up identification, parent communication letters with response and meeting scheduling, certificates with bulk generation/print/download/parent send, and campaign coverage/outcome/follow-up reports.')]
class HealthCampaignController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthCampaignService $campaigns
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access health campaign management.', 403);
        }

        return null;
    }

    protected function denyUnlessHealthAdmin(Request $request, string $message): ?JsonResponse
    {
        if (! $this->isHealthAdmin($request->user())) {
            return $this->healthError($message, 403);
        }

        return null;
    }

    protected function success(mixed $data, ?string $message = null, int $status = 200): JsonResponse
    {
        $payload = ['status' => 'success', 'data' => $data];
        if ($message !== null) {
            $payload['message'] = $message;
        }

        return response()->json($payload, $status);
    }

    protected function attempt(callable $callback, ?string $message = null, int $status = 200): JsonResponse
    {
        try {
            $data = $callback();
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return $this->success($data, $message, $status);
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->campaigns->meta($request->user()->tenant_id));
    }

    public function dashboard(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->campaigns->campaignDashboard($request->user()->tenant_id));
    }

    public function processReminders(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->campaigns->processReminders($request->user()->tenant_id), 'Campaign reminders processed.');
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(HealthCampaign::STATUSES))],
            'campaign_type' => ['nullable', Rule::in(array_keys(HealthCampaign::CAMPAIGN_TYPES))],
            'organizer_type' => ['nullable', Rule::in(array_keys(HealthCampaign::ORGANIZER_TYPES))],
            'target_group' => ['nullable', Rule::in(array_keys(HealthCampaign::TARGET_GROUPS))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'upcoming' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->campaigns->listCampaigns(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->campaignRules(true));

        return $this->attempt(
            fn () => $this->campaigns->createCampaign($request->user()->tenant_id, $validated, $request->user()),
            'Health campaign created as draft.',
            201
        );
    }

    public function show(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->campaigns->showCampaign($request->user()->tenant_id, $campaign));
    }

    public function update(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->campaignRules(false));

        return $this->attempt(
            fn () => $this->campaigns->updateCampaign($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Health campaign updated.'
        );
    }

    public function destroy(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->campaigns->deleteCampaign($request->user()->tenant_id, $campaign),
            'Health campaign deleted.'
        );
    }

    public function submit(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->submitCampaign($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Health campaign submitted for approval.'
        );
    }

    public function approve(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthAdmin($request, 'Only school administrators can approve health campaigns.')) {
            return $denied;
        }

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->approveCampaign($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Health campaign approved. Planning can start.'
        );
    }

    public function reject(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthAdmin($request, 'Only school administrators can reject health campaigns.')) {
            return $denied;
        }

        $validated = $request->validate([
            'reason' => ['required_without:rejection_reason', 'nullable', 'string', 'max:1000'],
            'rejection_reason' => ['required_without:reason', 'nullable', 'string', 'max:1000'],
            'comments' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->rejectCampaign($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Health campaign rejected.'
        );
    }

    public function approvalHistory(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->campaigns->approvalHistory($request->user()->tenant_id, $campaign));
    }

    public function checklist(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->campaigns->checklistIndex($request->user()->tenant_id, $campaign));
    }

    public function checklistUpdate(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_key' => ['required', 'string', Rule::in(array_keys(HealthCampaign::CHECKLIST_TEMPLATE))],
            'items.*.label' => ['nullable', 'string', 'max:200'],
            'items.*.notes' => ['nullable', 'string'],
            'items.*.is_completed' => ['nullable', 'boolean'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->checklistUpdate($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Preparation checklist updated.'
        );
    }

    public function announce(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->announceCampaign($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Campaign announced to participants, parents and staff.'
        );
    }

    public function consentReminders(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'participant_ids' => ['nullable', 'array'],
            'participant_ids.*' => ['uuid'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->sendConsentReminders($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Consent reminders processed.'
        );
    }

    public function participantsIndex(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->participantFilterRules());

        return $this->success($this->campaigns->listParticipants(
            $request->user()->tenant_id,
            $campaign,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function generateParticipants(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'include_target' => ['nullable', 'boolean'],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['uuid'],
            'staff_ids' => ['nullable', 'array'],
            'staff_ids.*' => ['uuid'],
            'custom_participants' => ['nullable', 'array'],
            'custom_participants.*.participant_name' => ['required_with:custom_participants', 'string', 'max:150'],
            'custom_participants.*.class_name' => ['nullable', 'string', 'max:100'],
            'custom_participants.*.section_name' => ['nullable', 'string', 'max:100'],
            'custom_participants.*.mobile' => ['nullable', 'string', 'max:30'],
            'custom_participants.*.guardian_name' => ['nullable', 'string', 'max:150'],
            'custom_participants.*.guardian_mobile' => ['nullable', 'string', 'max:30'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->generateParticipants($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Participant list generated.'
        );
    }

    public function storeParticipant(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'participant_type' => ['nullable', Rule::in(array_keys(HealthCampaignParticipant::TYPES))],
            'student_identifier' => ['nullable', 'string', 'max:64'],
            'student_id' => ['nullable', 'string', 'max:64'],
            'staff_type' => ['nullable', 'string', 'max:30'],
            'staff_id' => ['nullable', 'string', 'max:64'],
            'employee_id' => ['nullable', 'string', 'max:64'],
            'user_id' => ['nullable', 'string', 'max:64'],
            'participant_name' => ['nullable', 'string', 'max:150'],
            'name' => ['nullable', 'string', 'max:150'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'section_name' => ['nullable', 'string', 'max:100'],
            'roll_number' => ['nullable', 'string', 'max:30'],
            'gender' => ['nullable', 'string', 'max:20'],
            'department' => ['nullable', 'string', 'max:100'],
            'designation' => ['nullable', 'string', 'max:100'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'guardian_mobile' => ['nullable', 'string', 'max:30'],
            'batch_group' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->addParticipant($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Participant added.',
            201
        );
    }

    public function scheduleParticipants(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'participant_ids' => ['nullable', 'array'],
            'participant_ids.*' => ['uuid'],
            'batch_group' => ['nullable', 'string', 'max:50'],
            'scheduled_time' => ['nullable', 'string', 'max:20'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->scheduleParticipants($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Participants scheduled.'
        );
    }

    public function assignTokens(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'participant_ids' => ['nullable', 'array'],
            'participant_ids.*' => ['uuid'],
            'only_consented' => ['nullable', 'boolean'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->assignTokens($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Tokens assigned.'
        );
    }

    public function updateParticipant(Request $request, string $campaign, string $participant): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'batch_group' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string'],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'guardian_mobile' => ['nullable', 'string', 'max:30'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'participant_name' => ['nullable', 'string', 'max:150'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'section_name' => ['nullable', 'string', 'max:100'],
            'roll_number' => ['nullable', 'string', 'max:30'],
            'gender' => ['nullable', 'string', 'max:20'],
            'department' => ['nullable', 'string', 'max:100'],
            'designation' => ['nullable', 'string', 'max:100'],
            'scheduled_time' => ['nullable', 'string', 'max:20'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->updateParticipant($request->user()->tenant_id, $campaign, $participant, $validated, $request->user()),
            'Participant updated.'
        );
    }

    public function destroyParticipant(Request $request, string $campaign, string $participant): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->campaigns->deleteParticipant($request->user()->tenant_id, $campaign, $participant),
            'Participant removed.'
        );
    }

    public function participantStatus(Request $request, string $campaign, string $participant): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'participation_status' => ['required', Rule::in(['scheduled', 'absent', 'excluded', 'deferred'])],
            'excluded_reason' => ['nullable', 'string', 'max:500'],
            'reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->updateParticipationStatus($request->user()->tenant_id, $campaign, $participant, $validated, $request->user()),
            'Participation status updated.'
        );
    }

    public function consentsIndex(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->participantFilterRules() + [
            'consent_status' => ['nullable', Rule::in(array_keys(HealthCampaignParticipant::CONSENT_STATUSES))],
        ]);

        return $this->success($this->campaigns->consentsIndex(
            $request->user()->tenant_id,
            $campaign,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function recordConsent(Request $request, string $campaign, string $participant): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'consent_status' => ['required', Rule::in(array_keys(HealthCampaignConsent::CONSENT_STATUSES))],
            'consent_method' => ['nullable', Rule::in(array_keys(HealthCampaignConsent::METHODS))],
            'consent_date' => ['nullable', 'date'],
            'parent_name' => ['nullable', 'string', 'max:150'],
            'parent_signature' => ['nullable', 'string', 'max:255'],
            'form_file_url' => ['nullable', 'string', 'max:2048'],
            'notes' => ['nullable', 'string'],
            'response_channel' => ['nullable', 'string', 'max:30'],
            'responded_at' => ['nullable', 'date'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->recordConsent($request->user()->tenant_id, $campaign, $participant, $validated, $request->user()),
            'Consent recorded.'
        );
    }

    public function autoExcludeNonConsented(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->campaigns->autoExcludeNonConsented($request->user()->tenant_id, $campaign),
            'Non-consented participants excluded.'
        );
    }

    public function checkIn(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'participant_id' => ['nullable', 'uuid'],
            'token_code' => ['nullable', 'string', 'max:100'],
            'participant_code' => ['nullable', 'string', 'max:100'],
            'identifier' => ['nullable', 'string', 'max:100'],
            'method' => ['nullable', Rule::in(array_keys(HealthCampaignParticipant::CHECK_IN_METHODS))],
            'checked_in_at' => ['nullable', 'date'],
        ]);

        return $this->attempt(
            fn () => $this->campaigns->checkIn($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Participant checked in.'
        );
    }

    public function live(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'batch_group' => ['nullable', 'string', 'max:50'],
        ]);

        return $this->success($this->campaigns->liveTracking($request->user()->tenant_id, $campaign, $validated));
    }

    protected function campaignRules(bool $creating): array
    {
        $name = $creating ? ['required', 'string', 'max:150'] : ['nullable', 'string', 'max:150'];
        $type = $creating ? ['required', Rule::in(array_keys(HealthCampaign::CAMPAIGN_TYPES))] : ['nullable', Rule::in(array_keys(HealthCampaign::CAMPAIGN_TYPES))];
        $date = $creating ? ['required', 'date'] : ['nullable', 'date'];

        return [
            'name' => $name,
            'campaign_type' => $type,
            'description' => ['nullable', 'string'],
            'organizer_type' => ['nullable', Rule::in(array_keys(HealthCampaign::ORGANIZER_TYPES))],
            'organizer_name' => ['nullable', 'string', 'max:150'],
            'campaign_date' => $date,
            'start_time' => ['nullable', 'string', 'max:20'],
            'end_time' => ['nullable', 'string', 'max:20'],
            'venue' => ['nullable', 'string', 'max:200'],
            'target_group' => ['nullable', Rule::in(array_keys(HealthCampaign::TARGET_GROUPS))],
            'target_class_ids' => ['nullable', 'array'],
            'target_class_ids.*' => ['uuid'],
            'target_gender' => ['nullable', 'string', 'max:20'],
            'target_criteria' => ['nullable', 'array'],
            'expected_participants' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'doctor_name' => ['nullable', 'string', 'max:150'],
            'doctor_qualification' => ['nullable', 'string', 'max:255'],
            'health_worker_name' => ['nullable', 'string', 'max:150'],
            'service_organization' => ['nullable', 'string', 'max:200'],
            'required_equipment' => ['nullable', 'array'],
            'required_equipment.*' => ['string', 'max:200'],
            'required_medicines' => ['nullable', 'array'],
            'required_medicines.*' => ['string', 'max:200'],
            'consent_required' => ['nullable', 'boolean'],
            'budget_estimate' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'risks' => ['nullable', 'string'],
            'benefits' => ['nullable', 'string'],
            'consent_description' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ];
    }

    protected function participantFilterRules(): array
    {
        return [
            'participant_type' => ['nullable', Rule::in(array_keys(HealthCampaignParticipant::TYPES))],
            'consent_status' => ['nullable', Rule::in(array_keys(HealthCampaignParticipant::CONSENT_STATUSES))],
            'participation_status' => ['nullable', Rule::in(array_keys(HealthCampaignParticipant::PARTICIPATION_STATUSES))],
            'batch_group' => ['nullable', 'string', 'max:50'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'gender' => ['nullable', 'string', 'max:20'],
            'has_token' => ['nullable', 'boolean'],
            'checked_in' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
