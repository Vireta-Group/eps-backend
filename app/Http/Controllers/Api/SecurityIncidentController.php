<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\SecurityIncident;
use App\Models\SecurityIncidentEvidence;
use App\Models\SecurityIncidentFollowup;
use App\Models\User;
use App\Services\Security\SecurityIncidentService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'CCTV incident log and investigation: auto incident code, incident types/severity/status workflow, video clip reference, evidence upload with SHA-256 tamper hash and overlapping recording preservation, download/share with permission checks, investigator assignment, notes, follow-up actions, final report generation and incident analytics (trend, hotspot, type distribution, resolution time, repeat pattern, peak time).', weight: 116)]
class SecurityIncidentController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected SecurityIncidentService $incidents
    ) {
    }

    protected function canHandleIncidents(User $user): bool
    {
        if ($this->isSecurityAdmin($user)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'security_manager',
            'security_officer',
            'security_staff',
            'security_guard',
            'gate_staff',
        ]);
    }

    protected function validationFailure(ValidationException $e): JsonResponse
    {
        $status = str_contains(strtolower($e->getMessage()), 'permission') ? 403 : 422;

        return $this->securityError($e->getMessage(), $status, ['errors' => $e->errors()]);
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to view security incidents.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(SecurityIncident::STATUSES)],
            'incident_type' => ['nullable', Rule::in(array_keys(SecurityIncident::TYPES))],
            'severity' => ['nullable', Rule::in(SecurityIncident::SEVERITIES)],
            'camera_id' => ['nullable', 'uuid'],
            'investigator_id' => ['nullable', 'uuid'],
            'reported_by' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->incidents->listIncidents($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to create security incidents.', 403);
        }

        $validated = $request->validate([
            'occurred_at' => ['nullable', 'date'],
            'camera_id' => ['nullable', 'uuid'],
            'location' => ['nullable', 'string', 'max:255'],
            'incident_type' => ['required', Rule::in(array_keys(SecurityIncident::TYPES))],
            'custom_type' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'involved_person' => ['nullable', 'string', 'max:255'],
            'reported_by' => ['nullable', 'uuid'],
            'severity' => ['nullable', Rule::in(SecurityIncident::SEVERITIES)],
            'video_clip_start_at' => ['nullable', 'date'],
            'video_clip_end_at' => ['nullable', 'date'],
            'photo_evidence_url' => ['nullable', 'string', 'max:500'],
            'action_taken' => ['nullable', 'string'],
            'status' => ['nullable', Rule::in(SecurityIncident::STATUSES)],
            'resolution_notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->incidents->createIncident($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Security incident logged.',
        ], 201);
    }

    public function analytics(Request $request): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to view security incident analytics.', 403);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'camera_id' => ['nullable', 'uuid'],
            'severity' => ['nullable', Rule::in(SecurityIncident::SEVERITIES)],
            'incident_type' => ['nullable', Rule::in(array_keys(SecurityIncident::TYPES))],
            'status' => ['nullable', Rule::in(SecurityIncident::STATUSES)],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->incidents->analytics($request->user()->tenant_id, $validated),
        ]);
    }

    public function show(Request $request, string $incident): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to view security incidents.', 403);
        }

        $row = $this->incidents->findIncident($request->user()->tenant_id, $incident);

        return response()->json([
            'status' => 'success',
            'data' => $this->incidents->incidentPayload($row, true),
        ]);
    }

    public function update(Request $request, string $incident): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to update security incidents.', 403);
        }

        $validated = $request->validate([
            'occurred_at' => ['sometimes', 'nullable', 'date'],
            'camera_id' => ['sometimes', 'nullable', 'uuid'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'incident_type' => ['sometimes', 'required', Rule::in(array_keys(SecurityIncident::TYPES))],
            'custom_type' => ['sometimes', 'nullable', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string'],
            'involved_person' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reported_by' => ['sometimes', 'nullable', 'uuid'],
            'severity' => ['sometimes', 'required', Rule::in(SecurityIncident::SEVERITIES)],
            'video_clip_start_at' => ['sometimes', 'nullable', 'date'],
            'video_clip_end_at' => ['sometimes', 'nullable', 'date'],
            'photo_evidence_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'action_taken' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', 'required', Rule::in(SecurityIncident::STATUSES)],
            'resolution_notes' => ['sometimes', 'nullable', 'string'],
        ]);

        try {
            $data = $this->incidents->updateIncident($request->user()->tenant_id, $incident, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Security incident updated.',
        ]);
    }

    public function destroy(Request $request, string $incident): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to delete security incidents.', 403);
        }

        $this->incidents->deleteIncident($request->user()->tenant_id, $incident);

        return response()->json([
            'status' => 'success',
            'message' => 'Security incident deleted.',
        ]);
    }

    // ===== Investigation =====

    public function assignInvestigator(Request $request, string $incident): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to assign incident investigators.', 403);
        }

        $validated = $request->validate([
            'investigator_id' => ['required', 'uuid'],
        ]);

        try {
            $data = $this->incidents->assignInvestigator($request->user()->tenant_id, $incident, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Investigator assigned.',
        ]);
    }

    public function addNote(Request $request, string $incident): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to add investigation notes.', 403);
        }

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:5000'],
        ]);

        try {
            $data = $this->incidents->addNote($request->user()->tenant_id, $incident, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Investigation note added.',
        ], 201);
    }

    public function updateStatus(Request $request, string $incident): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to update incident investigation status.', 403);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(SecurityIncident::STATUSES)],
            'resolution_notes' => ['nullable', 'string'],
            'final_report' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->incidents->updateStatus($request->user()->tenant_id, $incident, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Incident status updated.',
        ]);
    }

    public function generateFinalReport(Request $request, string $incident): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to generate incident final reports.', 403);
        }

        $validated = $request->validate([
            'additional_notes' => ['nullable', 'string'],
            'conclusion' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->incidents->generateFinalReport($request->user()->tenant_id, $incident, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Incident final report generated.',
        ]);
    }

    // ===== Follow-up Actions =====

    public function followupsStore(Request $request, string $incident): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to add incident follow-up actions.', 403);
        }

        $validated = $request->validate([
            'action' => ['required', 'string', 'max:255'],
            'details' => ['nullable', 'string'],
            'assigned_to' => ['nullable', 'uuid'],
            'responsible_name' => ['nullable', 'string', 'max:150'],
            'due_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(SecurityIncidentFollowup::STATUSES)],
        ]);

        try {
            $data = $this->incidents->addFollowup($request->user()->tenant_id, $incident, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Follow-up action added.',
        ], 201);
    }

    public function followupsUpdate(Request $request, string $incident, string $followup): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to update incident follow-up actions.', 403);
        }

        $validated = $request->validate([
            'action' => ['sometimes', 'required', 'string', 'max:255'],
            'details' => ['sometimes', 'nullable', 'string'],
            'assigned_to' => ['sometimes', 'nullable', 'uuid'],
            'responsible_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'required', Rule::in(SecurityIncidentFollowup::STATUSES)],
        ]);

        try {
            $data = $this->incidents->updateFollowup($request->user()->tenant_id, $incident, $followup, $validated);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Follow-up action updated.',
        ]);
    }

    public function followupsDestroy(Request $request, string $incident, string $followup): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to delete incident follow-up actions.', 403);
        }

        $this->incidents->deleteFollowup($request->user()->tenant_id, $incident, $followup);

        return response()->json([
            'status' => 'success',
            'message' => 'Follow-up action deleted.',
        ]);
    }

    // ===== Evidence =====

    public function evidenceStore(Request $request, string $incident): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to add incident evidence.', 403);
        }

        $validated = $request->validate([
            'evidence_type' => ['nullable', Rule::in(array_keys(SecurityIncidentEvidence::TYPES))],
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'file_url' => ['nullable', 'string', 'max:500'],
            'camera_id' => ['nullable', 'uuid'],
            'clip_start_at' => ['nullable', 'date'],
            'clip_end_at' => ['nullable', 'date'],
        ]);

        try {
            $data = $this->incidents->addEvidence($request->user()->tenant_id, $incident, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Evidence added to incident.',
        ], 201);
    }

    public function videoClipMark(Request $request, string $incident): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to mark incident video clips.', 403);
        }

        $validated = $request->validate([
            'clip_start_at' => ['required', 'date'],
            'clip_end_at' => ['required', 'date'],
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'file_url' => ['nullable', 'string', 'max:500'],
            'camera_id' => ['nullable', 'uuid'],
        ]);

        try {
            $data = $this->incidents->markVideoClip($request->user()->tenant_id, $incident, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Video clip marked and preserved as evidence.',
        ], 201);
    }

    public function evidenceShare(Request $request, string $incident, string $evidence): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to share incident evidence.', 403);
        }

        $validated = $request->validate([
            'shared_with' => ['required', 'string', 'max:200'],
            'share_reference' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $data = $this->incidents->shareEvidence($request->user(), $incident, $evidence, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Evidence shared.',
        ]);
    }

    public function evidenceDownload(Request $request, string $incident, string $evidence): JsonResponse
    {
        if (! $this->canHandleIncidents($request->user())) {
            return $this->securityError('You are not allowed to download incident evidence.', 403);
        }

        try {
            $data = $this->incidents->downloadEvidence($request->user(), $incident, $evidence);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Evidence download authorized.',
        ]);
    }
}
