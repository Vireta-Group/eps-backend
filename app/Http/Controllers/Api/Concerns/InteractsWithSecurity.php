<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\SecurityGatePass;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait InteractsWithSecurity
{
    protected function securityError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }

    protected function ensureSecurityTenant(Request $request, string $tenantId): void
    {
        if ($request->user()->tenant_id !== $tenantId) {
            abort(404);
        }
    }

    protected function isSecurityAdmin(User $user): bool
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

    protected function canManageSecurity(User $user): bool
    {
        if ($this->isSecurityAdmin($user)) {
            return true;
        }

        if (in_array($user->user_type, ['staff', 'teacher', 'hr_manager', 'accountant', 'librarian'], true)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'security_manager',
            'security_officer',
            'security_guard',
            'gate_staff',
            'security_staff',
            'class_teacher',
            'teacher',
            'department_head',
            'hr_manager',
            'staff',
            'counselor',
        ]);
    }

    protected function canApproveGatePass(User $user, SecurityGatePass $pass): bool
    {
        if ($this->isSecurityAdmin($user)) {
            return true;
        }

        if ($pass->holder_type === 'student') {
            if (in_array($user->user_type, ['teacher', 'staff'], true)) {
                return true;
            }

            return $this->userHasAnyRole($user, [
                'teacher',
                'class_teacher',
                'principal',
                'vice_principal',
                'department_head',
            ]);
        }

        if ($pass->holder_type === 'staff') {
            return $this->userHasAnyRole($user, [
                'department_head',
                'hr_manager',
                'principal',
                'vice_principal',
            ]);
        }

        return false;
    }
}
