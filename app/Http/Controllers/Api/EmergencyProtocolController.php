<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\EmergencyProtocol;
use App\Models\User;
use App\Services\Security\EmergencyProtocolService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'Emergency protocols: trigger conditions, immediate actions, step-by-step instructions, responsible persons, communication chain, assembly points, evacuation routes, resource locations, external contacts, recovery procedures and post-incident reporting, auto protocol codes, version bump/archive snapshots, publish workflow, 6-month review tracking, staff acknowledgements and printable quick reference cards/posters/offline guides in Bangla and English.', weight: 116)]
class EmergencyProtocolController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected EmergencyProtocolService $protocols
    ) {
    }

    protected function canAccessProtocols(User $user): bool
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

    protected function protocolValidationRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'emergency_type_id' => [$required, 'uuid'],
            'protocol_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'name' => [$required, 'string', 'max:150'],
            'status' => ['sometimes', Rule::in(EmergencyProtocol::STATUSES)],
            'trigger_conditions' => ['sometimes', 'nullable', 'string'],
            'immediate_actions' => ['sometimes', 'nullable', 'string'],
            'steps' => ['sometimes', 'nullable', 'array'],
            'responsible_persons' => ['sometimes', 'nullable', 'array'],
            'communication_chain' => ['sometimes', 'nullable', 'array'],
            'assembly_points' => ['sometimes', 'nullable', 'array'],
            'evacuation_routes' => ['sometimes', 'nullable', 'array'],
            'resource_locations' => ['sometimes', 'nullable', 'array'],
            'external_contacts' => ['sometimes', 'nullable', 'array'],
            'recovery_procedures' => ['sometimes', 'nullable', 'string'],
            'post_incident_reporting' => ['sometimes', 'nullable', 'string'],
            'last_reviewed_date' => ['sometimes', 'nullable', 'date'],
            'change_summary' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if (! $this->canAccessProtocols($request->user())) {
            return $this->securityError('You are not allowed to access emergency protocols.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->protocols->meta($request->user()->tenant_id),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->canAccessProtocols($request->user())) {
            return $this->securityError('You are not allowed to view emergency protocols.', 403);
        }

        $validated = $request->validate([
            'emergency_type_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(EmergencyProtocol::STATUSES)],
            'review_overdue' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->protocols->listProtocols($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to create emergency protocols.', 403);
        }

        $validated = $request->validate($this->protocolValidationRules(true));

        try {
            $data = $this->protocols->createProtocol($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency protocol created.',
        ], 201);
    }

    public function show(Request $request, string $protocol): JsonResponse
    {
        if (! $this->canAccessProtocols($request->user())) {
            return $this->securityError('You are not allowed to view emergency protocols.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->protocols->showProtocol($request->user()->tenant_id, $protocol),
        ]);
    }

    public function update(Request $request, string $protocol): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update emergency protocols.', 403);
        }

        $validated = $request->validate($this->protocolValidationRules(false));

        try {
            $data = $this->protocols->updateProtocol($request->user()->tenant_id, $protocol, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency protocol updated.',
        ]);
    }

    public function publish(Request $request, string $protocol): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to publish emergency protocols.', 403);
        }

        try {
            $data = $this->protocols->publishProtocol($request->user()->tenant_id, $protocol, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency protocol published.',
        ]);
    }

    public function destroy(Request $request, string $protocol): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete emergency protocols.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->protocols->deleteProtocol($request->user()->tenant_id, $protocol),
            'message' => 'Emergency protocol deleted.',
        ]);
    }

    public function versions(Request $request, string $protocol): JsonResponse
    {
        if (! $this->canAccessProtocols($request->user())) {
            return $this->securityError('You are not allowed to view protocol versions.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->protocols->versions($request->user()->tenant_id, $protocol),
        ]);
    }

    public function review(Request $request, string $protocol): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to review emergency protocols.', 403);
        }

        $validated = $request->validate([
            'last_reviewed_date' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->protocols->reviewProtocol($request->user()->tenant_id, $protocol, $validated, $request->user()),
            'message' => 'Emergency protocol review recorded.',
        ]);
    }

    public function acknowledgements(Request $request, string $protocol): JsonResponse
    {
        if (! $this->canAccessProtocols($request->user())) {
            return $this->securityError('You are not allowed to view protocol acknowledgements.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->protocols->acknowledgements($request->user()->tenant_id, $protocol),
        ]);
    }

    public function acknowledge(Request $request, string $protocol): JsonResponse
    {
        if (in_array($request->user()->user_type, ['student', 'parent'], true)) {
            return $this->securityError('You are not allowed to acknowledge emergency protocols.', 403);
        }

        try {
            $data = $this->protocols->acknowledge($request->user()->tenant_id, $protocol, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Protocol acknowledged.',
        ]);
    }

    public function quickReference(Request $request, string $protocol): JsonResponse
    {
        if (! $this->canAccessProtocols($request->user())) {
            return $this->securityError('You are not allowed to view protocol quick references.', 403);
        }

        $validated = $request->validate([
            'format' => ['nullable', Rule::in(array_keys(EmergencyProtocolService::QUICK_REFERENCE_FORMATS))],
            'language' => ['nullable', Rule::in(array_keys(EmergencyProtocolService::LANGUAGES))],
        ]);

        try {
            $data = $this->protocols->quickReference(
                $request->user()->tenant_id,
                $protocol,
                $validated['format'] ?? 'card',
                $validated['language'] ?? 'en'
            );
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }
}
