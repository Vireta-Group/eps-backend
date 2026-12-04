<?php

namespace App\Http\Middleware;

use App\Models\LoginAttempt;
use App\Models\User;
use App\Services\Settings\AuditService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware: authevent:{login|logout}
 *
 * Authentication event audit — AuthController কে modify না করেই:
 * - login → login_attempts টেবিলে attempt (identifier, IP, success/failure)
 *           + AuditLog entry (login / login_failed)
 *           + user এর last_login_at / last_login_ip / failed_login_count আপডেট
 * - logout → AuditLog entry
 *
 * Brute-force detection (AuditService::suspiciousActivities) login_attempts
 * থেকেই পড়ে।
 */
class RecordAuthEvent
{
    public function __construct(private readonly AuditService $audit) {}

    public function handle(Request $request, Closure $next, string $event = 'login'): Response
    {
        $request->attributes->set('auth_event', $event);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $event = $request->attributes->get('auth_event', 'login');

        if ($event === 'logout') {
            $this->recordLogout($request, $response);

            return;
        }

        $this->recordLogin($request, $response);
    }

    protected function recordLogin(Request $request, Response $response): void
    {
        $identifier = $request->input('phone') ?? $request->input('email') ?? $request->input('username');
        $success = $response->getStatusCode() === 200;
        $failureReason = $success ? null : $this->failureReason($response);

        $user = is_string($identifier) && $identifier !== ''
            ? User::where('phone', $identifier)->orWhere('email', $identifier)->first()
            : null;

        // login_attempts — lockout check ও suspicious activity detection এর source
        LoginAttempt::create([
            'identifier' => is_string($identifier) && $identifier !== '' ? mb_substr($identifier, 0, 254) : 'unknown',
            'tenant_id' => $user?->tenant_id,
            'ip_address' => $request->ip() ?? '0.0.0.0',
            'user_agent' => $request->userAgent(),
            'success' => $success,
            'failure_reason' => $failureReason !== null ? mb_substr($failureReason, 0, 100) : null,
            'attempted_at' => now(),
        ]);

        if ($user) {
            $user->forceFill([
                'last_login_at' => $success ? now() : $user->last_login_at,
                'last_login_ip' => $success ? ($request->ip() ?? $user->last_login_ip) : $user->last_login_ip,
                'failed_login_count' => $success ? 0 : $user->failed_login_count + 1,
            ])->save();
        }

        // AuditLog (hash chain সহ) — Login Success/Failure event
        $this->audit->record(
            tenantId: $user?->tenant_id,
            userId: $user?->id,
            userType: $user?->user_type,
            action: $success ? 'login' : 'login_failed',
            module: 'auth',
            entityType: 'User',
            entityId: $user?->id,
            ip: $request->ip(),
            userAgent: $request->userAgent(),
            success: $success,
            errorMessage: $failureReason,
        );
    }

    protected function recordLogout(Request $request, Response $response): void
    {
        $user = $request->user();

        $success = $response->getStatusCode() === 200;

        $this->audit->record(
            tenantId: $user?->tenant_id,
            userId: $user?->id,
            userType: $user?->user_type,
            action: 'logout',
            module: 'auth',
            entityType: 'User',
            entityId: $user?->id,
            ip: $request->ip(),
            userAgent: $request->userAgent(),
            success: $success,
        );
    }

    protected function failureReason(Response $response): string
    {
        return match (true) {
            $response->getStatusCode() === 422 => 'invalid_credentials',
            $response->getStatusCode() === 401 => 'unauthenticated',
            $response->getStatusCode() === 403 => 'account_locked',
            default => 'error',
        };
    }
}
