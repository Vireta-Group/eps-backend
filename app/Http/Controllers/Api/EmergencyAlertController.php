<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\EmergencyAlert;
use App\Models\EmergencyAlertAcknowledgement;
use App\Models\EmergencyType;
use App\Models\User;
use App\Services\Security\EmergencyAlertService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'Emergency alert system: configurable emergency types (fire, medical, security threat, natural disaster, power failure, gas leak, intruder, chemical hazard, custom) with color/sound/escalation/protocol/template, one-click targeted alerts with App push/SMS/PA system/digital signage/email/WhatsApp channels, live alert updates, false alarm cancellation, all clear, staff safe/need-help acknowledgement dashboard, missing-person follow-up reminders and acknowledgement statistics.', weight: 116)]
class EmergencyAlertController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected EmergencyAlertService $alerts
    ) {
    }

    protected function canAccessEmergency(User $user): bool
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

    protected function typeValidationRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:100'],
            'code' => ['sometimes', 'nullable', 'string', 'max:50'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:150'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:20'],
            'color_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'alert_sound' => ['sometimes', 'nullable', 'string', 'max:150'],
            'default_protocol_id' => ['sometimes', 'nullable', 'uuid'],
            'notification_template' => ['sometimes', 'nullable', 'string'],
            'escalation_level' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:5'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ];
    }

    // ===== Meta & Dashboard =====

    public function meta(Request $request): JsonResponse
    {
        if (! $this->canAccessEmergency($request->user())) {
            return $this->securityError('You are not allowed to access emergency management.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->alerts->meta($request->user()->tenant_id),
        ]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        if (! $this->canAccessEmergency($request->user())) {
            return $this->securityError('You are not allowed to view emergency alerts.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->alerts->dashboard($request->user()->tenant_id),
        ]);
    }

    // ===== Emergency Types =====

    public function typesIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessEmergency($request->user())) {
            return $this->securityError('You are not allowed to view emergency types.', 403);
        }

        $validated = $request->validate([
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->alerts->listTypes($request->user()->tenant_id, $validated),
        ]);
    }

    public function typesStore(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to create emergency types.', 403);
        }

        $validated = $request->validate($this->typeValidationRules(true));

        try {
            $data = $this->alerts->createType($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency type created.',
        ], 201);
    }

    public function typesShow(Request $request, string $type): JsonResponse
    {
        if (! $this->canAccessEmergency($request->user())) {
            return $this->securityError('You are not allowed to view emergency types.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->alerts->showType($request->user()->tenant_id, $type),
        ]);
    }

    public function typesUpdate(Request $request, string $type): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update emergency types.', 403);
        }

        $validated = $request->validate($this->typeValidationRules(false));

        try {
            $data = $this->alerts->updateType($request->user()->tenant_id, $type, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency type updated.',
        ]);
    }

    public function typesDestroy(Request $request, string $type): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete emergency types.', 403);
        }

        try {
            $data = $this->alerts->deleteType($request->user()->tenant_id, $type, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency type deleted.',
        ]);
    }

    // ===== Alerts =====

    public function alertsIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessEmergency($request->user())) {
            return $this->securityError('You are not allowed to view emergency alerts.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EmergencyAlert::STATUSES)],
            'emergency_type_id' => ['nullable', 'uuid'],
            'emergency_type_code' => ['nullable', 'string', 'max:50'],
            'target_type' => ['nullable', Rule::in(array_keys(EmergencyAlert::TARGET_TYPES))],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'with_ack' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->alerts->listAlerts($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function alertsStore(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to issue emergency alerts.', 403);
        }

        $validated = $request->validate([
            'emergency_type_id' => ['nullable', 'uuid'],
            'emergency_type_code' => ['nullable', 'string', 'max:50'],
            'protocol_id' => ['nullable', 'uuid'],
            'title' => ['nullable', 'string', 'max:200'],
            'location' => ['nullable', 'string', 'max:200'],
            'instructions' => ['nullable', 'string'],
            'assembly_point' => ['nullable', 'string', 'max:250'],
            'update_link' => ['nullable', 'string', 'max:500'],
            'channels' => ['nullable', 'array'],
            'channels.*' => [Rule::in(array_keys(EmergencyAlert::CHANNELS))],
            'emergency_contact_numbers' => ['nullable', 'array'],
            'emergency_contact_numbers.*.name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_numbers.*.phone' => ['nullable', 'string', 'max:40'],
            'target_type' => ['nullable', Rule::in(array_keys(EmergencyAlert::TARGET_TYPES))],
            'target_building' => ['nullable', 'string', 'max:150'],
            'target_user_ids' => ['nullable', 'array'],
            'target_user_ids.*' => ['uuid'],
            'pa_system_enabled' => ['nullable', 'boolean'],
            'digital_signage_enabled' => ['nullable', 'boolean'],
            'digital_signage_message' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->alerts->createAlert($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency alert issued.',
        ], 201);
    }

    public function alertsShow(Request $request, string $alert): JsonResponse
    {
        if (! $this->canAccessEmergency($request->user())) {
            return $this->securityError('You are not allowed to view emergency alerts.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->alerts->showAlert($request->user()->tenant_id, $alert),
        ]);
    }

    public function alertsCancel(Request $request, string $alert): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to cancel emergency alerts.', 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'message' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->alerts->cancelAlert($request->user()->tenant_id, $alert, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency alert cancelled.',
        ]);
    }

    public function alertsStatusUpdate(Request $request, string $alert): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to send emergency status updates.', 403);
        }

        $validated = $request->validate([
            'message' => ['required', 'string'],
            'channels' => ['nullable', 'array'],
            'channels.*' => [Rule::in(array_keys(EmergencyAlert::CHANNELS))],
        ]);

        try {
            $data = $this->alerts->statusUpdate($request->user()->tenant_id, $alert, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency status update sent.',
        ]);
    }

    public function alertsAllClear(Request $request, string $alert): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to send an all clear.', 403);
        }

        $validated = $request->validate([
            'message' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->alerts->allClear($request->user()->tenant_id, $alert, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'All clear alert sent.',
        ]);
    }

    public function alertsAcknowledgementDashboard(Request $request, string $alert): JsonResponse
    {
        if (! $this->canAccessEmergency($request->user())) {
            return $this->securityError('You are not allowed to view alert acknowledgements.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->alerts->acknowledgementDashboard($request->user()->tenant_id, $alert),
        ]);
    }

    public function alertsAcknowledge(Request $request, string $alert): JsonResponse
    {
        if (in_array($request->user()->user_type, ['student', 'parent'], true)) {
            return $this->securityError('You are not allowed to acknowledge emergency alerts.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EmergencyAlertAcknowledgement::STATUSES)],
            'message' => ['nullable', 'string'],
            'location' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $data = $this->alerts->acknowledge($request->user()->tenant_id, $alert, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Acknowledgement recorded.',
        ]);
    }

    public function alertsFollowupReminder(Request $request, string $alert): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to send acknowledgement follow-up reminders.', 403);
        }

        $validated = $request->validate([
            'message' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->alerts->sendFollowupReminder($request->user()->tenant_id, $alert, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Acknowledgement follow-up reminder sent.',
        ]);
    }

    public function alertsAckStats(Request $request): JsonResponse
    {
        if (! $this->canAccessEmergency($request->user())) {
            return $this->securityError('You are not allowed to view acknowledgement statistics.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->alerts->ackStatsForDashboard($request->user()->tenant_id),
        ]);
    }
}
