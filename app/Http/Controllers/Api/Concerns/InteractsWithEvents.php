<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait InteractsWithEvents
{
    protected function eventError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }

    protected function ensureEventTenant(Request $request, string $tenantId): void
    {
        if ($request->user()->tenant_id !== $tenantId) {
            abort(404);
        }
    }

    protected function isEventAdmin(User $user): bool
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

    protected function canManageEvents(User $user): bool
    {
        if ($this->isEventAdmin($user)) {
            return true;
        }

        if (in_array($user->user_type, ['staff', 'teacher', 'accountant', 'librarian'], true)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'teacher',
            'event_manager',
            'event_coordinator',
            'department_head',
            'staff',
            'librarian',
            'accountant',
            'counselor',
        ]);
    }

    protected function canReviewAsDepartmentHead(User $user): bool
    {
        if ($this->isEventAdmin($user)) {
            return true;
        }

        return $this->userHasAnyRole($user, ['department_head', 'event_manager']);
    }

    protected function canFinalApproveEvent(User $user): bool
    {
        if (in_array($user->user_type, ['super_admin', 'tenant_admin'], true)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'principal',
            'super_admin',
            'tenant_admin',
        ]);
    }
}
