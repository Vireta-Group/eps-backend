<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

trait InteractsWithHealth
{
    protected function healthError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }

    protected function ensureHealthTenant(Request $request, string $tenantId): void
    {
        if ($request->user()->tenant_id !== $tenantId) {
            abort(404);
        }
    }

    protected function isHealthAdmin(User $user): bool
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

    protected function canManageHealth(User $user): bool
    {
        if ($this->isHealthAdmin($user)) {
            return true;
        }

        if (in_array($user->user_type, ['staff', 'teacher', 'hr_manager'], true)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'school_nurse',
            'nurse',
            'medical_officer',
            'doctor',
            'visiting_doctor',
            'first_aid_officer',
            'class_teacher',
            'teacher',
            'department_head',
            'hr_manager',
            'counselor',
            'staff',
        ]);
    }

    protected function canBookAppointment(User $user): bool
    {
        if ($this->canManageHealth($user)) {
            return true;
        }

        if (in_array($user->user_type, ['student', 'parent'], true)) {
            return true;
        }

        return $this->userHasAnyRole($user, ['student', 'parent']);
    }

    protected function validationFailure(ValidationException $e): JsonResponse
    {
        $message = $e->getMessage();
        $lower = strtolower($message);
        $status = (str_contains($lower, 'permission') || str_contains($lower, 'not allowed'))
            ? 403
            : 422;

        return $this->healthError($message, $status, ['errors' => $e->errors()]);
    }
}
