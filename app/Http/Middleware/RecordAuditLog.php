<?php

namespace App\Http\Middleware;

use App\Services\Settings\AuditService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware: audit:{module}[,{action}]
 * যেমন: audit:settings,update  /  audit:settings,delete  /  audit:settings
 *
 * Write request (POST ইত্যাদি — GET/HEAD/OPTIONS skip) গুলোর action-level
 * audit entry রেকর্ড করে AuditService দিয়ে (hash chain সহ)।
 * action না দিলে route URI থেকে infer হয় (create/update/delete)।
 *
 * Settings এর value-level detail (old → new) controller নিজে AuditService::record()
 * কল করে — এটা safety net / non-settings write এর জন্য।
 */
class RecordAuditLog
{
    public function __construct(private readonly AuditService $audit) {}

    public function handle(Request $request, Closure $next, ?string $module = null, ?string $action = null): Response
    {
        if ($module !== null) {
            $request->attributes->set('audit_module', $module);
        }

        if ($action !== null) {
            $request->attributes->set('audit_action', $action);
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        // শুধু write action — read request audit হয় না
        if ($request->isMethod('get') || $request->isMethod('head') || $request->isMethod('options')) {
            return;
        }

        $user = $request->user();
        $apiKey = $request->attributes->get('apiKey');

        $success = $response->getStatusCode() < 400;

        $this->audit->record(
            tenantId: $user?->tenant_id ?? $apiKey?->tenant_id,
            userId: $user?->id,
            userType: $user?->user_type,
            action: $this->resolveAction($request),
            module: $request->attributes->get('audit_module') ?? 'settings',
            entityType: $this->entityType($request),
            entityId: $request->route()?->parameter('id'),
            oldValues: null,
            newValues: null,
            ip: $request->ip(),
            userAgent: $request->userAgent(),
            success: $success,
            errorMessage: $success ? null : $this->errorMessage($response),
        );
    }

    protected function resolveAction(Request $request): string
    {
        $explicit = $request->attributes->get('audit_action');

        if ($explicit !== null) {
            return $explicit;
        }

        $uri = strtolower($request->path());

        return match (true) {
            str_contains($uri, 'delete') || str_contains($uri, 'remove') || str_contains($uri, 'revoke') || str_contains($uri, 'destroy') => 'delete',
            str_contains($uri, 'create') || str_contains($uri, 'store') || str_contains($uri, 'add') => 'create',
            str_contains($uri, 'update') || str_contains($uri, 'edit') || str_contains($uri, 'save') || str_contains($uri, 'change') => 'update',
            default => 'update',
        };
    }

    protected function entityType(Request $request): ?string
    {
        $controller = $request->route()?->getAction('controller');

        if (! is_string($controller)) {
            return null;
        }

        return class_basename(explode('@', $controller)[0]);
    }

    protected function errorMessage(Response $response): ?string
    {
        $json = json_decode($response->getContent(), true);

        $message = $json['message'] ?? mb_substr((string) $response->getContent(), 0, 200);

        return $message !== '' && $message !== null ? $message : null;
    }
}
