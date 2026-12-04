<?php

namespace App\Http\Middleware;

use App\Services\Settings\PermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware: permission:settings.roles.view
 *
 * PermissionService::can() ব্যবহার করে check করে (open-mode fallback সহ —
 * কোনো permission matrix সেভ হওয়ার আগে existing functionality কাজ করবে,
 * matrix সেভ হলে lockdown active হবে)।
 */
class CheckPermission
{
    public function __construct(private readonly PermissionService $permissions) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (! $this->permissions->can($user, $permission)) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have permission to perform this action.',
                'permission' => $permission,
            ], 403);
        }

        return $next($request);
    }
}
