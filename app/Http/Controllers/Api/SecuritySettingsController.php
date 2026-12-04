<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IpWhitelist;
use App\Models\TenantSetting;
use App\Models\TrustedDevice;
use App\Models\TwoFactorAuth;
use App\Models\User;
use App\Services\Settings\TotpService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

#[Group('System Settings', weight: 84)]
class SecuritySettingsController extends Controller
{
    public function __construct(private readonly TotpService $totp) {}

    // ── ৫. Security Settings — Password Policy ────────────────────────

    /**
     * Change password — সেট করা Password Policy enforce হয়
     * (complexity, common password block, username similar, password history)।
     */
    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'new_password' => ['required', 'string', 'min:6', 'max:128'],
            'confirm_password' => ['required', 'same:new_password'],
        ]);

        $policy = $this->effectivePasswordPolicy($user);

        $errors = $this->validateAgainstPolicy($validated['new_password'], $user, $policy);

        // Password History — Last X Password ব্যবহার করা যাবে না
        $metadata = $user->metadata ?? [];
        $history = (array) ($metadata['password_history'] ?? []);

        foreach ($history as $oldHash) {
            if (is_string($oldHash) && Hash::check($validated['new_password'], $oldHash)) {
                $errors['password_history'] = ["Password was used recently. Last {$policy['password_history']} passwords cannot be reused."];
                break;
            }
        }

        if ($errors !== []) {
            return response()->json([
                'status' => 'error',
                'message' => 'Password does not meet the security policy.',
                'errors' => $errors,
            ], 422);
        }

        // নতুন hash history তে, পুরোনোটা current হিসেবে থাকবে
        $newHistory = array_slice(
            array_merge([$user->password_hash], $history),
            0,
            max(1, (int) ($policy['password_history'] ?? 5))
        );

        $user->update([
            'password_hash' => $validated['new_password'], // 'hashed' cast auto-hash করে
            'force_password_change' => false,
            'metadata' => array_merge($metadata, ['password_history' => $newHistory]),
        ]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $user->tenant_id, userId: $user->id, userType: $user->user_type,
            action: 'update', module: 'settings', entityType: 'User', entityId: $user->id,
            newValues: ['password_changed' => true],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Password changed successfully.']);
    }

    public function showPasswordPolicy(Request $request): JsonResponse
    {
        $row = TenantSetting::where('tenant_id', $request->user()->tenant_id)
            ->where('group_key', 'security')->first();

        $defaults = [
            'min_length' => 8,
            'max_length' => 128,
            'require_uppercase' => true,
            'require_lowercase' => true,
            'require_number' => true,
            'require_special' => true,
            'password_history' => 5, // Last X Password ব্যবহার করা যাবে না
            'expiry_days' => 90,
            'expiry_reminder_days' => 7,
            'never_expire' => false,
            'block_common_passwords' => true, // Top 10,000 common passwords
            'block_username_similar' => true,
            'reset_link_expiry_minutes' => 30,
            'reset_attempts_per_hour' => 5,
            'force_change_after_reset' => true,
            'per_role' => [
                'student' => ['min_length' => 6, 'require_uppercase' => false, 'require_lowercase' => false, 'require_number' => false, 'require_special' => false],
                'parent' => ['min_length' => 8],
                'teacher' => null, // strong (default)
                'admin' => null, // strongest (default)
            ],
        ];

        return response()->json([
            'status' => 'success',
            'data' => array_merge($defaults, (array) ($row?->settings['password_policy'] ?? [])),
        ]);
    }

    public function updatePasswordPolicy(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'min_length' => ['sometimes', 'integer', 'min:6', 'max:128'],
            'max_length' => ['sometimes', 'integer', 'min:8', 'max:255'],
            'require_uppercase' => ['sometimes', 'boolean'],
            'require_lowercase' => ['sometimes', 'boolean'],
            'require_number' => ['sometimes', 'boolean'],
            'require_special' => ['sometimes', 'boolean'],
            'password_history' => ['sometimes', 'integer', 'min:0', 'max:24'],
            'expiry_days' => ['sometimes', 'integer', 'min:0', 'max:3650'],
            'expiry_reminder_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'never_expire' => ['sometimes', 'boolean'],
            'block_common_passwords' => ['sometimes', 'boolean'],
            'block_username_similar' => ['sometimes', 'boolean'],
            'reset_link_expiry_minutes' => ['sometimes', 'integer', 'min:5', 'max:1440'],
            'reset_attempts_per_hour' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'force_change_after_reset' => ['sometimes', 'boolean'],
            'per_role' => ['sometimes', 'array'],
        ]);

        $row = TenantSetting::firstOrNew(['tenant_id' => $tenant->id, 'group_key' => 'security']);
        $old = $row->exists ? ($row->settings['password_policy'] ?? null) : null;

        $settings = (array) ($row->settings ?? []);
        $settings['password_policy'] = array_merge((array) ($settings['password_policy'] ?? []), $validated);
        $row->settings = $settings;
        $row->save();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'PasswordPolicy', entityId: $row->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $settings['password_policy']]);
    }

    // ── Session Policy ────────────────────────────────────────────────

    public function showSessionPolicy(Request $request): JsonResponse
    {
        $row = TenantSetting::where('tenant_id', $request->user()->tenant_id)
            ->where('group_key', 'security')->first();

        $defaults = [
            'idle_timeout_minutes' => 30,
            'absolute_timeout_hours' => 24,
            'per_role' => [
                'admin' => ['idle_timeout_minutes' => 60],
                'student' => ['idle_timeout_minutes' => 120],
                'parent' => ['idle_timeout_minutes' => 120],
            ],
            'max_concurrent_sessions' => 5,
            'kill_oldest_on_limit' => true,
        ];

        return response()->json([
            'status' => 'success',
            'data' => array_merge($defaults, (array) ($row?->settings['session_policy'] ?? [])),
        ]);
    }

    public function updateSessionPolicy(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'idle_timeout_minutes' => ['sometimes', 'integer', 'min:5', 'max:480'],
            'absolute_timeout_hours' => ['sometimes', 'integer', 'min:1', 'max:720'],
            'per_role' => ['sometimes', 'array'],
            'max_concurrent_sessions' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'kill_oldest_on_limit' => ['sometimes', 'boolean'],
        ]);

        $row = TenantSetting::firstOrNew(['tenant_id' => $tenant->id, 'group_key' => 'security']);
        $old = $row->exists ? ($row->settings['session_policy'] ?? null) : null;

        $settings = (array) ($row->settings ?? []);
        $settings['session_policy'] = array_merge((array) ($settings['session_policy'] ?? []), $validated);
        $row->settings = $settings;
        $row->save();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'SessionPolicy', entityId: $row->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $settings['session_policy']]);
    }

    // ── Two-Factor Authentication (TOTP) ──────────────────────────────

    /**
     * 2FA setup — QR code এর জন্য otpauth URI ফেরত দেয় (secret একবার দেখায়)।
     */
    public function setup2fa(Request $request): JsonResponse
    {
        $user = $request->user();

        $existing = TwoFactorAuth::where('user_id', $user->id)
            ->whereNotNull('verified_at')->first();

        if ($existing) {
            return response()->json([
                'status' => 'error',
                'message' => '2FA is already enabled. Disable it first to re-setup.',
            ], 422);
        }

        $secret = $this->totp->generateSecret();

        // two_factor_auth.status = record_status enum ('active','inactive',...)
        // unverified state আলাদা ভাবে verified_at = null দিয়ে track হয়
        TwoFactorAuth::updateOrCreate(
            ['user_id' => $user->id],
            [
                'method' => 'totp',
                'secret' => $secret,
                'status' => 'active',
                'verified_at' => null,
                'created_by' => $user->id,
            ]
        );

        return response()->json([
            'status' => 'success',
            'data' => [
                'secret' => $secret, // একবার দেখানো হয় — save করতে হবে
                'otpauth_uri' => $this->totp->otpauthUri(
                    $secret,
                    $user->phone ?? $user->email ?? $user->id,
                    $user->tenant?->name_en ?? config('app.name')
                ),
                'instructions' => 'Scan the QR (from otpauth_uri) in Google Authenticator / Microsoft Authenticator / Authy, then verify with a code.',
            ],
        ]);
    }

    /**
     * 2FA verify — code ঠিক হলে enable হয় এবং backup codes generate হয়।
     */
    public function verify2fa(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'code' => ['required', 'digits:6'],
        ]);

        $tfa = TwoFactorAuth::where('user_id', $user->id)->first();

        if (! $tfa || ! $tfa->secret) {
            return response()->json(['status' => 'error', 'message' => '2FA setup not started.'], 422);
        }

        if ($tfa->verified_at) {
            return response()->json(['status' => 'error', 'message' => '2FA is already verified.'], 422);
        }

        if (! $this->totp->verify($tfa->secret, $validated['code'])) {
            app(\App\Services\Settings\AuditService::class)->record(
                tenantId: $user->tenant_id, userId: $user->id, userType: $user->user_type,
                action: 'update', module: 'settings', entityType: 'TwoFactorAuth', entityId: $tfa->id,
                success: false, errorMessage: '2FA verification failed — wrong code.',
                ip: $request->ip(), userAgent: $request->userAgent(),
            );

            return response()->json(['status' => 'error', 'message' => 'Invalid verification code.'], 422);
        }

        // 10 single-use backup codes (hashed সেভ হয়, plain একবার দেখানো হয়)
        $plainCodes = $this->totp->generateBackupCodes(10);

        $tfa->update([
            'verified_at' => now(),
            'backup_codes' => array_map(fn ($code) => hash('sha256', $code), $plainCodes),
            'status' => 'active',
        ]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $user->tenant_id, userId: $user->id, userType: $user->user_type,
            action: 'update', module: 'settings', entityType: 'TwoFactorAuth', entityId: $tfa->id,
            newValues: ['enabled' => true, 'method' => 'totp'],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => '2FA enabled successfully.',
            'data' => ['backup_codes' => $plainCodes], // একবার দেখানো হয় — Download করতে হবে
        ]);
    }

    /**
     * Backup codes regenerate — পুরোনো সবগুলো invalid হয়ে যায়।
     */
    public function regenerateBackupCodes(Request $request): JsonResponse
    {
        $user = $request->user();

        $tfa = TwoFactorAuth::where('user_id', $user->id)->whereNotNull('verified_at')->first();

        if (! $tfa) {
            return response()->json(['status' => 'error', 'message' => '2FA is not enabled.'], 422);
        }

        $validated = $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $plainCodes = $this->totp->generateBackupCodes(10);

        $tfa->update(['backup_codes' => array_map(fn ($code) => hash('sha256', $code), $plainCodes)]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $user->tenant_id, userId: $user->id, userType: $user->user_type,
            action: 'update', module: 'settings', entityType: 'TwoFactorAuth', entityId: $tfa->id,
            newValues: ['backup_codes_regenerated' => true],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'data' => ['backup_codes' => $plainCodes],
        ]);
    }

    public function disable2fa(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $tfa = TwoFactorAuth::where('user_id', $user->id)->first();

        if (! $tfa || ! $tfa->verified_at) {
            return response()->json(['status' => 'error', 'message' => '2FA is not enabled.'], 422);
        }

        $old = ['enabled' => true, 'method' => $tfa->method];
        $tfa->delete();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $user->tenant_id, userId: $user->id, userType: $user->user_type,
            action: 'update', module: 'settings', entityType: 'TwoFactorAuth', entityId: $tfa->id,
            oldValues: $old, newValues: ['enabled' => false],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => '2FA disabled.']);
    }

    /**
     * Admin view — user এর 2FA status (per role enforcement check এর জন্য)।
     */
    public function user2faStatus(Request $request, User $user): JsonResponse
    {
        if ($user->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        $tfa = TwoFactorAuth::where('user_id', $user->id)->first();

        return response()->json([
            'status' => 'success',
            'data' => [
                'user_id' => $user->id,
                'enabled' => (bool) ($tfa?->verified_at !== null),
                'method' => $tfa?->method,
                'enabled_at' => $tfa?->verified_at?->toIso8601String(),
                'backup_codes_remaining' => $tfa ? collect($tfa->backup_codes ?? [])->count() : 0,
                'role_enforcement' => $this->role2faRequirement($user),
            ],
        ]);
    }

    // ── Trusted Devices ───────────────────────────────────────────────

    public function indexTrustedDevices(Request $request): JsonResponse
    {
        $devices = TrustedDevice::where('user_id', $request->user()->id)
            ->whereNull('revoked_at')
            ->orderByDesc('last_used_at')
            ->get();

        return response()->json(['status' => 'success', 'data' => $devices]);
    }

    /**
     * Remote Remove — trusted device থেকে বাদ দিলে সেই device এ আবার 2FA লাগবে।
     */
    public function revokeTrustedDevice(Request $request, TrustedDevice $device): JsonResponse
    {
        if ($device->user_id !== $request->user()->id) {
            abort(404);
        }

        $old = $device->only(['device_name', 'device_type', 'browser', 'ip_address', 'trusted_at']);
        $device->update(['revoked_at' => now()]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $request->user()->tenant_id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'delete', module: 'settings', entityType: 'TrustedDevice', entityId: $device->id,
            oldValues: $old, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Trusted device revoked.']);
    }

    // ── Session Management ────────────────────────────────────────────

    /**
     * Active Sessions List — Sanctum tokens (device name, IP, last used)।
     */
    public function indexSessions(Request $request): JsonResponse
    {
        $user = $request->user();

        $sessions = $user->tokens()->orderByDesc('last_used_at')->get()->map(function ($token) use ($user) {
            return [
                'id' => $token->id,
                'device_name' => $token->name,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
                'is_current' => $token->id === $user->currentAccessToken()?->id,
            ];
        });

        return response()->json(['status' => 'success', 'data' => $sessions]);
    }

    /**
     * নির্দিষ্ট Session Kill করা যাবে।
     */
    public function terminateSession(Request $request, int $tokenId): JsonResponse
    {
        $user = $request->user();

        $token = $user->tokens()->where('id', $tokenId)->first();

        if (! $token) {
            return response()->json(['status' => 'error', 'message' => 'Session not found.'], 404);
        }

        if ($token->id === $user->currentAccessToken()?->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Use logout to terminate the current session.',
            ], 422);
        }

        $token->delete();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $user->tenant_id, userId: $user->id, userType: $user->user_type,
            action: 'delete', module: 'settings', entityType: 'Session', entityId: (string) $tokenId,
            oldValues: ['device_name' => $token->name],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Session terminated.']);
    }

    /**
     * All Other Sessions Kill।
     */
    public function terminateOtherSessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentId = $user->currentAccessToken()?->id;

        $killed = $user->tokens()->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))->delete();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $user->tenant_id, userId: $user->id, userType: $user->user_type,
            action: 'delete', module: 'settings', entityType: 'Session',
            newValues: ['killed' => $killed], ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => $killed.' other session(s) terminated.',
        ]);
    }

    // ── IP Whitelist ──────────────────────────────────────────────────

    public function indexIpWhitelist(Request $request): JsonResponse
    {
        $entries = IpWhitelist::where('tenant_id', $request->user()->tenant_id)
            ->orderBy('created_at')
            ->get();

        return response()->json(['status' => 'success', 'data' => $entries]);
    }

    public function storeIpWhitelist(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'ip_range' => ['required', 'string', 'max:100'], // single IP, CIDR (x.x.x.x/24), range (x.x.x.x-y.y.y.y)
            'label' => ['nullable', 'string', 'max:100'], // Office, Home ইত্যাদি
            'applies_to' => ['sometimes', 'string', 'in:admin_panel,all_users,specific_roles,api_access'],
            'status' => ['sometimes', 'string', 'in:active,inactive'],
        ]);

        if (! $this->isValidIpEntry($validated['ip_range'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid IP entry. Use single IP (103.151.10.5) or CIDR (103.151.10.0/24).',
            ], 422);
        }

        $entry = IpWhitelist::create(array_merge($validated, [
            'tenant_id' => $tenant->id,
            'created_by' => $request->user()->id,
        ]));

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'settings', entityType: 'IpWhitelist', entityId: $entry->id,
            newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $entry], 201);
    }

    public function updateIpWhitelist(Request $request, IpWhitelist $entry): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($entry->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'ip_range' => ['sometimes', 'string', 'max:100'],
            'label' => ['sometimes', 'nullable', 'string', 'max:100'],
            'applies_to' => ['sometimes', 'string', 'in:admin_panel,all_users,specific_roles,api_access'],
            'status' => ['sometimes', 'string', 'in:active,inactive'],
        ]);

        if (isset($validated['ip_range']) && ! $this->isValidIpEntry($validated['ip_range'])) {
            return response()->json(['status' => 'error', 'message' => 'Invalid IP entry format.'], 422);
        }

        $old = $entry->only(array_keys($validated));
        $entry->update(array_merge($validated, ['updated_by' => $request->user()->id]));

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'IpWhitelist', entityId: $entry->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $entry->fresh()]);
    }

    public function deleteIpWhitelist(Request $request, IpWhitelist $entry): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($entry->tenant_id !== $tenant->id) {
            abort(404);
        }

        $old = $entry->only(['ip_range', 'label', 'applies_to']);
        $entry->delete();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'delete', module: 'settings', entityType: 'IpWhitelist', entityId: $entry->id,
            oldValues: $old, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Whitelist entry removed.']);
    }

    // ── Login Attempt / Lockout Management ────────────────────────────

    public function indexLoginAttempts(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $query = \App\Models\LoginAttempt::when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId));

        if ($request->filled('identifier')) {
            $query->where('identifier', 'like', '%'.$request->string('identifier').'%');
        }
        if ($request->boolean('failed_only')) {
            $query->where('success', false);
        }

        $attempts = $query->orderByDesc('attempted_at')
            ->limit($request->integer('limit', 100))
            ->get();

        return response()->json(['status' => 'success', 'data' => $attempts]);
    }

    /**
     * Locked Accounts — soft/hard lock এ থাকা user list।
     */
    public function indexLockedUsers(Request $request): JsonResponse
    {
        $users = User::where('tenant_id', $request->user()->tenant_id)
            ->whereNotNull('locked_until')
            ->where('locked_until', '>', now())
            ->get(['id', 'name_bn', 'name_en', 'phone', 'email', 'failed_login_count', 'locked_until']);

        return response()->json(['status' => 'success', 'data' => $users]);
    }

    /**
     * Manual Unlock (Admin)।
     */
    public function unlockUser(Request $request, User $user): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($user->tenant_id !== $tenant->id) {
            abort(404);
        }

        $old = ['locked_until' => $user->locked_until?->toIso8601String(), 'failed_login_count' => $user->failed_login_count];

        $user->update(['locked_until' => null, 'failed_login_count' => 0]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'User', entityId: $user->id,
            oldValues: $old, newValues: ['unlocked' => true],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Account unlocked.']);
    }

    // ── Helpers ───────────────────────────────────────────────────────

    /**
     * Role অনুযায়ী effective policy — Student: Simpler, Parent: Medium,
     * Staff/Teacher/Admin: Strong (requirements অনুযায়ী)।
     */
    protected function effectivePasswordPolicy(User $user): array
    {
        $row = TenantSetting::where('tenant_id', $user->tenant_id)
            ->where('group_key', 'security')->first();

        $policy = (array) ($row?->settings['password_policy'] ?? []);

        $defaults = [
            'min_length' => 8,
            'max_length' => 128,
            'require_uppercase' => true,
            'require_lowercase' => true,
            'require_number' => true,
            'require_special' => true,
            'password_history' => 5,
            'block_common_passwords' => true,
            'block_username_similar' => true,
        ];

        $policy = array_merge($defaults, $policy);

        $roleSlugs = $user->roles->pluck('slug');

        $perRole = (array) ($policy['per_role'] ?? []);

        if ($roleSlugs->contains('student') && isset($perRole['student']) && is_array($perRole['student'])) {
            $policy = array_merge($policy, $perRole['student']);
        } elseif ($roleSlugs->contains('parent') && isset($perRole['parent']) && is_array($perRole['parent'])) {
            $policy = array_merge($policy, $perRole['parent']);
        }

        return $policy;
    }

    protected function validateAgainstPolicy(string $password, User $user, array $policy): array
    {
        $errors = [];

        if (strlen($password) < (int) $policy['min_length']) {
            $errors['min_length'] = ['Password must be at least '.$policy['min_length'].' characters.'];
        }

        if (strlen($password) > (int) $policy['max_length']) {
            $errors['max_length'] = ['Password cannot exceed '.$policy['max_length'].' characters.'];
        }

        if (($policy['require_uppercase'] ?? false) && ! preg_match('/[A-Z]/', $password)) {
            $errors['uppercase'] = ['Password must contain an uppercase letter.'];
        }

        if (($policy['require_lowercase'] ?? false) && ! preg_match('/[a-z]/', $password)) {
            $errors['lowercase'] = ['Password must contain a lowercase letter.'];
        }

        if (($policy['require_number'] ?? false) && ! preg_match('/\d/', $password)) {
            $errors['number'] = ['Password must contain a number.'];
        }

        if (($policy['require_special'] ?? false) && ! preg_match('/[^A-Za-z0-9]/', $password)) {
            $errors['special'] = ['Password must contain a special character.'];
        }

        // Top common passwords block (dictionary attack prevention)
        if (($policy['block_common_passwords'] ?? false) && in_array(strtolower($password), $this->commonPasswords(), true)) {
            $errors['common'] = ['This password is too common. Choose something else.'];
        }

        // Username/phone similar password block
        if (($policy['block_username_similar'] ?? false)) {
            $username = (string) $user->username;
            $phoneTail = substr((string) $user->phone, -6);

            if (($username !== '' && stripos($password, $username) !== false)
                || ($phoneTail !== '' && str_contains($password, $phoneTail))) {
                $errors['username_similar'] = ['Password must not contain your username or phone number.'];
            }
        }

        return $errors;
    }

    protected function commonPasswords(): array
    {
        return [
            'password', 'password1', 'password123', '123456', '12345678', '123456789', '1234567890',
            'qwerty', 'qwerty123', 'abc123', 'abcd1234', '111111', '000000', '121212', '654321',
            'letmein', 'welcome', 'welcome1', 'admin', 'admin123', 'administrator', 'root',
            'iloveyou', 'sunshine', 'princess', 'monkey', 'dragon', 'football', 'cricket',
            'school', 'school123', 'teacher', 'student', 'pass123', 'test123', 'guest',
        ];
    }

    protected function isValidIpEntry(string $entry): bool
    {
        $entry = trim($entry);

        // ip_range কলাম Postgres CIDR টাইপ — single IP (/32) বা CIDR notation ছাড়া accept করে না
        if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        if (str_contains($entry, '/')) {
            [$subnet, $bits] = explode('/', $entry, 2);

            return filter_var($subnet, FILTER_VALIDATE_IP) !== false
                && filter_var($bits, FILTER_VALIDATE_INT) !== false
                && (int) $bits >= 0 && (int) $bits <= 32;
        }

        return false;
    }

    protected function role2faRequirement(User $user): string
    {
        $row = TenantSetting::where('tenant_id', $user->tenant_id)
            ->where('group_key', 'security')->first();

        $policy = (array) ($row?->settings['two_factor_policy'] ?? []);

        foreach ($user->roles->pluck('slug') as $slug) {
            if (in_array($slug, ['super_admin', 'school_admin', 'accountant'], true)) {
                return 'mandatory';
            }

            if (isset($policy[$slug])) {
                return (string) $policy[$slug];
            }
        }

        return 'optional';
    }
}
