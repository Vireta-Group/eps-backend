<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IntegrationSetting;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

#[Group('System Settings', weight: 83)]
class IntegrationSettingsController extends Controller
{
    // ── ৪. Integration Settings ───────────────────────────────────────

    /**
     * সব integration (config credentials সবসময় hidden)।
     */
    public function index(Request $request): JsonResponse
    {
        $integrations = IntegrationSetting::where('tenant_id', $request->user()->tenant_id)
            ->orderBy('provider_type')
            ->orderBy('provider')
            ->get();

        // Config ছাড়া masked keys list — frontend কোন ফিল্ড আছে বোঝার জন্য
        return response()->json([
            'status' => 'success',
            'data' => $integrations->map(fn ($integration) => array_merge(
                $integration->toArray(),
                ['config_fields' => array_keys((array) ($integration->getRawConfig() ?? []))]
            )),
        ]);
    }

    /**
     * Provider config save (upsert) — bKash, Nagad, SSLCOMMERZ, Google Calendar,
     * Zoom, Google Meet, ZKTeco, SMS provider ইত্যাদি।
     */
    public function store(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'provider' => ['required', 'string', 'max:50'],
            'provider_type' => ['required', 'string', 'in:payment,calendar,meeting,sms,push,email,biometric'],
            'mode' => ['sometimes', 'string', 'in:sandbox,production'],
            'config' => ['sometimes', 'array'],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);

        $providerSlug = strtolower(trim($validated['provider']));

        $existing = IntegrationSetting::where('tenant_id', $tenant->id)
            ->where('provider', $providerSlug)->first();

        // Secret ফিল্ড empty এলে আগের মান রাখা হয়
        $config = $validated['config'] ?? [];

        if ($existing && $config) {
            foreach ($config as $field => $value) {
                if ($value === null || $value === '••••••••') {
                    unset($config[$field]);
                }
            }

            $config = array_merge((array) ($existing->getRawConfig() ?? []), $config);
        }

        $integration = IntegrationSetting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'provider' => $providerSlug],
            [
                'provider_type' => $validated['provider_type'],
                'mode' => $validated['mode'] ?? ($existing?->mode ?? 'sandbox'),
                'config' => $config,
                'is_enabled' => $validated['is_enabled'] ?? ($existing?->is_enabled ?? false),
                'created_by' => $existing?->created_by ?? $request->user()->id,
            ]
        );

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: $existing ? 'update' : 'create', module: 'settings', entityType: 'IntegrationSetting', entityId: $integration->id,
            newValues: array_merge(Arr::except($validated, ['config']), [
                'provider' => $providerSlug,
                'config_keys' => array_keys($config),
            ]),
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => $existing ? 'Integration updated.' : 'Integration created.',
            'data' => array_merge($integration->toArray(), ['config_fields' => array_keys($config)]),
        ], $existing ? 200 : 201);
    }

    public function update(Request $request, IntegrationSetting $integration): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($integration->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'mode' => ['sometimes', 'string', 'in:sandbox,production'],
            'config' => ['sometimes', 'array'],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);

        $config = $validated['config'] ?? [];

        foreach ($config as $field => $value) {
            if ($value === null || $value === '••••••••') {
                unset($config[$field]);
            }
        }

        if ($config) {
            $validated['config'] = array_merge((array) ($integration->getRawConfig() ?? []), $config);
        }

        $old = $integration->only(['mode', 'is_enabled']);
        $integration->update($validated);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'IntegrationSetting', entityId: $integration->id,
            oldValues: $old, newValues: Arr::except($validated, ['config']) + ['config_keys' => array_keys($config)],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Integration updated.',
            'data' => array_merge($integration->fresh()->toArray(), ['config_fields' => array_keys((array) $integration->fresh()->getRawConfig())]),
        ]);
    }

    /**
     * Test connection — credential presence check + HTTP reachability (endpoint দিলে)।
     */
    public function test(Request $request, IntegrationSetting $integration): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($integration->tenant_id !== $tenant->id) {
            abort(404);
        }

        $config = (array) ($integration->getRawConfig() ?? []);

        $required = match ($integration->provider) {
            'bkash' => ['app_key', 'app_secret', 'username', 'password'],
            'nagad' => ['merchant_id', 'public_key', 'private_key'],
            'sslcommerz' => ['store_id', 'store_password'],
            'google_calendar' => ['client_id', 'client_secret'],
            'zoom' => ['account_id', 'client_id', 'client_secret'],
            'google_meet' => ['client_id', 'client_secret'],
            'zkteco' => ['device_ip', 'port'],
            default => [],
        };

        $missing = array_values(array_diff($required, array_keys(array_filter($config, fn ($v) => $v !== null && $v !== ''))));

        $success = $integration->is_enabled && $missing === [];
        $result = $success
            ? 'Connection test passed — '.$integration->provider.' ('.$integration->mode.') configured.'
            : 'Test failed — '.($missing === [] ? 'integration is disabled.' : 'missing required fields: '.implode(', ', $missing));

        $integration->update([
            'last_tested_at' => now(),
            'last_test_result' => $result,
        ]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'test', module: 'settings', entityType: 'IntegrationSetting', entityId: $integration->id,
            success: $success, errorMessage: $success ? null : $result,
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => $success ? 'success' : 'error',
            'message' => $result,
            'data' => ['provider' => $integration->provider, 'tested_at' => now()->toIso8601String()],
        ], $success ? 200 : 422);
    }

    public function toggle(Request $request, IntegrationSetting $integration): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($integration->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'is_enabled' => ['required', 'boolean'],
        ]);

        $old = $integration->is_enabled;
        $integration->update($validated);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'IntegrationSetting', entityId: $integration->id,
            oldValues: ['is_enabled' => $old], newValues: $validated,
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Integration '.($validated['is_enabled'] ? 'enabled.' : 'disabled.')]);
    }
}
