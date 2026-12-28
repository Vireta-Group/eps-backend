<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniAuthToken;
use App\Models\AlumniBadge;
use App\Models\AlumniConnection;
use App\Models\AlumniContact;
use App\Models\AlumniEducation;
use App\Models\AlumniEventInvitee;
use App\Models\AlumniLoginHistory;
use App\Models\AlumniMessage;
use App\Models\AlumniPortalNotification;
use App\Models\AlumniPrivacySetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AlumniPortalAuthService
{
    use AlumniHelpers;

    public function provisionAccount(Alumni $alumni): ?AlumniAccount
    {
        $existing = AlumniAccount::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->first();
        if ($existing) {
            return $existing;
        }

        $contact = AlumniContact::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->first();
        $email = $contact?->email_personal ?: $contact?->email_professional;
        $mobile = $contact?->mobile_primary;

        $account = AlumniAccount::create([
            'tenant_id' => $alumni->tenant_id,
            'alumni_id' => $alumni->id,
            'email' => filled($email) ? strtolower(trim((string) $email)) : null,
            'mobile' => filled($mobile) ? trim((string) $mobile) : null,
            'account_status' => AlumniAccount::STATUS_PENDING_ACTIVATION,
            'metadata' => [
                'provisioned_from' => $alumni->source,
                'provisioned_at' => now()->toIso8601String(),
            ],
        ]);

        $this->alumniLogAudit($alumni->tenant_id, null, 'alumni_portal_account_created', 'alumni_account', $account->id, null, [
            'alumni_id' => $alumni->id,
            'email' => $account->email,
            'mobile' => $account->mobile,
        ]);

        try {
            $this->dispatchActivation($account, true);
        } catch (\Throwable) {
            // Activation delivery must not block account provisioning.
        }

        return $account->fresh();
    }

    public function resendActivation(AlumniAccount $account, User|AlumniAccount|null $actor = null): array
    {
        if ($account->account_status === AlumniAccount::STATUS_ACTIVE || $account->account_status === AlumniAccount::STATUS_DELETION_REQUESTED) {
            $this->fail('This alumni account is already activated.', 'status');
        }
        if (in_array($account->account_status, [AlumniAccount::STATUS_DEACTIVATED, AlumniAccount::STATUS_DELETED], true)) {
            $this->fail('This alumni account cannot be activated in its current status.', 'status');
        }

        $this->refreshAccountContacts($account);
        if (! filled($account->email) && ! filled($account->mobile)) {
            $this->fail('No email or mobile number is available to send an activation code.', 'email');
        }

        $result = $this->dispatchActivation($account->fresh(), true, $actor);
        $result['account_status'] = $account->fresh()->account_status;

        return $result;
    }

    public function authMeta(): array
    {
        return [
            'feature' => 'Alumni Portal Authentication',
            'login_methods' => [
                ['value' => AlumniAccount::LOGIN_EMAIL_PASSWORD, 'label' => 'Email + Password'],
                ['value' => AlumniAccount::LOGIN_MOBILE_OTP, 'label' => 'Mobile + OTP'],
                ['value' => AlumniAccount::LOGIN_GOOGLE, 'label' => 'Google Login (Optional)'],
                ['value' => AlumniAccount::LOGIN_FACEBOOK, 'label' => 'Facebook Login (Optional)'],
            ],
            'two_factor_methods' => $this->keyOptions(AlumniAccount::TWO_FACTOR_METHODS),
            'social_providers' => [
                'google' => [
                    'enabled' => filled(config('services.google.client_id')),
                    'endpoint' => '/api/v1/alumni/auth/login/google',
                ],
                'facebook' => [
                    'enabled' => filled(config('services.facebook.client_id')),
                    'endpoint' => '/api/v1/alumni/auth/login/facebook',
                ],
            ],
            'activation' => [
                'auto_created_on_graduation_or_tc' => true,
                'requires_password' => true,
                'password_min_length' => 8,
                'fields' => ['token', 'otp', 'code', 'email', 'mobile', 'password', 'password_confirmation', 'tenant_id'],
            ],
            'forgot_password' => [
                'email_link' => true,
                'mobile_otp' => true,
                'endpoints' => [
                    'request' => '/api/v1/alumni/auth/forgot-password',
                    'reset' => '/api/v1/alumni/auth/reset-password',
                ],
            ],
            'account_security' => [
                'two_factor_optional' => true,
                'login_history' => true,
                'suspicious_login_alert' => true,
                'deactivate' => true,
                'data_export' => true,
                'delete_request' => true,
            ],
        ];
    }

    public function activationStatus(array $data): array
    {
        $account = $this->findAccountByIdentifier($data);
        if (! $account) {
            return [
                'found' => false,
                'requires_activation' => false,
                'account_status' => null,
                'message' => 'No alumni account matched the provided details.',
            ];
        }

        return [
            'found' => true,
            'requires_activation' => $account->account_status === AlumniAccount::STATUS_PENDING_ACTIVATION,
            'account_status' => $account->account_status,
            'account_status_label' => AlumniAccount::STATUSES[$account->account_status] ?? $account->account_status,
            'masked_email' => $account->email ? $this->maskContactTarget((string) $account->email, AlumniAuthToken::CHANNEL_EMAIL) : null,
            'masked_mobile' => $account->mobile ? $this->maskContactTarget((string) $account->mobile, AlumniAuthToken::CHANNEL_MOBILE) : null,
            'activation_sent_at' => $account->activation_sent_at?->toIso8601String(),
            'activated_at' => $account->activated_at?->toIso8601String(),
        ];
    }

    public function resendActivationByIdentifier(array $data): array
    {
        $account = $this->findAccountByIdentifier($data);
        if (! $account) {
            $this->fail('No alumni account matched the provided details.', 'email');
        }

        return $this->resendActivation($account);
    }

    public function passwordResetStatus(array $data): array
    {
        $account = $this->findAccountByIdentifier($data);
        if (! $account) {
            return [
                'found' => false,
                'has_pending_reset' => false,
                'message' => 'No alumni account matched the provided details.',
            ];
        }
        $pending = AlumniAuthToken::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id)
            ->where('purpose', AlumniAuthToken::PURPOSE_PASSWORD_RESET)
            ->where('status', AlumniAuthToken::STATUS_PENDING)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>=', now());
            })
            ->orderByDesc('created_at')
            ->first();

        return [
            'found' => true,
            'has_pending_reset' => $pending !== null,
            'channel' => $pending?->channel,
            'masked_target' => $pending?->target ? $this->maskContactTarget((string) $pending->target, (string) $pending->channel) : null,
            'expires_at' => $pending?->expires_at?->toIso8601String(),
            'account_status' => $account->account_status,
        ];
    }

    protected function refreshAccountContacts(AlumniAccount $account): void
    {
        $contact = AlumniContact::where('tenant_id', $account->tenant_id)
            ->where('alumni_id', $account->alumni_id)
            ->first();
        if (! $contact) {
            return;
        }
        $email = $contact->email_personal ?: $contact->email_professional;
        $mobile = $contact->mobile_primary;
        $update = [];
        if (filled($email) && strtolower(trim((string) $email)) !== (string) $account->email) {
            $update['email'] = strtolower(trim((string) $email));
        }
        if (filled($mobile) && trim((string) $mobile) !== (string) $account->mobile) {
            $update['mobile'] = trim((string) $mobile);
        }
        if ($update !== []) {
            $account->update($update);
            $account->refresh();
        }
    }

    protected function dispatchActivation(AlumniAccount $account, bool $welcome = true, User|AlumniAccount|null $actor = null): array
    {
        $account->loadMissing('alumni');
        $alumni = $account->alumni;
        $tenant = Tenant::find($account->tenant_id);
        $schoolName = $tenant?->name ?: ($tenant?->name_en ?: config('app.name'));
        $email = filled($account->email) ? $account->email : null;
        $mobile = filled($account->mobile) ? $account->mobile : null;

        if (! $email && ! $mobile) {
            return [
                'sent' => false,
                'channels' => [],
                'message' => 'No email or mobile number is available for activation.',
            ];
        }

        $code = $this->generateOtp();
        $token = Str::random(64);
        $expiresMinutes = 2880;
        $expiresAt = now()->addMinutes($expiresMinutes);
        $baseUrl = rtrim((string) config('app.url'), '/');
        $activationUrl = $baseUrl.'/api/v1/alumni/auth/activate?token='.$token;
        $profileUrl = $baseUrl.'/alumni/portal/profile';
        $alumniName = $alumni?->full_name_en ?? 'Alumni';
        $alumniCode = $alumni?->alumni_id ?? '';

        $channels = [];
        if ($email) {
            $this->issueAlumniAuthToken($account, AlumniAuthToken::PURPOSE_ACTIVATION, AlumniAuthToken::CHANNEL_EMAIL, $email, $expiresMinutes, $token, $code, [
                'alumni_name' => $alumniName,
                'masked_target' => $this->maskContactTarget($email, AlumniAuthToken::CHANNEL_EMAIL),
            ]);
            $channels[] = 'email';
        }
        if ($mobile) {
            $this->issueAlumniAuthToken($account, AlumniAuthToken::PURPOSE_ACTIVATION, AlumniAuthToken::CHANNEL_MOBILE, $mobile, $expiresMinutes, null, $code, [
                'alumni_name' => $alumniName,
                'masked_target' => $this->maskContactTarget($mobile, AlumniAuthToken::CHANNEL_MOBILE),
            ]);
            $channels[] = 'mobile';
        }

        if ($welcome && $email) {
            $this->sendAlumniNotification($account->tenant_id, 'alumni.welcome', 'email', [
                'alumni_name' => $alumniName,
                'alumni_id' => $alumniCode,
                'activation_url' => $activationUrl,
                'profile_url' => $profileUrl,
                'message' => 'Welcome to the alumni portal. Activate your account and complete your profile.',
                'school_name' => $schoolName,
                'date' => now()->toDateString(),
            ], $email);
        }

        $otpVariables = [
            'alumni_name' => $alumniName,
            'alumni_id' => $alumniCode,
            'activation_code' => $code,
            'otp_code' => $code,
            'expiry_minutes' => (string) $expiresMinutes,
            'expiry_date' => $expiresAt->toDateTimeString(),
            'profile_url' => $profileUrl,
            'message' => 'Your alumni portal activation OTP is '.$code.'.',
            'school_name' => $schoolName,
        ];
        if ($email) {
            $this->sendAlumniNotification($account->tenant_id, 'alumni.activation_otp', 'email', $otpVariables, $email);
        }
        if ($mobile) {
            $this->sendAlumniNotification($account->tenant_id, 'alumni.activation_otp', 'sms', $otpVariables, null, $mobile);
        }

        $account->forceFill(['activation_sent_at' => now()])->save();

        $this->alumniLogAudit($account->tenant_id, $actor, 'alumni_portal_activation_sent', 'alumni_account', $account->id, null, [
            'channels' => $channels,
            'email' => $email,
            'mobile' => $mobile,
        ]);

        return [
            'sent' => true,
            'channels' => $channels,
            'email_sent' => (bool) $email,
            'mobile_sent' => (bool) $mobile,
            'masked_email' => $email ? $this->maskContactTarget($email, AlumniAuthToken::CHANNEL_EMAIL) : null,
            'masked_mobile' => $mobile ? $this->maskContactTarget($mobile, AlumniAuthToken::CHANNEL_MOBILE) : null,
            'expires_at' => $expiresAt->toIso8601String(),
            'expiry_minutes' => $expiresMinutes,
        ];
    }

    public function activate(array $data): array
    {
        $account = $this->findAccountByIdentifier($data);
        if (! $account) {
            $this->fail('Invalid activation details.', 'email');
        }
        if (! in_array($account->account_status, [AlumniAccount::STATUS_PENDING_ACTIVATION], true)) {
            $this->fail('This alumni account is not awaiting activation.', 'status');
        }

        $password = (string) ($data['password'] ?? '');
        if (strlen($password) < 8) {
            $this->fail('Password must be at least 8 characters.', 'password');
        }
        if (array_key_exists('password_confirmation', $data) && (string) $data['password_confirmation'] !== $password) {
            $this->fail('Password confirmation does not match.', 'password');
        }

        $token = $this->verifyAuthToken($account, AlumniAuthToken::PURPOSE_ACTIVATION, $data);

        $account->forceFill([
            'password_hash' => Hash::make($password),
            'account_status' => AlumniAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'failed_login_count' => 0,
            'locked_until' => null,
            'email_verified_at' => $token->channel === AlumniAuthToken::CHANNEL_EMAIL ? ($account->email_verified_at ?? now()) : $account->email_verified_at,
            'mobile_verified_at' => $token->channel === AlumniAuthToken::CHANNEL_MOBILE ? ($account->mobile_verified_at ?? now()) : $account->mobile_verified_at,
        ])->save();

        AlumniAuthToken::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id)
            ->where('purpose', AlumniAuthToken::PURPOSE_ACTIVATION)
            ->where('status', AlumniAuthToken::STATUS_PENDING)
            ->update(['status' => AlumniAuthToken::STATUS_USED, 'used_at' => now()]);

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_account_activated', 'alumni_account', $account->id, [
            'account_status' => AlumniAccount::STATUS_PENDING_ACTIVATION,
        ], [
            'account_status' => AlumniAccount::STATUS_ACTIVE,
            'channel' => $token->channel,
        ]);

        $this->notifyPortal(
            $account,
            'Welcome to the Alumni Portal',
            'Your account is active. Complete your profile to unlock all alumni network features.',
            AlumniPortalNotification::TYPE_ACCOUNT,
            'alumni.welcome',
            ['profile_completion_required' => ! (bool) $account->alumni?->is_profile_complete],
            '/alumni/portal/profile'
        );

        return [
            'account' => $this->accountPayload($account->fresh()),
            'profile_prompt' => [
                'is_profile_complete' => (bool) ($account->alumni?->is_profile_complete ?? false),
                'profile_completion_percent' => (int) ($account->alumni?->profile_completion_percent ?? 0),
                'profile_url' => '/alumni/portal/profile',
                'message' => 'Your account is activated. Please complete your profile.',
            ],
        ];
    }

    public function login(array $data, Request $request): array
    {
        $account = $this->findAccountByIdentifier($data);
        if (! $account) {
            $this->fail('The provided credentials are incorrect.', 'email');
        }

        $blocked = $this->assertAccountCanLogin($account);
        if ($blocked !== null) {
            $this->fail($blocked, 'account_status');
        }

        if ($account->locked_until && now()->lessThan($account->locked_until)) {
            $this->recordLoginHistory($account, AlumniAccount::LOGIN_EMAIL_PASSWORD, AlumniLoginHistory::STATUS_BLOCKED, $request, false, 'Account temporarily locked due to failed login attempts.');
            $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_login_failed', 'alumni_account', $account->id, null, [
                'reason' => 'locked',
            ], false, 'Account temporarily locked.');
            $this->fail('Too many failed login attempts. Please try again later.', 'email');
        }

        $password = (string) ($data['password'] ?? '');
        if (! filled($account->password_hash) || ! Hash::check($password, (string) $account->password_hash)) {
            $failed = (int) $account->failed_login_count + 1;
            $account->forceFill([
                'failed_login_count' => $failed,
                'locked_until' => $failed >= 5 ? now()->addMinutes(15) : $account->locked_until,
            ])->save();
            $this->recordLoginHistory($account, AlumniAccount::LOGIN_EMAIL_PASSWORD, AlumniLoginHistory::STATUS_FAILED, $request, false, 'Invalid password.');
            $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_login_failed', 'alumni_account', $account->id, null, [
                'reason' => 'invalid_credentials',
                'failed_login_count' => $failed,
            ], false, 'Invalid credentials.');
            $this->fail('The provided credentials are incorrect.', 'email');
        }

        return $this->finishPrimaryAuth($account, AlumniAccount::LOGIN_EMAIL_PASSWORD, $request);
    }

    protected function finishPrimaryAuth(AlumniAccount $account, string $method, Request $request): array
    {
        if ($account->two_factor_enabled && $method !== AlumniAccount::LOGIN_MOBILE_OTP) {
            return $this->createTwoFactorChallenge($account, $method);
        }

        return $this->completeLogin($account, $method, $request);
    }

    protected function createTwoFactorChallenge(AlumniAccount $account, string $baseMethod): array
    {
        $preferred = $account->two_factor_method === AlumniAccount::TWO_FACTOR_EMAIL ? AlumniAuthToken::CHANNEL_EMAIL : AlumniAuthToken::CHANNEL_MOBILE;
        $target = $preferred === AlumniAuthToken::CHANNEL_EMAIL ? $account->email : $account->mobile;
        if (! filled($target)) {
            $preferred = $preferred === AlumniAuthToken::CHANNEL_EMAIL ? AlumniAuthToken::CHANNEL_MOBILE : AlumniAuthToken::CHANNEL_EMAIL;
            $target = $preferred === AlumniAuthToken::CHANNEL_EMAIL ? $account->email : $account->mobile;
        }
        if (! filled($target)) {
            $this->fail('No email or mobile number is available for two-factor authentication.', 'two_factor_method');
        }

        $code = $this->generateOtp();
        $expiresMinutes = 15;
        $token = $this->issueAlumniAuthToken(
            $account,
            AlumniAuthToken::PURPOSE_TWO_FACTOR,
            $preferred,
            (string) $target,
            $expiresMinutes,
            null,
            $code,
            ['base_method' => $baseMethod]
        );

        $alumni = $account->alumni;
        $tenant = Tenant::find($account->tenant_id);
        $variables = [
            'alumni_name' => $alumni?->full_name_en ?? 'Alumni',
            'alumni_id' => $alumni?->alumni_id ?? '',
            'otp_code' => $code,
            'login_method' => AlumniAccount::LOGIN_METHODS[$baseMethod] ?? $baseMethod,
            'expiry_minutes' => (string) $expiresMinutes,
            'expiry_date' => $token->expires_at?->toDateTimeString(),
            'message' => 'Your alumni portal two-factor authentication code is '.$code.'.',
            'school_name' => $tenant?->name ?: config('app.name'),
        ];

        if ($preferred === AlumniAuthToken::CHANNEL_EMAIL) {
            $this->sendAlumniNotification($account->tenant_id, 'alumni.two_factor', 'email', $variables, (string) $target);
        } else {
            $this->sendAlumniNotification($account->tenant_id, 'alumni.two_factor', 'sms', $variables, null, (string) $target);
        }

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_two_factor_sent', 'alumni_account', $account->id, null, [
            'channel' => $preferred,
            'login_method' => $baseMethod,
        ]);

        return [
            'requires_two_factor' => true,
            'challenge_id' => $token->id,
            'channel' => $preferred,
            'masked_target' => $this->maskContactTarget((string) $target, $preferred),
            'expires_at' => $token->expires_at?->toIso8601String(),
            'expiry_minutes' => $expiresMinutes,
            'message' => 'A two-factor authentication code has been sent.',
        ];
    }

    public function verifyTwoFactor(array $data, Request $request): array
    {
        $account = null;
        $challengeId = $data['challenge_id'] ?? null;
        if (filled($challengeId)) {
            if (! Str::isUuid((string) $challengeId)) {
                $this->fail('Invalid two-factor challenge.', 'challenge_id');
            }
            $token = AlumniAuthToken::where('purpose', AlumniAuthToken::PURPOSE_TWO_FACTOR)->find($challengeId);
            if (! $token) {
                $this->fail('Invalid or expired two-factor challenge.', 'challenge_id');
            }
            $account = AlumniAccount::find($token->account_id);
        } else {
            $account = $this->findAccountByIdentifier($data);
        }
        if (! $account) {
            $this->fail('Invalid two-factor authentication details.', 'otp');
        }

        $blocked = $this->assertAccountCanLogin($account);
        if ($blocked !== null) {
            $this->fail($blocked, 'account_status');
        }

        $this->verifyAuthToken($account, AlumniAuthToken::PURPOSE_TWO_FACTOR, $data);

        return $this->completeLogin($account, AlumniAccount::LOGIN_TWO_FACTOR, $request);
    }

    public function requestLoginOtp(array $data): array
    {
        $mobile = trim((string) ($data['mobile'] ?? ''));
        if ($mobile === '') {
            $this->fail('Mobile number is required.', 'mobile');
        }
        $account = $this->findAccountByIdentifier(['mobile' => $mobile, 'tenant' => $data['tenant'] ?? null, 'tenant_id' => $data['tenant_id'] ?? null]);
        if (! $account) {
            $this->fail('No alumni account found for this mobile number.', 'mobile');
        }
        $blocked = $this->assertAccountCanLogin($account);
        if ($blocked !== null) {
            $this->fail($blocked, 'account_status');
        }
        if (! filled($account->mobile)) {
            $this->fail('No mobile number is linked with this alumni account.', 'mobile');
        }

        $code = $this->generateOtp();
        $expiresMinutes = 15;
        $token = $this->issueAlumniAuthToken(
            $account,
            AlumniAuthToken::PURPOSE_LOGIN_OTP,
            AlumniAuthToken::CHANNEL_MOBILE,
            (string) $account->mobile,
            $expiresMinutes,
            null,
            $code
        );
        $alumni = $account->alumni;
        $tenant = Tenant::find($account->tenant_id);
        $variables = [
            'alumni_name' => $alumni?->full_name_en ?? 'Alumni',
            'alumni_id' => $alumni?->alumni_id ?? '',
            'otp_code' => $code,
            'expiry_minutes' => (string) $expiresMinutes,
            'expiry_date' => $token->expires_at?->toDateTimeString(),
            'message' => 'Your alumni portal login OTP is '.$code.'.',
            'school_name' => $tenant?->name ?: config('app.name'),
        ];
        $this->sendAlumniNotification($account->tenant_id, 'alumni.login_otp', 'sms', $variables, null, (string) $account->mobile);
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_login_otp_sent', 'alumni_account', $account->id, null, [
            'channel' => AlumniAuthToken::CHANNEL_MOBILE,
        ]);

        return [
            'sent' => true,
            'channel' => AlumniAuthToken::CHANNEL_MOBILE,
            'masked_target' => $this->maskContactTarget((string) $account->mobile, AlumniAuthToken::CHANNEL_MOBILE),
            'expires_at' => $token->expires_at?->toIso8601String(),
            'expiry_minutes' => $expiresMinutes,
        ];
    }

    public function verifyLoginOtp(array $data, Request $request): array
    {
        $mobile = trim((string) ($data['mobile'] ?? ''));
        if ($mobile === '') {
            $this->fail('Mobile number is required.', 'mobile');
        }
        $account = $this->findAccountByIdentifier(['mobile' => $mobile, 'tenant' => $data['tenant'] ?? null, 'tenant_id' => $data['tenant_id'] ?? null]);
        if (! $account) {
            $this->fail('No alumni account found for this mobile number.', 'mobile');
        }
        $blocked = $this->assertAccountCanLogin($account);
        if ($blocked !== null) {
            $this->fail($blocked, 'account_status');
        }

        $this->verifyAuthToken($account, AlumniAuthToken::PURPOSE_LOGIN_OTP, $data);

        return $this->completeLogin($account, AlumniAccount::LOGIN_MOBILE_OTP, $request);
    }

    public function socialLogin(array $data, string $provider, Request $request): array
    {
        $provider = strtolower($provider);
        if (! in_array($provider, ['google', 'facebook'], true)) {
            $this->fail('Unsupported social login provider.', 'provider');
        }

        $clientId = config("services.{$provider}.client_id") ?: env(strtoupper($provider).'_CLIENT_ID');
        if (! filled($clientId)) {
            $this->fail(ucfirst($provider).' login is not configured.', 'provider');
        }
        $accessToken = trim((string) ($data['access_token'] ?? ''));
        if ($accessToken === '') {
            $this->fail('Social access token is required.', 'access_token');
        }

        try {
            if ($provider === 'google') {
                $response = Http::timeout(15)->get('https://www.googleapis.com/oauth2/v3/userinfo', [
                    'access_token' => $accessToken,
                ]);
                $payload = $response->json();
                $providerId = $payload['sub'] ?? null;
                $email = $payload['email'] ?? null;
            } else {
                $response = Http::timeout(15)->get('https://graph.facebook.com/me', [
                    'fields' => 'id,name,email',
                    'access_token' => $accessToken,
                ]);
                $payload = $response->json();
                $providerId = $payload['id'] ?? null;
                $email = $payload['email'] ?? null;
            }
        } catch (\Throwable) {
            $this->fail('Social login authentication failed.', 'access_token');
        }

        if (! $response->successful() || ! filled($providerId)) {
            $this->fail('Social login authentication failed.', 'access_token');
        }

        $column = $provider === 'google' ? 'google_id' : 'facebook_id';
        $account = AlumniAccount::where($column, (string) $providerId)->first();
        if (! $account && filled($email)) {
            $account = $this->findAccountByIdentifier(['email' => $email, 'tenant' => $data['tenant'] ?? null, 'tenant_id' => $data['tenant_id'] ?? null]);
        }
        if (! $account) {
            $this->fail('No alumni account matches this social account. Please activate your account first.', 'email');
        }

        if ($account->account_status === AlumniAccount::STATUS_PENDING_ACTIVATION) {
            if (! filled($email) || strtolower((string) $email) !== strtolower((string) $account->email)) {
                $this->fail('Activate your alumni account before using social login.', 'account_status');
            }
            $account->forceFill([
                'account_status' => AlumniAccount::STATUS_ACTIVE,
                'activated_at' => now(),
                'email_verified_at' => $account->email_verified_at ?? now(),
            ])->save();
        }

        $blocked = $this->assertAccountCanLogin($account);
        if ($blocked !== null) {
            $this->fail($blocked, 'account_status');
        }

        $account->forceFill([$column => (string) $providerId])->save();

        return $this->finishPrimaryAuth(
            $account,
            $provider === 'google' ? AlumniAccount::LOGIN_GOOGLE : AlumniAccount::LOGIN_FACEBOOK,
            $request
        );
    }

    public function forgotPassword(array $data): array
    {
        $account = $this->findAccountByIdentifier($data);
        $genericMessage = 'If an alumni account matches the provided details, a password reset code has been sent.';
        if (! $account) {
            return ['sent' => true, 'message' => $genericMessage];
        }
        if (! in_array($account->account_status, [AlumniAccount::STATUS_ACTIVE, AlumniAccount::STATUS_DELETION_REQUESTED], true)) {
            return ['sent' => true, 'message' => $genericMessage];
        }

        $email = filled($data['email'] ?? null) ? strtolower(trim((string) $data['email'])) : null;
        $mobile = filled($data['mobile'] ?? null) ? trim((string) $data['mobile']) : null;
        $alumni = $account->alumni;
        $tenant = Tenant::find($account->tenant_id);
        $schoolName = $tenant?->name ?: config('app.name');
        $baseUrl = rtrim((string) config('app.url'), '/');

        if ($email && filled($account->email) && strtolower((string) $account->email) === $email) {
            $token = Str::random(64);
            $code = $this->generateOtp();
            $expiresMinutes = 60;
            $row = $this->issueAlumniAuthToken($account, AlumniAuthToken::PURPOSE_PASSWORD_RESET, AlumniAuthToken::CHANNEL_EMAIL, $account->email, $expiresMinutes, $token, $code);
            $variables = [
                'alumni_name' => $alumni?->full_name_en ?? 'Alumni',
                'alumni_id' => $alumni?->alumni_id ?? '',
                'reset_url' => $baseUrl.'/api/v1/alumni/auth/reset-password?token='.$token,
                'otp_code' => $code,
                'expiry_minutes' => (string) $expiresMinutes,
                'expiry_date' => $row->expires_at?->toDateTimeString(),
                'message' => 'Use the link or OTP below to reset your alumni portal password.',
                'school_name' => $schoolName,
            ];
            $this->sendAlumniNotification($account->tenant_id, 'alumni.password_reset', 'email', $variables, (string) $account->email);
            $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_password_reset_requested', 'alumni_account', $account->id, null, [
                'channel' => AlumniAuthToken::CHANNEL_EMAIL,
            ]);

            return [
                'sent' => true,
                'channel' => AlumniAuthToken::CHANNEL_EMAIL,
                'masked_target' => $this->maskContactTarget((string) $account->email, AlumniAuthToken::CHANNEL_EMAIL),
                'expires_at' => $row->expires_at?->toIso8601String(),
                'expiry_minutes' => $expiresMinutes,
                'message' => $genericMessage,
            ];
        }

        if ($mobile && filled($account->mobile) && (string) $account->mobile === $mobile) {
            $code = $this->generateOtp();
            $expiresMinutes = 15;
            $row = $this->issueAlumniAuthToken($account, AlumniAuthToken::PURPOSE_PASSWORD_RESET, AlumniAuthToken::CHANNEL_MOBILE, $account->mobile, $expiresMinutes, null, $code);
            $variables = [
                'alumni_name' => $alumni?->full_name_en ?? 'Alumni',
                'alumni_id' => $alumni?->alumni_id ?? '',
                'otp_code' => $code,
                'expiry_minutes' => (string) $expiresMinutes,
                'expiry_date' => $row->expires_at?->toDateTimeString(),
                'message' => 'Your alumni portal password reset OTP is '.$code.'.',
                'school_name' => $schoolName,
            ];
            $this->sendAlumniNotification($account->tenant_id, 'alumni.password_reset', 'sms', $variables, null, (string) $account->mobile);
            $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_password_reset_requested', 'alumni_account', $account->id, null, [
                'channel' => AlumniAuthToken::CHANNEL_MOBILE,
            ]);

            return [
                'sent' => true,
                'channel' => AlumniAuthToken::CHANNEL_MOBILE,
                'masked_target' => $this->maskContactTarget((string) $account->mobile, AlumniAuthToken::CHANNEL_MOBILE),
                'expires_at' => $row->expires_at?->toIso8601String(),
                'expiry_minutes' => $expiresMinutes,
                'message' => $genericMessage,
            ];
        }

        return ['sent' => true, 'message' => $genericMessage];
    }

    public function resetPassword(array $data): array
    {
        $account = $this->findAccountByIdentifier($data);
        if (! $account) {
            $this->fail('Invalid or expired password reset request.', 'token');
        }
        $password = (string) ($data['password'] ?? '');
        if (strlen($password) < 8) {
            $this->fail('Password must be at least 8 characters.', 'password');
        }
        if (array_key_exists('password_confirmation', $data) && (string) $data['password_confirmation'] !== $password) {
            $this->fail('Password confirmation does not match.', 'password');
        }

        $this->verifyAuthToken($account, AlumniAuthToken::PURPOSE_PASSWORD_RESET, $data);

        $account->forceFill([
            'password_hash' => Hash::make($password),
            'failed_login_count' => 0,
            'locked_until' => null,
        ])->save();
        $account->tokens()->delete();

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_password_reset', 'alumni_account', $account->id);
        $this->notifyPortal($account, 'Password Reset Successful', 'Your alumni portal password has been changed.', AlumniPortalNotification::TYPE_ACCOUNT, 'alumni.password_reset');

        return ['message' => 'Password reset successfully. You can now login with your new password.'];
    }

    public function changePassword(AlumniAccount $account, array $data): array
    {
        $this->requirePasswordConfirmation($account, $data);
        $password = (string) ($data['new_password'] ?? $data['password'] ?? '');
        if (strlen($password) < 8) {
            $this->fail('New password must be at least 8 characters.', 'new_password');
        }
        if (array_key_exists('new_password_confirmation', $data) && (string) $data['new_password_confirmation'] !== $password) {
            $this->fail('New password confirmation does not match.', 'new_password');
        }
        $account->forceFill(['password_hash' => Hash::make($password)])->save();
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_password_changed', 'alumni_account', $account->id);
        $this->notifyPortal($account, 'Password Changed', 'Your alumni portal password was changed successfully.', AlumniPortalNotification::TYPE_ACCOUNT, 'alumni.password_changed');

        return ['message' => 'Password changed successfully.'];
    }

    public function enableTwoFactor(AlumniAccount $account, array $data): array
    {
        $this->requirePasswordConfirmation($account, $data);
        $method = (string) ($data['method'] ?? AlumniAccount::TWO_FACTOR_SMS);
        if (! array_key_exists($method, AlumniAccount::TWO_FACTOR_METHODS)) {
            $this->fail('Invalid two-factor authentication method.', 'method');
        }
        if ($method === AlumniAccount::TWO_FACTOR_EMAIL && ! filled($account->email)) {
            $this->fail('No email address is available for two-factor authentication.', 'method');
        }
        if ($method === AlumniAccount::TWO_FACTOR_SMS && ! filled($account->mobile)) {
            $this->fail('No mobile number is available for two-factor authentication.', 'method');
        }
        $old = ['two_factor_enabled' => (bool) $account->two_factor_enabled, 'two_factor_method' => $account->two_factor_method];
        $account->forceFill(['two_factor_enabled' => true, 'two_factor_method' => $method])->save();
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_two_factor_updated', 'alumni_account', $account->id, $old, [
            'two_factor_enabled' => true,
            'two_factor_method' => $method,
        ]);

        return $this->twoFactorPayload($account->fresh());
    }

    public function disableTwoFactor(AlumniAccount $account, array $data): array
    {
        $this->requirePasswordConfirmation($account, $data);
        $old = ['two_factor_enabled' => (bool) $account->two_factor_enabled, 'two_factor_method' => $account->two_factor_method];
        $account->forceFill(['two_factor_enabled' => false, 'two_factor_method' => null])->save();
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_two_factor_updated', 'alumni_account', $account->id, $old, [
            'two_factor_enabled' => false,
            'two_factor_method' => null,
        ]);

        return $this->twoFactorPayload($account->fresh());
    }

    protected function requirePasswordConfirmation(AlumniAccount $account, array $data): void
    {
        $current = (string) ($data['current_password'] ?? '');
        if ($current === '' || ! filled($account->password_hash) || ! Hash::check($current, (string) $account->password_hash)) {
            $this->fail('Current password is incorrect.', 'current_password');
        }
    }

    protected function twoFactorPayload(AlumniAccount $account): array
    {
        return [
            'two_factor_enabled' => (bool) $account->two_factor_enabled,
            'two_factor_method' => $account->two_factor_method,
            'two_factor_method_label' => AlumniAccount::TWO_FACTOR_METHODS[$account->two_factor_method] ?? null,
            'available_methods' => $this->keyOptions(AlumniAccount::TWO_FACTOR_METHODS),
            'email_available' => filled($account->email),
            'mobile_available' => filled($account->mobile),
        ];
    }

    public function reactivate(array $data, Request $request): array
    {
        $account = $this->findAccountByIdentifier($data);
        if (! $account) {
            $this->fail('The provided credentials are incorrect.', 'email');
        }
        if ($account->account_status !== AlumniAccount::STATUS_DEACTIVATED) {
            $this->fail('This alumni account is not deactivated.', 'status');
        }
        $password = (string) ($data['password'] ?? '');
        if (! filled($account->password_hash) || ! Hash::check($password, (string) $account->password_hash)) {
            $this->recordLoginHistory($account, AlumniAccount::LOGIN_EMAIL_PASSWORD, AlumniLoginHistory::STATUS_FAILED, $request, false, 'Invalid password during reactivation.');
            $this->fail('The provided credentials are incorrect.', 'email');
        }

        $old = ['account_status' => $account->account_status, 'deactivated_at' => $account->deactivated_at?->toIso8601String()];
        $account->forceFill([
            'account_status' => AlumniAccount::STATUS_ACTIVE,
            'deactivated_at' => null,
            'deactivation_reason' => null,
            'failed_login_count' => 0,
            'locked_until' => null,
        ])->save();

        $alumni = $account->alumni;
        $tenant = Tenant::find($account->tenant_id);
        $this->sendAlumniNotification($account->tenant_id, 'alumni.account_reactivated', 'email', [
            'alumni_name' => $alumni?->full_name_en ?? 'Alumni',
            'alumni_id' => $alumni?->alumni_id ?? '',
            'account_status' => AlumniAccount::STATUSES[AlumniAccount::STATUS_ACTIVE],
            'message' => 'Your alumni portal account has been reactivated.',
            'school_name' => $tenant?->name ?: config('app.name'),
            'date' => now()->toDateString(),
        ], $account->email);
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_account_reactivated', 'alumni_account', $account->id, $old, [
            'account_status' => AlumniAccount::STATUS_ACTIVE,
        ]);
        $this->notifyPortal($account, 'Account Reactivated', 'Welcome back! Your alumni portal account is active again.', AlumniPortalNotification::TYPE_ACCOUNT, 'alumni.account_reactivated');

        return $this->finishPrimaryAuth($account->fresh(), AlumniAccount::LOGIN_EMAIL_PASSWORD, $request);
    }

    public function deactivate(AlumniAccount $account, array $data): array
    {
        $this->requirePasswordConfirmation($account, $data);
        $reason = $data['reason'] ?? null;
        $old = ['account_status' => $account->account_status, 'deactivated_at' => $account->deactivated_at?->toIso8601String()];
        $account->forceFill([
            'account_status' => AlumniAccount::STATUS_DEACTIVATED,
            'deactivated_at' => now(),
            'deactivation_reason' => $reason,
        ])->save();
        $account->tokens()->delete();

        $alumni = $account->alumni;
        $tenant = Tenant::find($account->tenant_id);
        $this->sendAlumniNotification($account->tenant_id, 'alumni.account_deactivated', 'email', [
            'alumni_name' => $alumni?->full_name_en ?? 'Alumni',
            'alumni_id' => $alumni?->alumni_id ?? '',
            'account_status' => AlumniAccount::STATUSES[AlumniAccount::STATUS_DEACTIVATED],
            'reason' => (string) ($reason ?? ''),
            'message' => 'Your alumni portal account has been deactivated.',
            'school_name' => $tenant?->name ?: config('app.name'),
            'date' => now()->toDateString(),
        ], $account->email);
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_account_deactivated', 'alumni_account', $account->id, $old, [
            'account_status' => AlumniAccount::STATUS_DEACTIVATED,
            'reason' => $reason,
        ]);

        return ['message' => 'Your alumni account has been deactivated.'];
    }

    public function requestDeletion(AlumniAccount $account, array $data): array
    {
        $reason = $data['reason'] ?? null;
        $old = ['account_status' => $account->account_status, 'deletion_requested_at' => $account->deletion_requested_at?->toIso8601String()];
        $account->forceFill([
            'account_status' => AlumniAccount::STATUS_DELETION_REQUESTED,
            'deletion_requested_at' => now(),
            'deletion_reason' => $reason,
        ])->save();

        $alumni = $account->alumni;
        $tenant = Tenant::find($account->tenant_id);
        $this->sendAlumniNotification($account->tenant_id, 'alumni.account_deletion_requested', 'email', [
            'alumni_name' => $alumni?->full_name_en ?? 'Alumni',
            'alumni_id' => $alumni?->alumni_id ?? '',
            'account_status' => AlumniAccount::STATUSES[AlumniAccount::STATUS_DELETION_REQUESTED],
            'reason' => (string) ($reason ?? ''),
            'message' => 'Your alumni portal account deletion request has been received and is pending review.',
            'school_name' => $tenant?->name ?: config('app.name'),
            'date' => now()->toDateString(),
        ], $account->email);
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_deletion_requested', 'alumni_account', $account->id, $old, [
            'account_status' => AlumniAccount::STATUS_DELETION_REQUESTED,
            'reason' => $reason,
        ]);
        $this->notifyPortal($account, 'Deletion Request Received', 'Your account deletion request is pending admin review.', AlumniPortalNotification::TYPE_ACCOUNT, 'alumni.account_deletion_requested');

        return ['message' => 'Your account deletion request has been submitted for review.'];
    }

    public function dataExport(AlumniAccount $account): array
    {
        $account->loadMissing('alumni');
        $alumni = $account->alumni;
        $tenant = Tenant::find($account->tenant_id);

        $export = [
            'exported_at' => now()->toIso8601String(),
            'gdpr_note' => 'This export contains personal data stored in the alumni portal for the requesting alumni account.',
            'school' => [
                'id' => $tenant?->id,
                'name' => $tenant?->name ?: $tenant?->name_en,
                'slug' => $tenant?->slug,
            ],
            'account' => [
                'id' => $account->id,
                'email' => $account->email,
                'mobile' => $account->mobile,
                'account_status' => $account->account_status,
                'email_verified_at' => $account->email_verified_at?->toIso8601String(),
                'mobile_verified_at' => $account->mobile_verified_at?->toIso8601String(),
                'two_factor_enabled' => (bool) $account->two_factor_enabled,
                'two_factor_method' => $account->two_factor_method,
                'last_login_at' => $account->last_login_at?->toIso8601String(),
                'created_at' => $account->created_at?->toIso8601String(),
            ],
            'alumni_profile' => $alumni ? $alumni->only([
                'id', 'alumni_id', 'school_student_id', 'full_name_en', 'full_name_bn', 'date_of_birth',
                'gender', 'blood_group', 'religion', 'photo_url', 'photo_crop', 'admission_year',
                'graduation_year', 'last_class_name', 'last_section_name', 'final_gpa', 'final_grade',
                'result_summary', 'awards_achievements', 'co_curricular_activities', 'bio_about',
                'interests_hobbies', 'default_privacy', 'location_privacy', 'profile_completion_percent',
                'profile_completion_label', 'is_profile_complete', 'source', 'status', 'created_at',
            ]) : null,
            'contact' => AlumniContact::where('tenant_id', $account->tenant_id)->where('alumni_id', $account->alumni_id)->first()?->toArray(),
            'professional_profile' => $alumni?->professionalProfile?->toArray(),
            'career_history' => \App\Models\AlumniCareerHistory::where('tenant_id', $account->tenant_id)->where('alumni_id', $account->alumni_id)->get()->toArray(),
            'locations' => \App\Models\AlumniLocation::where('tenant_id', $account->tenant_id)->where('alumni_id', $account->alumni_id)->get()->toArray(),
            'education' => AlumniEducation::where('tenant_id', $account->tenant_id)->where('alumni_id', $account->alumni_id)->get()->toArray(),
            'privacy_settings' => AlumniPrivacySetting::where('tenant_id', $account->tenant_id)->where('alumni_id', $account->alumni_id)->get(['field_key', 'privacy'])->toArray(),
            'badges' => AlumniBadge::where('tenant_id', $account->tenant_id)->where('alumni_id', $account->alumni_id)->get()->toArray(),
            'connections' => AlumniConnection::where('tenant_id', $account->tenant_id)
                ->where(function ($q) use ($account) {
                    $q->where('requester_alumni_id', $account->alumni_id)->orWhere('addressee_alumni_id', $account->alumni_id);
                })->get()->toArray(),
            'event_invitations' => AlumniEventInvitee::where('tenant_id', $account->tenant_id)->where('alumni_id', $account->alumni_id)->get()->toArray(),
            'messages_sent' => AlumniMessage::where('tenant_id', $account->tenant_id)->where('sender_alumni_id', $account->alumni_id)->get(['id', 'thread_id', 'body', 'attachment_name', 'attachment_type', 'created_at'])->toArray(),
            'login_history' => AlumniLoginHistory::where('tenant_id', $account->tenant_id)->where('account_id', $account->id)->orderByDesc('logged_in_at')->limit(200)->get()->toArray(),
            'portal_notifications' => AlumniPortalNotification::where('tenant_id', $account->tenant_id)->where('account_id', $account->id)->orderByDesc('created_at')->limit(200)->get()->toArray(),
        ];

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_data_exported', 'alumni_account', $account->id);

        return $export;
    }

    public function loginHistory(AlumniAccount $account, int $perPage = 25): LengthAwarePaginator
    {
        return AlumniLoginHistory::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id)
            ->orderByDesc('logged_in_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniLoginHistory $history) => $this->loginHistoryPayload($history));
    }

    public function loginHistoryPayload(AlumniLoginHistory $history): array
    {
        return [
            'id' => $history->id,
            'login_method' => $history->login_method,
            'login_method_label' => AlumniAccount::LOGIN_METHODS[$history->login_method] ?? $history->login_method,
            'status' => $history->status,
            'status_label' => AlumniLoginHistory::STATUSES[$history->status] ?? $history->status,
            'ip_address' => $history->ip_address,
            'device' => $history->device,
            'location' => $history->location,
            'is_suspicious' => (bool) $history->is_suspicious,
            'suspicious_reason' => $history->suspicious_reason,
            'logged_in_at' => $history->logged_in_at?->toIso8601String(),
            'created_at' => $history->created_at?->toIso8601String(),
        ];
    }

    public function securityOverview(AlumniAccount $account): array
    {
        $history = AlumniLoginHistory::where('tenant_id', $account->tenant_id)->where('account_id', $account->id);

        return [
            'account_status' => $account->account_status,
            'account_status_label' => AlumniAccount::STATUSES[$account->account_status] ?? $account->account_status,
            'two_factor' => $this->twoFactorPayload($account),
            'last_login_at' => $account->last_login_at?->toIso8601String(),
            'last_login_ip' => $account->last_login_ip,
            'last_login_method' => $account->last_login_method,
            'last_login_method_label' => AlumniAccount::LOGIN_METHODS[$account->last_login_method] ?? $account->last_login_method,
            'failed_login_count' => (int) $account->failed_login_count,
            'locked_until' => $account->locked_until?->toIso8601String(),
            'is_locked' => $account->locked_until !== null && now()->lessThan($account->locked_until),
            'total_logins' => (clone $history)->where('status', AlumniLoginHistory::STATUS_SUCCESS)->count(),
            'suspicious_logins' => (clone $history)->where('is_suspicious', true)->count(),
            'recent_logins' => (clone $history)->orderByDesc('logged_in_at')->limit(10)->get()->map(fn (AlumniLoginHistory $row) => $this->loginHistoryPayload($row))->values()->all(),
            'deletion_requested_at' => $account->deletion_requested_at?->toIso8601String(),
            'deletion_reason' => $account->deletion_reason,
        ];
    }

    public function logout(AlumniAccount $account, Request $request): array
    {
        $token = $account->currentAccessToken();
        if ($token) {
            $token->delete();
        }
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_logout', 'alumni_account', $account->id, null, [
            'ip' => $request->ip(),
        ]);

        return ['message' => 'Logged out successfully.'];
    }

    public function accountPayload(AlumniAccount $account): array
    {
        $account->loadMissing('alumni.batch');

        return [
            'id' => $account->id,
            'tenant_id' => $account->tenant_id,
            'alumni_id' => $account->alumni_id,
            'alumni_code' => $account->alumni?->alumni_id,
            'full_name_en' => $account->alumni?->full_name_en,
            'full_name_bn' => $account->alumni?->full_name_bn,
            'email' => $account->email,
            'mobile' => $account->mobile,
            'account_status' => $account->account_status,
            'account_status_label' => AlumniAccount::STATUSES[$account->account_status] ?? $account->account_status,
            'email_verified' => $account->email_verified_at !== null,
            'mobile_verified' => $account->mobile_verified_at !== null,
            'two_factor_enabled' => (bool) $account->two_factor_enabled,
            'two_factor_method' => $account->two_factor_method,
            'last_login_at' => $account->last_login_at?->toIso8601String(),
            'last_login_method' => $account->last_login_method,
            'activated_at' => $account->activated_at?->toIso8601String(),
            'deletion_requested_at' => $account->deletion_requested_at?->toIso8601String(),
            'profile_completion_percent' => (int) ($account->alumni?->profile_completion_percent ?? 0),
            'is_profile_complete' => (bool) ($account->alumni?->is_profile_complete ?? false),
            'batch' => $account->alumni?->batch ? [
                'id' => $account->alumni->batch->id,
                'name' => $account->alumni->batch->name,
                'graduation_year' => $account->alumni->batch->graduation_year,
            ] : null,
        ];
    }

    protected function assertAccountCanLogin(AlumniAccount $account): ?string
    {
        if ($account->account_status === AlumniAccount::STATUS_PENDING_ACTIVATION) {
            return 'Your alumni account is not activated yet. Please activate your account first.';
        }
        if ($account->account_status === AlumniAccount::STATUS_DEACTIVATED) {
            return 'Your alumni account is deactivated. Please reactivate your account to login.';
        }
        if ($account->account_status === AlumniAccount::STATUS_DELETED) {
            return 'This alumni account has been deleted.';
        }
        if (! in_array($account->account_status, [AlumniAccount::STATUS_ACTIVE, AlumniAccount::STATUS_DELETION_REQUESTED], true)) {
            return 'Your alumni account is not active.';
        }

        return null;
    }

    protected function completeLogin(AlumniAccount $account, string $method, Request $request): array
    {
        $ip = $request->ip();
        $userAgent = substr((string) $request->userAgent(), 0, 500);
        $device = $this->deviceLabel($userAgent);
        $previous = AlumniLoginHistory::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id)
            ->where('status', AlumniLoginHistory::STATUS_SUCCESS)
            ->orderByDesc('logged_in_at')
            ->first();
        $suspicious = false;
        $reason = null;
        if ($previous) {
            if (filled($previous->ip_address) && filled($ip) && $previous->ip_address !== $ip) {
                $suspicious = true;
                $reason = 'Login from a new IP address ('.$ip.').';
            } elseif (filled($previous->device) && filled($device) && $previous->device !== $device) {
                $suspicious = true;
                $reason = 'Login from a new device/browser ('.$device.').';
            }
        }

        $token = $account->createToken('alumni-portal')->plainTextToken;
        $account->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $ip,
            'last_login_method' => $method,
            'last_user_agent' => $userAgent,
            'failed_login_count' => 0,
            'locked_until' => null,
        ])->save();

        $history = $this->recordLoginHistory($account, $method, AlumniLoginHistory::STATUS_SUCCESS, $request, $suspicious, $reason);

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_portal_login', 'alumni_account', $account->id, null, [
            'login_method' => $method,
            'ip_address' => $ip,
            'device' => $device,
            'suspicious' => $suspicious,
        ]);

        if ($suspicious) {
            $alumni = $account->alumni;
            $tenant = Tenant::find($account->tenant_id);
            $variables = [
                'alumni_name' => $alumni?->full_name_en ?? 'Alumni',
                'alumni_id' => $alumni?->alumni_id ?? '',
                'login_time' => now()->toDateTimeString(),
                'login_ip' => (string) $ip,
                'device' => $device,
                'login_method' => AlumniAccount::LOGIN_METHODS[$method] ?? $method,
                'suspicious_reason' => (string) $reason,
                'message' => 'Suspicious login detected on your alumni portal account.',
                'school_name' => $tenant?->name ?: config('app.name'),
            ];
            if (filled($account->email)) {
                $this->sendAlumniNotification($account->tenant_id, 'alumni.suspicious_login_alert', 'email', $variables, $account->email);
            }
            if (filled($account->mobile)) {
                $this->sendAlumniNotification($account->tenant_id, 'alumni.suspicious_login_alert', 'sms', $variables, null, $account->mobile);
            }
            $this->notifyPortal($account, 'Suspicious Login Alert', (string) $reason, AlumniPortalNotification::TYPE_ACCOUNT, 'alumni.suspicious_login_alert', [
                'ip_address' => $ip,
                'device' => $device,
            ]);
        }

        return [
            'requires_two_factor' => false,
            'token' => $token,
            'token_type' => 'Bearer',
            'account' => $this->accountPayload($account->fresh()),
            'login_history' => $this->loginHistoryPayload($history),
            'suspicious_login' => $suspicious,
            'suspicious_reason' => $reason,
        ];
    }

    protected function recordLoginHistory(
        AlumniAccount $account,
        string $method,
        string $status,
        Request $request,
        bool $suspicious = false,
        ?string $reason = null,
        array $metadata = []
    ): AlumniLoginHistory {
        $userAgent = substr((string) $request->userAgent(), 0, 500);

        return AlumniLoginHistory::create([
            'tenant_id' => $account->tenant_id,
            'account_id' => $account->id,
            'alumni_id' => $account->alumni_id,
            'login_method' => $method,
            'status' => $status,
            'ip_address' => $request->ip(),
            'user_agent' => $userAgent,
            'device' => $this->deviceLabel($userAgent),
            'is_suspicious' => $suspicious,
            'suspicious_reason' => $reason,
            'logged_in_at' => now(),
            'metadata' => $metadata ?: null,
        ]);
    }

    protected function deviceLabel(string $userAgent): string
    {
        if ($userAgent === '') {
            return 'Unknown device';
        }
        $platform = 'Desktop';
        if (Str::contains($userAgent, ['Android'])) {
            $platform = 'Android';
        } elseif (Str::contains($userAgent, ['iPhone', 'iPad', 'iOS'])) {
            $platform = 'iOS';
        } elseif (Str::contains($userAgent, ['Windows'])) {
            $platform = 'Windows';
        } elseif (Str::contains($userAgent, ['Mac OS', 'Macintosh'])) {
            $platform = 'macOS';
        } elseif (Str::contains($userAgent, ['Linux'])) {
            $platform = 'Linux';
        }
        $browser = 'Browser';
        if (Str::contains($userAgent, ['Edg/'])) {
            $browser = 'Edge';
        } elseif (Str::contains($userAgent, ['Chrome/'])) {
            $browser = 'Chrome';
        } elseif (Str::contains($userAgent, ['Firefox/'])) {
            $browser = 'Firefox';
        } elseif (Str::contains($userAgent, ['Safari/'])) {
            $browser = 'Safari';
        }

        return $platform.' / '.$browser;
    }

    protected function findAccountByIdentifier(array $data): ?AlumniAccount
    {
        $tenantId = $this->resolveTenantFilter($data);
        $email = filled($data['email'] ?? null) ? strtolower(trim((string) $data['email'])) : null;
        $mobile = filled($data['mobile'] ?? null) ? trim((string) $data['mobile']) : null;
        if (! $email && ! $mobile) {
            return null;
        }

        $query = AlumniAccount::query();
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }
        if ($email) {
            $query->whereRaw('LOWER(email) = ?', [$email]);
        } else {
            $query->where('mobile', $mobile);
        }
        $accounts = $query->limit(3)->get();
        if ($accounts->count() > 1) {
            $this->fail('Multiple alumni accounts matched. Please provide your school tenant.', 'tenant');
        }

        return $accounts->first();
    }

    protected function resolveTenantFilter(array $data): ?string
    {
        $tenant = $data['tenant_id'] ?? $data['tenant'] ?? null;
        if (! filled($tenant)) {
            return null;
        }
        if (Str::isUuid((string) $tenant)) {
            $found = Tenant::find((string) $tenant);
        } else {
            $found = Tenant::where('slug', (string) $tenant)->orWhere('name_en', (string) $tenant)->first();
        }
        if (! $found) {
            $this->fail('Invalid school tenant.', 'tenant');
        }

        return $found->id;
    }

    protected function verifyAuthToken(AlumniAccount $account, string $purpose, array $data): AlumniAuthToken
    {
        $tokenPlain = trim((string) ($data['token'] ?? ''));
        if ($tokenPlain !== '') {
            $row = AlumniAuthToken::where('tenant_id', $account->tenant_id)
                ->where('account_id', $account->id)
                ->where('purpose', $purpose)
                ->where('token_hash', hash('sha256', $tokenPlain))
                ->first();
            if (! $row) {
                $this->fail('Invalid or expired link.', 'token');
            }
            if ($row->status === AlumniAuthToken::STATUS_USED) {
                $this->fail('This link has already been used.', 'token');
            }
            if ($row->status !== AlumniAuthToken::STATUS_PENDING) {
                $this->fail('This link is no longer valid.', 'token');
            }
            if ($row->expires_at && now()->greaterThan($row->expires_at)) {
                $row->forceFill(['status' => AlumniAuthToken::STATUS_EXPIRED])->save();
                $this->fail('This link has expired.', 'token');
            }
            if ((int) $row->attempts >= (int) $row->max_attempts) {
                $row->forceFill(['status' => AlumniAuthToken::STATUS_FAILED])->save();
                $this->fail('Too many attempts. Please request a new code.', 'token');
            }
            $row->forceFill([
                'status' => AlumniAuthToken::STATUS_USED,
                'used_at' => now(),
                'attempts' => (int) $row->attempts + 1,
            ])->save();

            return $row;
        }

        $otpPlain = trim((string) ($data['otp'] ?? ''));
        if ($otpPlain === '') {
            $this->fail('Verification code or link is required.', 'otp');
        }

        $query = AlumniAuthToken::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id)
            ->where('purpose', $purpose)
            ->where('status', AlumniAuthToken::STATUS_PENDING);
        if (! empty($data['challenge_id']) && Str::isUuid((string) $data['challenge_id'])) {
            $query->where('id', $data['challenge_id']);
        }
        if (filled($data['email'] ?? null)) {
            $query->whereRaw('LOWER(target) = ?', [strtolower(trim((string) $data['email']))]);
        } elseif (filled($data['mobile'] ?? null)) {
            $query->where('target', trim((string) $data['mobile']));
        }
        $rows = $query->get();
        if ($rows->isEmpty()) {
            $this->fail('Invalid or expired verification code.', 'otp');
        }

        $matched = null;
        foreach ($rows as $row) {
            if ($row->expires_at && now()->greaterThan($row->expires_at)) {
                $row->forceFill(['status' => AlumniAuthToken::STATUS_EXPIRED])->save();
                continue;
            }
            if ((int) $row->attempts >= (int) $row->max_attempts) {
                $row->forceFill(['status' => AlumniAuthToken::STATUS_FAILED])->save();
                continue;
            }
            if (filled($row->code_hash) && hash_equals((string) $row->code_hash, hash('sha256', $otpPlain))) {
                $matched = $row;
                break;
            }
        }

        if (! $matched) {
            foreach ($rows as $row) {
                if ($row->status !== AlumniAuthToken::STATUS_PENDING) {
                    continue;
                }
                if ($row->expires_at && now()->greaterThan($row->expires_at)) {
                    $row->forceFill(['status' => AlumniAuthToken::STATUS_EXPIRED])->save();
                    continue;
                }
                $attempts = (int) $row->attempts + 1;
                $row->forceFill([
                    'attempts' => $attempts,
                    'status' => $attempts >= (int) $row->max_attempts ? AlumniAuthToken::STATUS_FAILED : AlumniAuthToken::STATUS_PENDING,
                ])->save();
            }
            $this->fail('Invalid or expired verification code.', 'otp');
        }

        $matched->forceFill([
            'status' => AlumniAuthToken::STATUS_USED,
            'used_at' => now(),
            'attempts' => (int) $matched->attempts + 1,
        ])->save();

        return $matched;
    }

    protected function generateOtp(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }
}
