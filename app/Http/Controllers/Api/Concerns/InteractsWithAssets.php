<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

trait InteractsWithAssets
{
    protected function assetError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }

    protected function isAssetAdmin(User $user): bool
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

    protected function canManageAssets(User $user): bool
    {
        if ($this->isAssetAdmin($user)) {
            return true;
        }

        if (in_array($user->user_type, ['staff', 'teacher', 'accountant', 'hr_manager', 'librarian'], true)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'accountant',
            'accounts_officer',
            'store_keeper',
            'librarian',
            'lab_assistant',
            'it_admin',
            'teacher',
            'staff',
        ]);
    }

    protected function denyUnlessAssetAdmin(Request $request, string $message = 'You are not allowed to perform this asset management action.'): ?JsonResponse
    {
        if (! $this->isAssetAdmin($request->user())) {
            return $this->assetError($message, 403);
        }

        return null;
    }

    protected function denyUnlessAssetStaff(Request $request, string $message = 'You are not allowed to access asset management.'): ?JsonResponse
    {
        if (! $this->canManageAssets($request->user())) {
            return $this->assetError($message, 403);
        }

        return null;
    }

    protected function canApproveMaintenanceCost(User $user, string $level): bool
    {
        if (in_array($user->user_type, ['super_admin', 'tenant_admin'], true)) {
            return true;
        }

        if ($level === 'principal') {
            return in_array($user->user_type, ['admin'], true)
                || $this->userHasAnyRole($user, ['principal', 'super_admin', 'tenant_admin']);
        }

        if ($level === 'admin') {
            return $this->isAssetAdmin($user)
                || $this->userHasAnyRole($user, ['school_admin', 'admin', 'principal', 'vice_principal']);
        }

        return $this->canManageAssets($user)
            && ($this->isAssetAdmin($user)
                || $this->userHasAnyRole($user, ['maintenance_head', 'store_keeper', 'it_admin']));
    }

    protected function canApproveDisposal(User $user, string $level): bool
    {
        if (in_array($user->user_type, ['super_admin', 'tenant_admin'], true)) {
            return true;
        }

        if ($level === 'managing_committee') {
            return $this->userHasAnyRole($user, [
                'managing_committee',
                'management_committee',
                'board_member',
                'board_of_directors',
                'trustee',
                'super_admin',
                'tenant_admin',
            ]);
        }

        if ($level === 'principal') {
            return in_array($user->user_type, ['admin'], true)
                || $this->userHasAnyRole($user, ['principal', 'super_admin', 'tenant_admin']);
        }

        if ($level === 'admin') {
            return $this->isAssetAdmin($user)
                || $this->userHasAnyRole($user, ['school_admin', 'admin', 'principal', 'vice_principal']);
        }

        return false;
    }

    protected function validationFailure(ValidationException $e): JsonResponse
    {
        $message = $e->getMessage();
        $lower = strtolower($message);
        $status = (str_contains($lower, 'permission') || str_contains($lower, 'not allowed') || str_contains($lower, 'not authorized'))
            ? 403
            : 422;

        return $this->assetError($message, $status, ['errors' => $e->errors()]);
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
