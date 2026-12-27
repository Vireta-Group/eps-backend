<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

trait InteractsWithCertificates
{
    protected function certificateError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }

    protected function ensureCertificateTenant(Request $request, string $tenantId): void
    {
        if ($request->user()->tenant_id !== $tenantId) {
            abort(404);
        }
    }

    protected function isCertificateAdmin(User $user): bool
    {
        if (in_array($user->user_type, ['super_admin', 'tenant_admin', 'admin'], true)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'super_admin',
            'tenant_admin',
            'school_admin',
            'principal',
            'vice_principal',
            'admin',
        ]);
    }

    protected function canManageCertificates(User $user): bool
    {
        if ($this->isCertificateAdmin($user)) {
            return true;
        }

        if (in_array($user->user_type, ['staff', 'teacher', 'hr_manager'], true)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'teacher',
            'class_teacher',
            'exam_controller',
            'hr_manager',
            'event_coordinator',
            'coordinator',
            'counselor',
            'staff',
        ]);
    }

    protected function denyUnlessCertificateAdmin(Request $request, string $message): ?JsonResponse
    {
        if (! $this->isCertificateAdmin($request->user())) {
            return $this->certificateError($message, 403);
        }

        return null;
    }

    protected function denyUnlessCertificateStaff(Request $request, string $message = 'You are not allowed to access certificate management.'): ?JsonResponse
    {
        if (! $this->canManageCertificates($request->user())) {
            return $this->certificateError($message, 403);
        }

        return null;
    }

    protected function validationFailure(ValidationException $e): JsonResponse
    {
        $message = $e->getMessage();
        $lower = strtolower($message);
        $status = (str_contains($lower, 'permission') || str_contains($lower, 'not allowed') || str_contains($lower, 'not authorized'))
            ? 403
            : 422;

        return $this->certificateError($message, $status, ['errors' => $e->errors()]);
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
}
