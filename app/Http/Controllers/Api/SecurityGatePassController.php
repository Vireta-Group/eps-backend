<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\SecurityGateLog;
use App\Models\SecurityGatePass;
use App\Services\Security\SecurityGatePassService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'Gate pass management: student, staff and visitor gate passes, request/approve/reject/issue/cancel workflow, QR token verification, overdue expiry, pass usage at gate and printable pass document with QR code and school seal.', weight: 116)]
class SecurityGatePassController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected SecurityGatePassService $passes
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view gate passes.', 403);
        }

        $validated = $request->validate([
            'holder_type' => ['nullable', Rule::in(SecurityGatePass::HOLDER_TYPES)],
            'holder_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(SecurityGatePass::STATUSES)],
            'pass_type' => ['nullable', 'string', 'max:40'],
            'is_reentry' => ['nullable', 'boolean'],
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
            'data' => $this->passes->listPasses($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to create gate passes.', 403);
        }

        $validated = $request->validate([
            'holder_type' => ['required', Rule::in(SecurityGatePass::HOLDER_TYPES)],
            'pass_type' => ['required', 'string', 'max:40'],
            'purpose' => ['required', 'string'],
            'holder_id' => ['nullable', 'string', 'max:100'],
            'holder_code' => ['nullable', 'string', 'max:60'],
            'code' => ['nullable', 'string', 'max:100'],
            'staff_type' => ['nullable', Rule::in(['teacher', 'employee'])],
            'staff_id' => ['nullable', 'string', 'max:100'],
            'student_id' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'uuid'],
            'holder_name' => ['nullable', 'string', 'max:150'],
            'name' => ['nullable', 'string', 'max:150'],
            'organization' => ['nullable', 'string', 'max:150'],
            'department' => ['nullable', 'string', 'max:150'],
            'holder_photo_url' => ['nullable', 'string', 'max:500'],
            'exit_time' => ['nullable', 'date'],
            'expected_return_time' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'is_reentry' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
            'recipient_phone' => ['nullable', 'string', 'max:20'],
            'recipient_email' => ['nullable', 'email', 'max:150'],
        ]);

        try {
            $result = $this->passes->createPass($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Gate pass request created.',
        ], 201);
    }

    public function verifyToken(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to verify gate pass QR codes.', 403);
        }

        $validated = $request->validate([
            'qr_token' => ['required', 'string', 'max:100'],
        ]);

        try {
            $result = $this->passes->verifyToken($request->user()->tenant_id, $validated['qr_token']);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }

    public function expireOverdue(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to expire gate passes.', 403);
        }

        $result = $this->passes->expireOverduePasses($request->user()->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'],
        ]);
    }

    public function show(Request $request, SecurityGatePass $pass): JsonResponse
    {
        $this->ensureSecurityTenant($request, $pass->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view gate passes.', 403);
        }

        $pass = $this->passes->findPass($request->user()->tenant_id, $pass->id);

        return response()->json([
            'status' => 'success',
            'data' => $this->passes->payload($pass, true),
        ]);
    }

    public function approve(Request $request, SecurityGatePass $pass): JsonResponse
    {
        $this->ensureSecurityTenant($request, $pass->tenant_id);

        if (! $this->canApproveGatePass($request->user(), $pass)) {
            return $this->securityError('You are not allowed to approve this gate pass.', 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->passes->approvePass($pass, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Gate pass approved.',
        ]);
    }

    public function reject(Request $request, SecurityGatePass $pass): JsonResponse
    {
        $this->ensureSecurityTenant($request, $pass->tenant_id);

        if (! $this->canApproveGatePass($request->user(), $pass)) {
            return $this->securityError('You are not allowed to reject this gate pass.', 403);
        }

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string'],
        ]);

        try {
            $result = $this->passes->rejectPass($pass, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Gate pass rejected.',
        ]);
    }

    public function issue(Request $request, SecurityGatePass $pass): JsonResponse
    {
        $this->ensureSecurityTenant($request, $pass->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to issue gate passes.', 403);
        }

        $validated = $request->validate([
            'expires_at' => ['nullable', 'date'],
            'recipient_phone' => ['nullable', 'string', 'max:20'],
            'recipient_email' => ['nullable', 'email', 'max:150'],
        ]);

        try {
            $result = $this->passes->issuePass($pass, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Gate pass issued.',
        ]);
    }

    public function cancel(Request $request, SecurityGatePass $pass): JsonResponse
    {
        $this->ensureSecurityTenant($request, $pass->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to cancel gate passes.', 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->passes->cancelPass($pass, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Gate pass cancelled.',
        ]);
    }

    public function use(Request $request, SecurityGatePass $pass): JsonResponse
    {
        $this->ensureSecurityTenant($request, $pass->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to use gate passes.', 403);
        }

        $validated = $request->validate([
            'log_type' => ['nullable', Rule::in(['entry', 'exit'])],
            'gate_id' => ['nullable', 'uuid'],
            'method' => ['nullable', Rule::in(SecurityGateLog::METHODS)],
            'occurred_at' => ['nullable', 'date'],
            'reason' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'left_by_bus' => ['nullable', 'boolean'],
            'picked_by_parent' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->passes->usePass($pass, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'message' => $result['message'] ?? 'Gate pass used.',
        ]);
    }

    public function print(Request $request, SecurityGatePass $pass): JsonResponse
    {
        $this->ensureSecurityTenant($request, $pass->tenant_id);

        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to print gate passes.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->passes->printPass($pass),
        ]);
    }
}
