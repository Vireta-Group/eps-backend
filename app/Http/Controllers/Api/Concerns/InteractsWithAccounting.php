<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait InteractsWithAccounting
{
    protected function accountingError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }

    protected function ensureAccountingTenant(Request $request, string $tenantId): void
    {
        if ($request->user()->tenant_id !== $tenantId) {
            abort(404);
        }
    }

    protected function isAccountingAdmin(User $user): bool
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

    protected function canManageAccounting(User $user): bool
    {
        if ($this->isAccountingAdmin($user)) {
            return true;
        }

        if (in_array($user->user_type, ['staff', 'accountant'], true)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'accountant',
            'accounts_officer',
            'cashier',
            'staff',
        ]);
    }
}
