<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

trait InteractsWithAlumni
{
    protected function alumniError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }

    protected function isAlumniAdmin(User $user): bool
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

    protected function canManageAlumni(User $user): bool
    {
        if ($this->isAlumniAdmin($user)) {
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

    protected function denyUnlessAlumniAdmin(Request $request, string $message = 'You are not allowed to perform this alumni management action.'): ?JsonResponse
    {
        if (! $this->isAlumniAdmin($request->user())) {
            return $this->alumniError($message, 403);
        }

        return null;
    }

    protected function denyUnlessAlumniStaff(Request $request, string $message = 'You are not allowed to access alumni management.'): ?JsonResponse
    {
        if (! $this->canManageAlumni($request->user())) {
            return $this->alumniError($message, 403);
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

        return $this->alumniError($message, $status, ['errors' => $e->errors()]);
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

    protected function perPage(Request $request, int $default = 25, int $max = 100): int
    {
        $perPage = (int) $request->input('per_page', $default);

        return max(1, min($max, $perPage));
    }
}
