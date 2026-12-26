<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthCampaignFollowup;
use App\Models\HealthCampaignParentCommunication;
use App\Models\HealthCampaignResult;
use App\Services\Health\HealthCampaignResultService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 4: Health Campaign Results, Follow-ups, Certificates & Parent Communication - result recording per service type (vaccination/eye/dental/general/deworming/nutrition/blood group/hemoglobin/blood sugar/height-weight/BMI), bulk CSV template and import with error report, campaign summary report (vaccination/eye/dental/nutrition coverage, class-wise and gender analysis), abnormal/deferred/absent follow-up auto-identification, follow-up tracking with priority/due dates/outcome and parent notification, certificate generation/bulk/print/download/parent send, parent letters for abnormal results with response tracking and meeting scheduling.')]
class HealthCampaignResultController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthCampaignResultService $results
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access health campaign results.', 403);
        }

        return null;
    }

    protected function denyUnlessHealthStaffOrLinkedParent(Request $request, ?string $studentId, string $message): ?JsonResponse
    {
        $user = $request->user();
        if ($this->canManageHealth($user)) {
            return null;
        }
        if ($studentId && $this->results->parentCanAccessStudent($user, $studentId)) {
            return null;
        }

        return $this->healthError($message, 403);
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

    // ===== Results =====

    public function resultsIndex(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'service_type' => ['nullable', Rule::in(array_keys(HealthCampaignResult::SERVICE_TYPES))],
            'findings_status' => ['nullable', Rule::in(array_keys(HealthCampaignResult::FINDINGS_STATUSES))],
            'action_required' => ['nullable', Rule::in(array_keys(HealthCampaignResult::ACTION_REQUIRED))],
            'class_name' => ['nullable', 'string', 'max:100'],
            'gender' => ['nullable', 'string', 'max:20'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->results->listResults(
            $request->user()->tenant_id,
            $campaign,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function resultsStore(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $rules = $this->resultRules();
        $rules['participant_id'] = ['required', 'uuid'];
        $validated = $request->validate($rules);

        return $this->attempt(
            fn () => $this->results->recordResult($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Campaign result recorded.',
            201
        );
    }

    public function resultsShow(Request $request, string $result): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->results->showResult($request->user()->tenant_id, $result));
    }

    public function resultsUpdate(Request $request, string $result): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->resultRules());

        return $this->attempt(
            fn () => $this->results->updateResult($request->user()->tenant_id, $result, $validated, $request->user()),
            'Campaign result updated.'
        );
    }

    public function resultsDestroy(Request $request, string $result): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->results->deleteResult($request->user()->tenant_id, $result),
            'Campaign result deleted.'
        );
    }

    public function resultTemplate(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->results->bulkTemplate($request->user()->tenant_id, $campaign));
    }

    public function resultBulkImport(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'csv' => ['nullable', 'string'],
            'rows' => ['nullable', 'array'],
        ]);

        return $this->attempt(
            fn () => $this->results->bulkImport($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Bulk result import processed.'
        );
    }

    public function campaignReport(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->results->campaignReport($request->user()->tenant_id, $campaign)
        );
    }

    // ===== Follow-ups =====

    public function autoIdentifyFollowups(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->results->autoIdentifyFollowups($request->user()->tenant_id),
            'Follow-up auto-identification completed.'
        );
    }

    public function followupsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'campaign_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::STATUSES))],
            'priority' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::PRIORITIES))],
            'followup_type' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::FOLLOWUP_TYPES))],
            'trigger_reason' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::TRIGGER_REASONS))],
            'assigned_to' => ['nullable', 'string', 'max:64'],
            'student_id' => ['nullable', 'string', 'max:64'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'overdue' => ['nullable', 'boolean'],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->results->listFollowups(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function followupDashboard(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'campaign_id' => ['nullable', 'uuid'],
        ]);

        return $this->success($this->results->followupDashboard($request->user()->tenant_id, $validated));
    }

    public function followupsShow(Request $request, string $followup): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->results->showFollowup($request->user()->tenant_id, $followup));
    }

    public function followupsStore(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'participant_id' => ['nullable', 'uuid'],
            'student_id' => ['nullable', 'string', 'max:64'],
            'followup_type' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::FOLLOWUP_TYPES))],
            'priority' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::PRIORITIES))],
            'trigger_reason' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::TRIGGER_REASONS))],
            'description' => ['nullable', 'string'],
            'assigned_to' => ['nullable', 'string', 'max:64'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        return $this->attempt(
            fn () => $this->results->createFollowup($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Follow-up created.',
            201
        );
    }

    public function followupsUpdate(Request $request, string $followup): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'followup_type' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::FOLLOWUP_TYPES))],
            'priority' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::PRIORITIES))],
            'trigger_reason' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::TRIGGER_REASONS))],
            'description' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'assigned_to' => ['nullable', 'string', 'max:64'],
            'due_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(array_keys(HealthCampaignFollowup::STATUSES))],
            'outcome' => ['nullable', 'string'],
        ]);

        return $this->attempt(
            fn () => $this->results->updateFollowup($request->user()->tenant_id, $followup, $validated, $request->user()),
            'Follow-up updated.'
        );
    }

    public function followupsDestroy(Request $request, string $followup): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->results->deleteFollowup($request->user()->tenant_id, $followup),
            'Follow-up deleted.'
        );
    }

    public function followupNotifyParent(Request $request, string $followup): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->results->notifyFollowupParent($request->user()->tenant_id, $followup, $request->user()),
            'Follow-up notification sent to parent.'
        );
    }

    // ===== Certificates =====

    public function certificatesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'campaign_id' => ['nullable', 'uuid'],
            'student_id' => ['nullable', 'uuid'],
            'recipient_type' => ['nullable', 'string', 'max:30'],
            'findings_status' => ['nullable', Rule::in(array_keys(HealthCampaignResult::FINDINGS_STATUSES))],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->results->listCertificates(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function certificateShow(Request $request, string $certificate): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->results->showCertificate($request->user()->tenant_id, $certificate));
    }

    public function certificateGenerate(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'participant_id' => ['required', 'uuid'],
            'authority_name' => ['nullable', 'string', 'max:150'],
            'authority_designation' => ['nullable', 'string', 'max:150'],
            'authority_signature' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
        ]);

        return $this->attempt(
            fn () => $this->results->generateCertificate($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Campaign certificate generated.',
            201
        );
    }

    public function certificatesBulkGenerate(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'participant_ids' => ['nullable', 'array'],
            'participant_ids.*' => ['uuid'],
            'authority_name' => ['nullable', 'string', 'max:150'],
            'authority_designation' => ['nullable', 'string', 'max:150'],
            'authority_signature' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
        ]);

        return $this->attempt(
            fn () => $this->results->bulkGenerateCertificates($request->user()->tenant_id, $campaign, $validated, $request->user()),
            'Bulk certificate generation completed.'
        );
    }

    public function certificatePrint(Request $request, string $certificate): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->results->certificatePrint($request->user()->tenant_id, $certificate));
    }

    public function certificateDownload(Request $request, string $certificate): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        try {
            $meta = $this->results->showCertificate($tenantId, $certificate);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }
        if ($denied = $this->denyUnlessHealthStaffOrLinkedParent(
            $request,
            $meta['student_id'] ?? null,
            'You are not allowed to download this certificate.'
        )) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->results->certificateDownload($tenantId, $certificate)
        );
    }

    public function certificateSendParent(Request $request, string $certificate): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->results->sendCertificateToParent($request->user()->tenant_id, $certificate, $request->user()),
            'Certificate sent to parent.'
        );
    }

    // ===== Parent Communication =====

    public function parentCommunicationsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'campaign_id' => ['nullable', 'uuid'],
            'response_status' => ['nullable', Rule::in(array_keys(HealthCampaignParentCommunication::RESPONSE_STATUSES))],
            'letter_type' => ['nullable', Rule::in(array_keys(HealthCampaignParentCommunication::LETTER_TYPES))],
            'student_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->results->listParentCommunications(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function parentCommunicationShow(Request $request, string $communication): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->results->showParentCommunication($request->user()->tenant_id, $communication));
    }

    public function parentCommunicationGenerate(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'participant_id' => ['required', 'uuid'],
            'followup_id' => ['nullable', 'uuid'],
            'letter_type' => ['nullable', Rule::in(array_keys(HealthCampaignParentCommunication::LETTER_TYPES))],
            'parent_name' => ['nullable', 'string', 'max:150'],
            'findings_summary' => ['nullable', 'string'],
            'recommended_action' => ['nullable', 'string'],
            'doctor_suggestion' => ['nullable', 'string'],
            'follow_up_instruction' => ['nullable', 'string'],
            'authority_name' => ['nullable', 'string', 'max:150'],
            'authority_designation' => ['nullable', 'string', 'max:150'],
            'school_contact' => ['nullable', 'string', 'max:100'],
            'force' => ['nullable', 'boolean'],
        ]);
        $participantId = $validated['participant_id'];
        $data = $validated;
        unset($data['participant_id']);

        return $this->attempt(
            fn () => $this->results->generateParentLetter($request->user()->tenant_id, $campaign, $participantId, $data, $request->user()),
            'Parent communication letter generated.',
            201
        );
    }

    public function parentCommunicationNotify(Request $request, string $communication): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->results->notifyParentCommunication($request->user()->tenant_id, $communication, $request->user()),
            'Parent communication notification sent.'
        );
    }

    public function parentCommunicationRespond(Request $request, string $communication): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        try {
            $meta = $this->results->showParentCommunication($tenantId, $communication);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }
        if ($denied = $this->denyUnlessHealthStaffOrLinkedParent(
            $request,
            $meta['student_id'] ?? null,
            'You are not allowed to respond to this parent communication.'
        )) {
            return $denied;
        }

        $validated = $request->validate([
            'response_status' => ['required', Rule::in(['acknowledged', 'meeting_requested', 'declined', 'concerned'])],
            'response_notes' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'meeting_at' => ['nullable', 'date'],
            'meeting_scheduled_at' => ['nullable', 'date'],
            'meeting_notes' => ['nullable', 'string'],
        ]);

        return $this->attempt(
            fn () => $this->results->respondParentCommunication($tenantId, $communication, $validated, $request->user()),
            'Parent response recorded.'
        );
    }

    public function parentCommunicationScheduleMeeting(Request $request, string $communication): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'meeting_at' => ['required_without:meeting_scheduled_at', 'nullable', 'date'],
            'meeting_scheduled_at' => ['required_without:meeting_at', 'nullable', 'date'],
            'meeting_notes' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        return $this->attempt(
            fn () => $this->results->scheduleFollowupMeeting($request->user()->tenant_id, $communication, $validated, $request->user()),
            'Follow-up meeting scheduled.'
        );
    }

    protected function resultRules(): array
    {
        return [
            'service_type' => ['nullable', Rule::in(array_keys(HealthCampaignResult::SERVICE_TYPES))],
            'service_received' => ['nullable', 'string', 'max:255'],
            'vaccine_name' => ['nullable', 'string', 'max:150'],
            'dose_number' => ['nullable'],
            'batch_number' => ['nullable', 'string', 'max:100'],
            'vaccine_expiry_date' => ['nullable', 'date'],
            'checkup_type' => ['nullable', 'string', 'max:150'],
            'test_performed' => ['nullable', 'string', 'max:255'],
            'visual_acuity_right' => ['nullable', 'string', 'max:60'],
            'visual_acuity_left' => ['nullable', 'string', 'max:60'],
            'color_vision' => ['nullable', 'string', 'max:60'],
            'dental_cavity' => ['nullable', 'string', 'max:150'],
            'dental_alignment' => ['nullable', 'string', 'max:150'],
            'gum_health' => ['nullable', 'string', 'max:150'],
            'blood_group' => ['nullable', 'string', 'max:20'],
            'hemoglobin' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'blood_sugar' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'height_cm' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'bmi' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'bmi_status' => ['nullable', 'string', 'max:30'],
            'findings_status' => ['nullable', Rule::in(array_keys(HealthCampaignResult::FINDINGS_STATUSES))],
            'findings_details' => ['nullable', 'string'],
            'action_required' => ['nullable', Rule::in(array_keys(HealthCampaignResult::ACTION_REQUIRED))],
            'measurements' => ['nullable', 'array'],
            'notes' => ['nullable', 'string'],
        ];
    }
}
