<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\EmergencyDrill;
use App\Models\EmergencyDrillActionItem;
use App\Models\EmergencyDrillCertificate;
use App\Models\User;
use App\Services\Security\EmergencyDrillService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'Emergency drills: drill schedule with types/coordinator/observers/participating groups and announced/unannounced flag, 24-hour reminder notifications and scheduled command, drill execution start/complete/cancel with evacuation and assembly timings, post-drill evaluation with ratings/issues/time-vs-target variance, corrective action items with responsible persons/deadlines, drill history and trend, annual compliance (4+ completed drills including fire and evacuation), year comparison, printable authority submission report and drill completion/annual compliance certificates with print HTML.', weight: 116)]
class EmergencyDrillController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected EmergencyDrillService $drills
    ) {
    }

    protected function canAccessDrills(User $user): bool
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
            'school_admin',
            'principal',
            'vice_principal',
        ]);
    }

    protected function validationFailure(ValidationException $e): JsonResponse
    {
        $status = str_contains(strtolower($e->getMessage()), 'permission') ? 403 : 422;

        return $this->securityError($e->getMessage(), $status, ['errors' => $e->errors()]);
    }

    protected function drillValidationRules(bool $creating): array
    {
        return [
            'drill_type' => [$creating ? 'required' : 'sometimes', Rule::in(array_keys(EmergencyDrill::TYPES))],
            'title' => ['sometimes', 'nullable', 'string', 'max:150'],
            'scheduled_at' => [$creating ? 'required' : 'sometimes', 'date'],
            'is_announced' => ['sometimes', 'boolean'],
            'coordinator_id' => ['sometimes', 'nullable', 'uuid'],
            'coordinator_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'observers' => ['sometimes', 'nullable', 'array'],
            'expected_duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
            'participating_groups' => ['sometimes', 'nullable', 'array'],
            'participating_groups.*' => ['string', 'max:50'],
            'location' => ['sometimes', 'nullable', 'string', 'max:200'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ];
    }

    protected function filterValidationRules(): array
    {
        return [
            'drill_type' => ['nullable', Rule::in(array_keys(EmergencyDrill::TYPES))],
            'status' => ['nullable', Rule::in(EmergencyDrill::STATUSES)],
            'is_announced' => ['nullable', 'boolean'],
            'coordinator_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to access emergency drills.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->meta(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to view emergency drills.', 403);
        }

        $validated = $request->validate($this->filterValidationRules());
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->listDrills($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to schedule emergency drills.', 403);
        }

        $validated = $request->validate($this->drillValidationRules(true));

        try {
            $data = $this->drills->createDrill($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency drill scheduled.',
        ], 201);
    }

    public function show(Request $request, string $drill): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to view emergency drills.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->showDrill($request->user()->tenant_id, $drill),
        ]);
    }

    public function update(Request $request, string $drill): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update emergency drills.', 403);
        }

        $validated = $request->validate($this->drillValidationRules(false));

        try {
            $data = $this->drills->updateDrill($request->user()->tenant_id, $drill, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency drill updated.',
        ]);
    }

    public function destroy(Request $request, string $drill): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete emergency drills.', 403);
        }

        try {
            $data = $this->drills->deleteDrill($request->user()->tenant_id, $drill);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency drill deleted.',
        ]);
    }

    // ===== Reminder =====

    public function reminder(Request $request, string $drill): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to send drill reminders.', 403);
        }

        $validated = $request->validate([
            'message' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->drills->sendReminder($request->user()->tenant_id, $drill, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Drill reminder sent.',
        ]);
    }

    // ===== Execution =====

    public function start(Request $request, string $drill): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to start emergency drills.', 403);
        }

        try {
            $data = $this->drills->startDrill($request->user()->tenant_id, $drill, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency drill started.',
        ]);
    }

    public function complete(Request $request, string $drill): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to complete emergency drills.', 403);
        }

        $validated = $request->validate([
            'ended_at' => ['nullable', 'date'],
            'actual_duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'evacuation_time_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'assembly_completion_time_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'all_clear_signal_time_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'headcount_accuracy_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->drills->completeDrill($request->user()->tenant_id, $drill, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency drill completed.',
        ]);
    }

    public function cancel(Request $request, string $drill): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to cancel emergency drills.', 403);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string'],
            'reason' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->drills->cancelDrill($request->user()->tenant_id, $drill, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency drill cancelled.',
        ]);
    }

    // ===== Evaluation & Action Items =====

    public function evaluationSave(Request $request, string $drill): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to evaluate emergency drills.', 403);
        }

        $validated = $request->validate([
            'overall_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'target_evacuation_time_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'issues_observed' => ['nullable', 'array'],
            'issues_observed.*' => [Rule::in(array_keys(EmergencyDrill::ISSUES))],
            'protocol_compliance_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'areas_of_improvement' => ['nullable', 'string'],
            'recommendations' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->drills->saveEvaluation($request->user()->tenant_id, $drill, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Drill evaluation saved.',
        ]);
    }

    public function actionItemsStore(Request $request, string $drill): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to manage drill action items.', 403);
        }

        $validated = $request->validate([
            'action_item' => ['required', 'string'],
            'responsible_person' => ['nullable', 'string', 'max:150'],
            'responsible_user_id' => ['nullable', 'uuid'],
            'deadline' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(EmergencyDrillActionItem::STATUSES)],
            'evaluation_id' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->drills->createActionItem($request->user()->tenant_id, $drill, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Action item added.',
        ], 201);
    }

    public function actionItemsUpdate(Request $request, string $drill, string $item): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to manage drill action items.', 403);
        }

        $validated = $request->validate([
            'action_item' => ['sometimes', 'string'],
            'responsible_person' => ['sometimes', 'nullable', 'string', 'max:150'],
            'responsible_user_id' => ['sometimes', 'nullable', 'uuid'],
            'deadline' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', Rule::in(EmergencyDrillActionItem::STATUSES)],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        try {
            $data = $this->drills->updateActionItem($request->user()->tenant_id, $drill, $item, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Action item updated.',
        ]);
    }

    public function actionItemsDestroy(Request $request, string $drill, string $item): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to manage drill action items.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->deleteActionItem($request->user()->tenant_id, $drill, $item),
            'message' => 'Action item deleted.',
        ]);
    }

    // ===== History, Trend, Compliance & Reports =====

    public function history(Request $request): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to view drill history.', 403);
        }

        $validated = $request->validate($this->filterValidationRules());
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->history($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function trend(Request $request): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to view drill trends.', 403);
        }

        $validated = $request->validate([
            'years' => ['nullable', 'integer', 'min:2', 'max:10'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->trend($request->user()->tenant_id, isset($validated['years']) ? (int) $validated['years'] : 5),
        ]);
    }

    public function compliance(Request $request): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to view drill compliance.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->compliance($request->user()->tenant_id, isset($validated['year']) ? (int) $validated['year'] : null),
        ]);
    }

    public function yearComparison(Request $request): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to view drill year comparisons.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->yearComparison($request->user()->tenant_id, isset($validated['year']) ? (int) $validated['year'] : null),
        ]);
    }

    public function authorityReport(Request $request): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to view the drill authority report.', 403);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        try {
            $data = $this->drills->authorityReport($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    // ===== Certificates =====

    public function certificatesIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to view drill certificates.', 403);
        }

        $validated = $request->validate([
            'certificate_type' => ['nullable', Rule::in(array_keys(EmergencyDrillCertificate::TYPES))],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'drill_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->listCertificates($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function certificatesStore(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to generate drill certificates.', 403);
        }

        $validated = $request->validate([
            'certificate_type' => ['required', Rule::in(array_keys(EmergencyDrillCertificate::TYPES))],
            'drill_id' => ['nullable', 'uuid'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'title' => ['nullable', 'string', 'max:200'],
            'recipient_name' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->drills->generateCertificate($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Drill certificate generated.',
        ], 201);
    }

    public function certificatesShow(Request $request, string $certificate): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to view drill certificates.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->showCertificate($request->user()->tenant_id, $certificate),
        ]);
    }

    public function certificatePrint(Request $request, string $certificate): JsonResponse
    {
        if (! $this->canAccessDrills($request->user())) {
            return $this->securityError('You are not allowed to print drill certificates.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->drills->certificatePrint($request->user()->tenant_id, $certificate),
        ]);
    }
}
