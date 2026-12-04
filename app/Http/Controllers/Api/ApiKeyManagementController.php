<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\ApiLog;
use App\Models\IntegrationSetting;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

#[Group('System Settings', weight: 87)]
class ApiKeyManagementController extends Controller
{
    // ── ৮. API Management — API Key Generate ──────────────────────────

    /**
     * Key generate হলে একবার দেখাবে — পুনরায় দেখা যাবে না।
     */
    public function store(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'], // Key নাম/Label
            'key_type' => ['required', 'string', 'in:read_only,read_write,admin,webhook'], // public key = auth.apikey ছাড়া routes
            'allowed_modules' => ['sometimes', 'array'], // Scope (কোন Module এ Access) — [] = all
            'allowed_modules.*' => ['string', 'max:50'],
            'allowed_ips' => ['sometimes', 'array'], // IP Restriction — [] = all
            'allowed_ips.*' => ['string', 'max:100'],
            'rate_limit_per_min' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'], // Permanent = null
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        // eps_ prefix + 40 random chars — prefix দিয়ে lookup, hash দিয়ে verify
        $plainKey = 'eps_'.Str::lower(Str::random(40));

        $apiKey = ApiKey::create([
            'tenant_id' => $tenant->id,
            'name' => $validated['name'],
            'key_hash' => hash('sha256', $plainKey),
            'key_prefix' => substr($plainKey, 0, 10),
            'key_type' => $validated['key_type'],
            'allowed_modules' => $validated['allowed_modules'] ?? [],
            'allowed_ips' => $validated['allowed_ips'] ?? [],
            'rate_limit_per_min' => $validated['rate_limit_per_min'] ?? 60,
            'expires_at' => $validated['expires_at'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'settings', entityType: 'ApiKey', entityId: $apiKey->id,
            newValues: [
                'name' => $validated['name'],
                'key_type' => $validated['key_type'],
                'key_prefix' => $apiKey->key_prefix,
                'allowed_modules' => $validated['allowed_modules'] ?? [],
                'allowed_ips' => $validated['allowed_ips'] ?? [],
                'rate_limit_per_min' => $apiKey->rate_limit_per_min,
                'expires_at' => $validated['expires_at'] ?? null,
            ],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'API key generated. Save it now — it cannot be shown again.',
            'data' => [
                'key' => $plainKey, // একবার দেখানো হয়
                'key_id' => $apiKey->id,
                'key_prefix' => $apiKey->key_prefix,
                'key_type' => $apiKey->key_type,
            ],
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $keys = ApiKey::where('tenant_id', $request->user()->tenant_id)
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($key) {
                $status = $key->revoked_at ? 'revoked'
                    : ($key->expires_at && $key->expires_at->isPast() ? 'expired'
                        : ($key->status === 'inactive' ? 'inactive' : 'active'));

                return array_merge($key->toArray(), ['computed_status' => $status]);
            });

        return response()->json(['status' => 'success', 'data' => $keys]);
    }

    /**
     * Key Revoke — Reason Required।
     */
    public function revoke(Request $request, ApiKey $apiKey): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($apiKey->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'], // Reason Required
        ]);

        if ($apiKey->revoked_at) {
            return response()->json(['status' => 'error', 'message' => 'Key is already revoked.'], 422);
        }

        $apiKey->update([
            'revoked_at' => now(),
            'revoke_reason' => $validated['reason'],
            'updated_by' => $request->user()->id,
        ]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'ApiKey', entityId: $apiKey->id,
            oldValues: ['status' => 'active'],
            newValues: ['status' => 'revoked', 'reason' => $validated['reason']],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'API key revoked immediately. Notify affected third-party systems.',
        ]);
    }

    /**
     * Key Rotate — নতুন Key generate + পুরোনো Key expire (grace period সহ)।
     */
    public function rotate(Request $request, ApiKey $apiKey): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($apiKey->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'grace_hours' => ['sometimes', 'integer', 'min:0', 'max:720'], // পুরোনো key grace period
        ]);

        $plainKey = 'eps_'.Str::lower(Str::random(40));

        $newKey = ApiKey::create([
            'tenant_id' => $tenant->id,
            'name' => $apiKey->name.' (rotated)',
            'key_hash' => hash('sha256', $plainKey),
            'key_prefix' => substr($plainKey, 0, 10),
            'key_type' => $apiKey->key_type,
            'allowed_modules' => $apiKey->allowed_modules,
            'allowed_ips' => $apiKey->allowed_ips,
            'rate_limit_per_min' => $apiKey->rate_limit_per_min,
            'expires_at' => $apiKey->expires_at,
            'created_by' => $request->user()->id,
        ]);

        // পুরোনো key grace period শেষে expire হবে
        $apiKey->update([
            'expires_at' => now()->addHours($validated['grace_hours'] ?? 24),
            'revoke_reason' => 'Rotated to key '.$newKey->key_prefix,
            'updated_by' => $request->user()->id,
        ]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'ApiKey', entityId: $newKey->id,
            oldValues: ['rotated_from' => $apiKey->key_prefix],
            newValues: ['rotated_to' => $newKey->key_prefix, 'grace_hours' => $validated['grace_hours'] ?? 24],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Key rotated. Old key expires in '.($validated['grace_hours'] ?? 24).' hours.',
            'data' => [
                'key' => $plainKey, // নতুন key — একবার দেখানো হয়
                'key_id' => $newKey->id,
                'old_key_expires_at' => $apiKey->fresh()->expires_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Per key usage log।
     */
    public function keyLogs(Request $request, ApiKey $apiKey): JsonResponse
    {
        if ($apiKey->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        $query = ApiLog::where('api_key_id', $apiKey->id);

        if ($request->filled('date')) {
            $query->whereDate('created_at', $request->string('date'));
        }

        $logs = $query->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 25));

        return response()->json(['status' => 'success', 'data' => $logs]);
    }

    /**
     * সব API usage log (filter সহ)।
     */
    public function indexLogs(Request $request): JsonResponse
    {
        $query = ApiLog::where('tenant_id', $request->user()->tenant_id);

        if ($request->filled('api_key_id')) {
            $query->where('api_key_id', $request->string('api_key_id'));
        }
        if ($request->filled('endpoint')) {
            $query->where('endpoint', 'ilike', '%'.$request->string('endpoint').'%');
        }
        if ($request->filled('status_code')) {
            $query->where('status_code', $request->integer('status_code'));
        }
        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', $request->string('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->where('created_at', '<=', $request->string('date_to').' 23:59:59');
        }

        $logs = $query->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 25));

        return response()->json(['status' => 'success', 'data' => $logs]);
    }

    /**
     * API Analytics — total calls, top endpoints, success vs error, latency,
     * daily trend, peak usage।
     */
    public function analytics(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $validated = $request->validate([
            'days' => ['sometimes', 'integer', 'min:1', 'max:90'],
        ]);

        $days = $validated['days'] ?? 30;
        $since = now()->subDays($days);

        $base = ApiLog::where('tenant_id', $tenantId)->where('created_at', '>=', $since);

        $total = (clone $base)->toBase()->count();
        $errors = (clone $base)->toBase()->where('status_code', '>=', 400)->count();

        $avgResponse = (clone $base)->toBase()->avg('response_time_ms');

        // Endpoint অনুযায়ী Breakdown
        $byEndpoint = (clone $base)->toBase()
            ->selectRaw('endpoint, COUNT(*) as calls, AVG(response_time_ms) as avg_ms, SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) as errors')
            ->groupBy('endpoint')
            ->orderByDesc('calls')
            ->limit(20)
            ->get();

        // Daily usage chart
        $daily = (clone $base)->toBase()
            ->selectRaw("TO_CHAR(created_at, 'YYYY-MM-DD') as day, COUNT(*) as calls, SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) as errors")
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        // Per key usage
        $byKey = (clone $base)->toBase()
            ->selectRaw('api_key_id, COUNT(*) as calls, SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) as errors')
            ->groupBy('api_key_id')
            ->get();

        $peakDay = $daily->sortByDesc('calls')->first();

        return response()->json([
            'status' => 'success',
            'data' => [
                'period_days' => $days,
                'total_calls' => $total,
                'total_errors' => $errors,
                'error_rate' => $total > 0 ? round($errors / $total * 100, 2) : 0,
                'avg_response_time_ms' => $avgResponse !== null ? round((float) $avgResponse, 2) : null,
                'top_endpoints' => $byEndpoint,
                'per_key' => $byKey,
                'daily_trend' => $daily,
                'peak_usage' => $peakDay ? ['day' => $peakDay->day, 'calls' => $peakDay->calls] : null,
            ],
        ]);
    }

    /**
     * External gateway health check — X-Api-Key authenticated (third-party apps)।
     * Scramble docs এর জন্য closure route না রেখে এই controller method ব্যবহার হয়।
     */
    public function ping(Request $request): JsonResponse
    {
        $apiKey = $request->attributes->get('apiKey');

        return response()->json([
            'status' => 'success',
            'data' => [
                'pong' => true,
                'tenant' => $apiKey->tenant?->name_en,
                'key_type' => $apiKey->key_type,
                'server_time' => now()->toIso8601String(),
            ],
        ]);
    }

    // ── ৮. Third Party Access Control (App Register → Approval → Revoke) ──

    /**
     * Third Party Apps register করা — Approval Process এর জন্য pending থাকে।
     */
    public function indexThirdPartyApps(Request $request): JsonResponse
    {
        $apps = IntegrationSetting::where('tenant_id', $request->user()->tenant_id)
            ->where('provider_type', 'third_party')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($app) => array_merge($app->toArray(), [
                'app_fields' => array_keys((array) ($app->getRawConfig() ?? [])),
            ]));

        return response()->json(['status' => 'success', 'data' => $apps]);
    }

    public function storeThirdPartyApp(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'app_name' => ['required', 'string', 'max:200'],
            'developer_name' => ['required', 'string', 'max:200'],
            'developer_email' => ['required', 'email', 'max:254'],
            'purpose' => ['required', 'string', 'max:500'], // Purpose/Description
            'required_permissions' => ['sometimes', 'array'], // Required Permissions (scopes)
            'required_permissions.*' => ['string', 'max:100'],
            'webhook_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'access_period_months' => ['sometimes', 'integer', 'min:1', 'max:36'],
        ]);

        $appSlug = 'tpa_'.Str::lower(Str::slug($validated['app_name'], '_'));

        $app = IntegrationSetting::create([
            'tenant_id' => $tenant->id,
            'provider' => $appSlug,
            'provider_type' => 'third_party',
            'mode' => 'pending',
            'config' => $validated + ['status' => 'pending', 'approval_status' => 'pending'],
            'is_enabled' => false,
            'created_by' => $request->user()->id,
        ]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'settings', entityType: 'ThirdPartyApp', entityId: $app->id,
            newValues: ['app_name' => $validated['app_name'], 'developer' => $validated['developer_name']],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'App registered. Awaiting admin approval.',
            'data' => ['id' => $app->id, 'approval_status' => 'pending'],
        ], 201);
    }

    /**
     * Admin Review → Permission Grant → API key issue হয় (একবার দেখানো হয়)।
     */
    public function approveThirdPartyApp(Request $request, IntegrationSetting $app): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($app->tenant_id !== $tenant->id || $app->provider_type !== 'third_party') {
            abort(404);
        }

        $config = (array) ($app->getRawConfig() ?? []);

        if (($config['approval_status'] ?? null) !== 'pending') {
            return response()->json(['status' => 'error', 'message' => 'App is not pending approval.'], 422);
        }

        $validated = $request->validate([
            'access_period_months' => ['sometimes', 'integer', 'min:1', 'max:36'],
        ]);

        $months = $validated['access_period_months'] ?? (int) ($config['access_period_months'] ?? 12);
        $scope = $config['required_permissions'] ?? [];

        // Approved হলে scoped API key issue
        $plainKey = 'eps_'.Str::lower(Str::random(40));

        $apiKey = ApiKey::create([
            'tenant_id' => $tenant->id,
            'name' => 'TPA: '.($config['app_name'] ?? 'App'),
            'key_hash' => hash('sha256', $plainKey),
            'key_prefix' => substr($plainKey, 0, 10),
            'key_type' => 'read_write',
            'allowed_modules' => is_array($scope) ? $scope : [],
            'allowed_ips' => [],
            'rate_limit_per_min' => 120,
            'expires_at' => now()->addMonths($months),
            'created_by' => $request->user()->id,
        ]);

        $app->update([
            'mode' => 'approved',
            'is_enabled' => true,
            'config' => $config + ['approval_status' => 'approved', 'api_key_id' => $apiKey->id],
        ]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'ThirdPartyApp', entityId: $app->id,
            oldValues: ['approval_status' => 'pending'],
            newValues: ['approval_status' => 'approved', 'access_period_months' => $months, 'scopes' => $scope],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'App approved. Access key issued — save it now, it cannot be shown again.',
            'data' => [
                'api_key' => $plainKey,
                'scopes' => $scope,
                'expires_at' => $apiKey->expires_at->toIso8601String(),
            ],
        ]);
    }

    public function rejectThirdPartyApp(Request $request, IntegrationSetting $app): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($app->tenant_id !== $tenant->id || $app->provider_type !== 'third_party') {
            abort(404);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $config = (array) ($app->getRawConfig() ?? []);

        if (($config['approval_status'] ?? null) === 'rejected') {
            return response()->json(['status' => 'error', 'message' => 'App is already rejected.'], 422);
        }

        $app->update([
            'mode' => 'rejected',
            'is_enabled' => false,
            'config' => $config + ['approval_status' => 'rejected', 'rejection_reason' => $validated['reason']],
        ]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'ThirdPartyApp', entityId: $app->id,
            oldValues: ['approval_status' => $config['approval_status'] ?? null],
            newValues: ['approval_status' => 'rejected', 'reason' => $validated['reason']],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'App rejected.']);
    }

    /**
     * Access Revocation — All Tokens Invalid + Webhooks Stop + Developer notification।
     */
    public function revokeThirdPartyApp(Request $request, IntegrationSetting $app): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($app->tenant_id !== $tenant->id || $app->provider_type !== 'third_party') {
            abort(404);
        }

        $config = (array) ($app->getRawConfig() ?? []);
        $apiKeyId = $config['api_key_id'] ?? null;

        // ১) All tokens invalid
        if ($apiKeyId) {
            ApiKey::where('id', $apiKeyId)->where('tenant_id', $tenant->id)->whereNull('revoked_at')->update([
                'revoked_at' => now(),
                'revoke_reason' => 'Third-party app access revoked',
            ]);
        }

        // ২) Webhooks stop (app এর webhook_url যদি কোনো registered webhook এর সাথে মেলে)
        $webhookUrl = $config['webhook_url'] ?? null;

        if ($webhookUrl) {
            \App\Models\Webhook::where('tenant_id', $tenant->id)
                ->where('endpoint_url', $webhookUrl)
                ->update(['is_active' => false]);
        }

        $app->update([
            'is_enabled' => false,
            'config' => $config + ['approval_status' => 'revoked'],
        ]);

        // ৩) Developer কে notification
        $developerEmail = $config['developer_email'] ?? null;

        if ($developerEmail) {
            app(\App\Services\Settings\NotificationDispatchService::class)->queue(
                $tenant->id,
                'third_party.revoked',
                'email',
                [
                    'app_name' => $config['app_name'] ?? 'your app',
                    'school_name' => $tenant->name_en ?? 'the school',
                ],
                null,
                null,
                null,
                $developerEmail
            );
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'ThirdPartyApp', entityId: $app->id,
            oldValues: ['approval_status' => $config['approval_status'] ?? null],
            newValues: ['approval_status' => 'revoked', 'tokens_invalidated' => (bool) $apiKeyId],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'App access revoked — tokens invalidated and webhooks stopped.']);
    }
}
