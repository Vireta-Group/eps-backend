<?php

namespace App\Services\Certificate;

use App\Models\ApiKey;
use App\Models\ApiLog;
use App\Models\CertificateFakeAttempt;
use App\Models\CertificateHolderAlert;
use App\Models\CertificateIssuance;
use App\Models\CertificateRevocation;
use App\Models\CertificateSuspiciousReport;
use App\Models\CertificateVerificationLog;
use App\Models\CertificateVerificationSetting;
use App\Models\Employee;
use App\Models\Teacher;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateVerificationHelpers;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CertificateVerificationService
{
    use CertificateVerificationHelpers;

    public function __construct(
        protected NotificationEngine $engine
    ) {
    }

    // ===== Meta / Settings =====

    public function meta(string $tenantId): array
    {
        $settings = $this->verificationSettings($tenantId);
        $latestLogs = CertificateVerificationLog::where('tenant_id', $tenantId)->latest('verified_at')->limit(10)->get();

        return [
            'settings' => $this->verificationSettingsPayload($tenantId, $settings),
            'methods' => CertificateVerificationLog::METHODS,
            'sources' => CertificateVerificationLog::SOURCES,
            'results' => CertificateVerificationLog::RESULTS,
            'badges' => [
                'authentic' => $this->verificationBadge('authentic'),
                'invalid' => $this->verificationBadge('invalid'),
                'revoked' => $this->verificationBadge('revoked'),
                'expired' => $this->verificationBadge('expired'),
            ],
            'fake_attempt_types' => CertificateFakeAttempt::TYPES,
            'report_reasons' => CertificateSuspiciousReport::REASONS,
            'report_statuses' => CertificateSuspiciousReport::STATUSES,
            'report_outcomes' => CertificateSuspiciousReport::OUTCOMES,
            'revocation_reason_categories' => CertificateRevocation::REASON_CATEGORIES,
            'alert_types' => CertificateHolderAlert::TYPES,
            'counts' => [
                'total_verifications' => CertificateVerificationLog::where('tenant_id', $tenantId)->count(),
                'authentic' => CertificateVerificationLog::where('tenant_id', $tenantId)->where('result', 'authentic')->count(),
                'invalid' => CertificateVerificationLog::where('tenant_id', $tenantId)->where('result', 'invalid')->count(),
                'revoked' => CertificateVerificationLog::where('tenant_id', $tenantId)->where('result', 'revoked')->count(),
                'expired' => CertificateVerificationLog::where('tenant_id', $tenantId)->where('result', 'expired')->count(),
                'fake_attempts' => CertificateFakeAttempt::where('tenant_id', $tenantId)->count(),
                'open_reports' => CertificateSuspiciousReport::where('tenant_id', $tenantId)->whereIn('status', ['open', 'under_investigation'])->count(),
                'active_revocations' => CertificateRevocation::where('tenant_id', $tenantId)->where('status', 'active')->count(),
                'api_verifications' => CertificateVerificationLog::where('tenant_id', $tenantId)->where('source', 'api')->count(),
            ],
            'recent_logs' => $latestLogs->map(fn (CertificateVerificationLog $log) => $this->logPayload($log))->values()->all(),
            'verification_url_pattern' => url('/api/v1/certificates/verify/{certificate_number}'),
            'external_api' => [
                'post' => url('/api/external/certificates/verify'),
                'get' => url('/api/external/certificates/verify/{certificate_number}'),
                'auth_header' => 'X-Api-Key',
            ],
        ];
    }

    public function settingsShow(string $tenantId): array
    {
        return $this->verificationSettingsPayload($tenantId, $this->verificationSettings($tenantId));
    }

    public function settingsUpdate(string $tenantId, array $input, User $actor): array
    {
        $settings = $this->verificationSettings($tenantId);
        $allowed = [
            'portal_enabled', 'public_verification_enabled', 'require_name_match',
            'allow_offline_verification', 'offline_cache_hours', 'api_enabled',
            'api_rate_limit_per_min', 'fake_attempt_threshold', 'fake_attempt_window_minutes',
            'notify_admin_fake_attempts', 'notify_holder_new_location', 'notify_holder_on_revocation',
            'qr_error_correction', 'qr_size', 'qr_foreground_color', 'qr_background_color',
            'qr_quiet_zone', 'qr_border_width', 'qr_logo_enabled', 'qr_logo_url',
            'verification_page_title', 'verification_page_message', 'revocation_policy',
        ];
        $updates = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $input)) {
                $updates[$key] = $input[$key];
            }
        }
        if (isset($updates['qr_error_correction']) && ! array_key_exists((string) $updates['qr_error_correction'], CertificateVerificationSetting::ERROR_CORRECTION_LEVELS)) {
            $this->fail('qr_error_correction', 'Invalid QR error correction level.');
        }
        if (isset($updates['qr_size'])) {
            $updates['qr_size'] = max(64, min(2048, (int) $updates['qr_size']));
        }
        if (isset($updates['offline_cache_hours'])) {
            $updates['offline_cache_hours'] = max(1, min(168, (int) $updates['offline_cache_hours']));
        }
        if (isset($updates['api_rate_limit_per_min'])) {
            $updates['api_rate_limit_per_min'] = max(1, min(10000, (int) $updates['api_rate_limit_per_min']));
        }
        if (isset($updates['fake_attempt_threshold'])) {
            $updates['fake_attempt_threshold'] = max(1, min(100, (int) $updates['fake_attempt_threshold']));
        }
        if (isset($updates['fake_attempt_window_minutes'])) {
            $updates['fake_attempt_window_minutes'] = max(1, min(1440, (int) $updates['fake_attempt_window_minutes']));
        }
        if (isset($updates['qr_quiet_zone'])) {
            $updates['qr_quiet_zone'] = max(0, min(20, (int) $updates['qr_quiet_zone']));
        }
        if (isset($updates['qr_border_width'])) {
            $updates['qr_border_width'] = max(0, min(10, (int) $updates['qr_border_width']));
        }
        foreach (['qr_foreground_color', 'qr_background_color'] as $colorKey) {
            if (isset($updates[$colorKey]) && ! preg_match('/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,20})$/', (string) $updates[$colorKey])) {
                $this->fail($colorKey, 'Invalid color format.');
            }
        }
        $updates['updated_by'] = $actor->id;
        if (! $settings->created_by) {
            $updates['created_by'] = $actor->id;
        }
        $settings->update($updates);
        $settings->refresh();

        return $this->verificationSettingsPayload($tenantId, $settings);
    }

    // ===== Public / API / Offline verification =====

    public function verifyPublic(array $input, Request $request): array
    {
        $qr = $this->verificationExtractQrString($input);
        $parsed = $this->verificationParseInput(
            $qr,
            isset($input['certificate_number']) ? (string) $input['certificate_number'] : (isset($input['number']) ? (string) $input['number'] : null),
            isset($input['recipient_name']) ? (string) $input['recipient_name'] : (isset($input['name']) ? (string) $input['name'] : null),
            isset($input['method']) ? (string) $input['method'] : null
        );
        if (! $parsed['number']) {
            $this->fail('certificate_number', 'Certificate number or QR code is required.');
        }
        $outcome = $this->evaluateVerification($parsed, $request, 'public');
        $log = $this->finalizeVerification($outcome, $parsed, $request, 'public');

        return $this->publicResponse($outcome, $log);
    }

    public function verifyViaApi(array $input, Request $request, ?ApiKey $apiKey = null): array
    {
        $qr = $this->verificationExtractQrString($input);
        $parsed = $this->verificationParseInput(
            $qr,
            isset($input['certificate_number']) ? (string) $input['certificate_number'] : (isset($input['number']) ? (string) $input['number'] : null),
            isset($input['recipient_name']) ? (string) $input['recipient_name'] : (isset($input['name']) ? (string) $input['name'] : null),
            'api'
        );
        if (! $parsed['number']) {
            $this->fail('certificate_number', 'Certificate number is required.');
        }
        $outcome = $this->evaluateVerification($parsed, $request, 'api', ['api_key' => $apiKey]);
        $log = $this->finalizeVerification($outcome, $parsed, $request, 'api', ['api_key' => $apiKey]);

        return $this->apiFlatResponse($outcome, (string) $parsed['number']);
    }

    public function offlineSnapshot(array $input, Request $request): array
    {
        $qr = $this->verificationExtractQrString($input);
        $parsed = $this->verificationParseInput(
            $qr,
            isset($input['certificate_number']) ? (string) $input['certificate_number'] : (isset($input['number']) ? (string) $input['number'] : null),
            null,
            'offline'
        );
        if (! $parsed['number']) {
            $this->fail('certificate_number', 'Certificate number or QR code is required.');
        }
        $outcome = $this->evaluateVerification($parsed, $request, 'public', ['offline' => true]);
        $log = $this->finalizeVerification($outcome, $parsed, $request, 'offline');
        $settings = $outcome['settings'];
        $cacheHours = (int) ($settings['offline_cache_hours'] ?? 24);

        return [
            'offline' => true,
            'cached' => true,
            'cache_hours' => $cacheHours,
            'cache_expires_at' => now()->addHours($cacheHours)->toIso8601String(),
            'verified_at' => $log->verified_at?->toIso8601String(),
            'verification_id' => $log->id,
            'log_hash' => $log->log_hash,
            'result' => $outcome['result'],
            'is_valid' => $outcome['result'] === 'authentic',
            'badge' => $outcome['badge'],
            'message' => $outcome['badge']['message'],
            'snapshot' => $outcome['certificate'] ? array_merge($outcome['certificate'], [
                'tamper_hash' => $outcome['issuance']?->tamper_hash,
                'verify_url' => $outcome['issuance']?->verify_url,
            ]) : null,
        ];
    }

    /**
     * Authenticity evaluation: number presence/format, QR hash, tamper hash,
     * recipient name, issuing school status, revocation and expiry.
     */
    protected function evaluateVerification(array $parsed, Request $request, string $source, array $options = []): array
    {
        $number = (string) ($parsed['number'] ?? '');
        $context = $this->verificationClientContext($request, $options['app_name'] ?? null);
        $result = 'invalid';
        $reason = 'not_found';
        $fakeType = 'not_found';
        $issuance = null;
        $tenant = null;
        $settingsModel = null;
        $settings = $this->verificationSettingsDefaults();
        $revocation = null;

        $formatValid = mb_strlen($number) >= 3 && mb_strlen($number) <= 120 && preg_match('/^[\x20-\x7E]+$/', $number) === 1;
        if (! $formatValid) {
            $fakeType = 'format_invalid';
        } else {
            $issuance = CertificateIssuance::where('certificate_number', $number)->orderByDesc('issued_at')->first();
        }

        if ($formatValid && $issuance) {
            $tenant = Tenant::withTrashed()->find($issuance->tenant_id);
            $settingsModel = $this->verificationSettings($issuance->tenant_id, false);
            if ($settingsModel) {
                $settings = array_merge($this->verificationSettingsDefaults(), array_filter($settingsModel->toArray(), fn ($v) => $v !== null));
            }
            $issuance->loadMissing(['certificateType', 'template']);
            $result = 'authentic';
            $reason = null;
            $fakeType = null;

            if (! $this->verificationTenantIsActive($tenant)) {
                $result = 'invalid';
                $reason = 'issuing_school_inactive';
                $fakeType = 'school_inactive';
            } elseif ($source === 'public' && ! ($options['offline'] ?? false) && $settingsModel && (! $settingsModel->portal_enabled || ! $settingsModel->public_verification_enabled)) {
                $this->fail('portal', 'Public verification is not allowed for this school.');
            } elseif ($source === 'public' && ($options['offline'] ?? false) && $settingsModel && ! $settingsModel->allow_offline_verification) {
                $this->fail('offline', 'Offline verification is not allowed for this school.');
            } elseif ($source === 'api' && $settingsModel && ! $settingsModel->api_enabled) {
                $this->fail('api', 'API verification is not allowed for this school.');
            } else {
                $qrPayload = $parsed['qr_payload'];
                $tamperFailure = null;
                if (is_array($qrPayload)) {
                    if ((string) ($qrPayload['certificate_number'] ?? '') !== (string) $issuance->certificate_number) {
                        $tamperFailure = 'qr_number_mismatch';
                    } elseif (! empty($qrPayload['issuing_school_id']) && (string) $qrPayload['issuing_school_id'] !== (string) $issuance->tenant_id) {
                        $tamperFailure = 'qr_school_mismatch';
                    } elseif (empty($qrPayload['tamper_hash']) || ! hash_equals((string) $issuance->tamper_hash, (string) $qrPayload['tamper_hash'])) {
                        $tamperFailure = 'qr_hash_mismatch';
                    } elseif (! empty($qrPayload['recipient_name_hash'])
                        && ! hash_equals($this->verificationRecipientNameHash($issuance->tenant_id, $issuance->certificate_number, $issuance->recipient_name), (string) $qrPayload['recipient_name_hash'])) {
                        $tamperFailure = 'qr_name_hash_mismatch';
                    } elseif (! empty($qrPayload['verification_url']) && ! empty($issuance->verify_url)
                        && (string) $qrPayload['verification_url'] !== (string) $issuance->verify_url) {
                        $tamperFailure = 'qr_url_mismatch';
                    } elseif (isset($qrPayload['expiry_date']) && $qrPayload['expiry_date'] !== null
                        && $this->verificationResolveExpiryDate($issuance) !== null
                        && (string) $qrPayload['expiry_date'] !== (string) $this->verificationResolveExpiryDate($issuance)) {
                        $tamperFailure = 'qr_expiry_mismatch';
                    }
                }
                if ($tamperFailure === null) {
                    $recomputed = $this->verificationRecomputeTamperHash($issuance);
                    if (! $issuance->tamper_hash || ! $recomputed || ! hash_equals((string) $issuance->tamper_hash, $recomputed)) {
                        $tamperFailure = 'tamper_hash_mismatch';
                    }
                }
                if ($tamperFailure !== null) {
                    $result = 'invalid';
                    $reason = $tamperFailure;
                    $fakeType = 'tampered_hash';
                } else {
                    $name = $parsed['name'] ?? null;
                    if ($name !== null && $name !== '') {
                        $needle = $this->verificationNormalizeName($name);
                        $candidates = array_filter([
                            $this->verificationNormalizeName($issuance->recipient_name),
                            $this->verificationNormalizeName($issuance->recipient_name_en),
                            $this->verificationNormalizeName($issuance->recipient_name_bn),
                        ]);
                        if ($needle !== '' && ! in_array($needle, $candidates, true) && ! str_contains(implode(' ', $candidates), $needle)) {
                            $result = 'invalid';
                            $reason = 'recipient_name_mismatch';
                            $fakeType = 'name_mismatch';
                        }
                    } elseif ($settingsModel && $settingsModel->require_name_match && ! $parsed['qr_payload']) {
                        $this->fail('recipient_name', 'Recipient name is required to verify this certificate.');
                    }
                }

                if ($result !== 'invalid' && $fakeType === null) {
                    if ($issuance->status === 'revoked') {
                        $result = 'revoked';
                        $reason = 'revoked';
                        $revocation = CertificateRevocation::where('tenant_id', $issuance->tenant_id)
                            ->where('certificate_issuance_id', $issuance->id)
                            ->where('status', 'active')
                            ->orderByDesc('revoked_at')
                            ->first();
                    } elseif ($issuance->status === 'issued') {
                        $expiry = $this->verificationResolveExpiryDate($issuance);
                        if ($expiry && Carbon::parse($expiry)->startOfDay()->lt(now()->startOfDay())) {
                            $result = 'expired';
                            $reason = 'expired';
                        } else {
                            $result = 'authentic';
                            $reason = null;
                        }
                    } else {
                        $result = 'invalid';
                        $reason = 'not_issued';
                        $fakeType = null;
                    }
                }
            }
        }

        $badge = $this->verificationBadge($result);
        $certificate = null;
        if (in_array($result, ['authentic', 'revoked', 'expired'], true) && $issuance && $tenant) {
            $certificate = $this->publicCertificatePayload($issuance, $tenant, $result, $revocation);
        }

        return [
            'result' => $result,
            'reason' => $reason,
            'fake_type' => $fakeType,
            'badge' => $badge,
            'issuance' => $issuance,
            'tenant' => $tenant,
            'settings_model' => $settingsModel,
            'settings' => $settings,
            'revocation' => $revocation,
            'certificate' => $certificate,
            'context' => $context,
            'number' => $number,
        ];
    }

    protected function publicCertificatePayload(CertificateIssuance $issuance, Tenant $tenant, string $result, ?CertificateRevocation $revocation = null): array
    {
        $type = $issuance->certificateType;
        $school = (string) ($tenant->name_en ?: $tenant->name_bn ?: $tenant->name_short ?: 'School');
        $schoolBn = $tenant->name_bn;

        return [
            'certificate_number' => $issuance->certificate_number,
            'recipient_name' => $issuance->recipient_name,
            'certificate_type' => $type?->name,
            'certificate_type_code' => $type?->code,
            'issue_date' => $issuance->issue_date?->format('Y-m-d'),
            'expiry_date' => $this->verificationResolveExpiryDate($issuance),
            'issuing_school' => $school,
            'issuing_school_bn' => $schoolBn,
            'issuing_school_id' => $tenant->id,
            'status' => $result === 'authentic' ? 'active' : $result,
            'result' => $result,
            'is_valid' => $result === 'authentic',
            'issuance_status' => $issuance->status,
            'verify_url' => $issuance->verify_url,
            'revoked_at' => $revocation?->revoked_at?->toIso8601String(),
            'revocation_reason_category' => $revocation?->reason_category,
            'revocation_certificate_number' => $revocation?->revocation_certificate_number,
        ];
    }

    protected function finalizeVerification(array $outcome, array $parsed, Request $request, string $source, array $options = []): CertificateVerificationLog
    {
        /** @var CertificateIssuance|null $issuance */
        $issuance = $outcome['issuance'];
        $result = (string) $outcome['result'];
        $context = $outcome['context'];
        $apiKey = $options['api_key'] ?? null;
        $tenantId = $issuance?->tenant_id ?? ($apiKey instanceof ApiKey ? $apiKey->tenant_id : null);
        $location = (string) ($context['location_label'] ?? 'Unknown');
        $newLocation = false;
        $priorLocations = [];
        if ($issuance && $result === 'authentic') {
            $priorLocations = CertificateVerificationLog::where('certificate_issuance_id', $issuance->id)
                ->whereNotNull('location_label')
                ->where('location_label', '!=', 'Unknown')
                ->pluck('location_label')
                ->map(fn ($value) => trim((string) $value))
                ->filter()
                ->unique()
                ->values()
                ->all();
            if ($priorLocations !== []) {
                $known = array_map(fn ($value) => $this->verificationNormalizeName($value), $priorLocations);
                $newLocation = ! in_array($this->verificationNormalizeName($location), $known, true);
            }
        }

        $log = $this->verificationAppendLog([
            'tenant_id' => $tenantId,
            'certificate_issuance_id' => $issuance?->id,
            'certificate_number' => $outcome['number'] ? Str::limit((string) $outcome['number'], 120, '') : null,
            'method' => (string) $parsed['method'],
            'source' => $source,
            'result' => $result,
            'reason' => $outcome['reason'] ? Str::limit((string) $outcome['reason'], 255, '') : null,
            'verified_at' => now(),
            'ip_address' => $context['ip_address'] ?? null,
            'country' => $context['country'] ?? null,
            'city' => $context['city'] ?? null,
            'location_label' => $location !== '' ? $location : null,
            'device_type' => $context['device_type'] ?? null,
            'browser' => $context['browser'] ?? null,
            'app_name' => $context['app_name'] ?? null,
            'user_agent' => $context['user_agent'] ?? null,
            'referral_source' => $context['referral_source'] ?? null,
            'api_key_id' => $apiKey instanceof ApiKey ? $apiKey->id : null,
            'verifier_user_id' => $options['verifier_user_id'] ?? null,
            'is_suspicious' => $result === 'invalid' || $newLocation,
            'metadata' => [
                'qr_supplied' => ! empty($parsed['qr_payload']) || ! empty($parsed['qr_raw']),
                'from_qr' => (bool) ($parsed['from_qr'] ?? false),
                'new_location' => $newLocation,
            ],
        ]);

        if ($result === 'invalid' && ! empty($outcome['fake_type'])) {
            $this->recordFakeAttempt($outcome, $log, $options);
        }

        if ($newLocation && $issuance) {
            $this->notifyNewLocation($outcome, $log, $priorLocations);
        }

        return $log;
    }

    protected function recordFakeAttempt(array $outcome, CertificateVerificationLog $log, array $options = []): CertificateFakeAttempt
    {
        $context = $outcome['context'];
        /** @var CertificateIssuance|null $issuance */
        $issuance = $outcome['issuance'];
        $tenantId = $issuance?->tenant_id ?? ($options['api_key'] instanceof ApiKey ? $options['api_key']->tenant_id : null);
        $attempt = CertificateFakeAttempt::create([
            'tenant_id' => $tenantId,
            'certificate_issuance_id' => $issuance?->id,
            'certificate_number' => $outcome['number'] ? Str::limit((string) $outcome['number'], 120, '') : null,
            'attempt_type' => $outcome['fake_type'],
            'ip_address' => $context['ip_address'] ?? null,
            'country' => $context['country'] ?? null,
            'city' => $context['city'] ?? null,
            'location_label' => $context['location_label'] ?? null,
            'device_type' => $context['device_type'] ?? null,
            'browser' => $context['browser'] ?? null,
            'user_agent' => isset($context['user_agent']) ? Str::limit((string) $context['user_agent'], 500, '') : null,
            'referral_source' => $context['referral_source'] ?? null,
            'verification_log_id' => $log->id,
            'attempt_count' => 1,
            'repeated_alert_sent' => false,
            'metadata' => ['reason' => $outcome['reason'], 'source' => $log->source],
        ]);

        $settingsModel = $outcome['settings_model'];
        $threshold = max(1, (int) ($settingsModel?->fake_attempt_threshold ?? 3));
        $window = max(1, (int) ($settingsModel?->fake_attempt_window_minutes ?? 60));
        $windowStart = now()->subMinutes($window);
        $ip = $context['ip_address'] ?? null;
        $query = CertificateFakeAttempt::where('created_at', '>=', $windowStart)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId), fn ($q) => $q->whereNull('tenant_id'));
        if ($ip) {
            $query->where('ip_address', $ip);
        } elseif ($outcome['number']) {
            $query->where('certificate_number', $outcome['number']);
        }
        $count = (clone $query)->count();
        $attempt->update(['attempt_count' => $count]);
        if ($count < $threshold) {
            return $attempt;
        }
        $alreadyAlerted = CertificateFakeAttempt::where('created_at', '>=', $windowStart)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId), fn ($q) => $q->whereNull('tenant_id'))
            ->where('repeated_alert_sent', true)
            ->when($ip, fn ($q) => $q->where('ip_address', $ip))
            ->exists();
        if ($alreadyAlerted) {
            return $attempt;
        }
        $query->where('repeated_alert_sent', false)->update([
            'repeated_alert_sent' => true,
            'alerted_at' => now(),
            'attempt_count' => $count,
        ]);
        $attempt->update(['repeated_alert_sent' => true, 'alerted_at' => now(), 'attempt_count' => $count]);

        if ($tenantId && (! $settingsModel || $settingsModel->notify_admin_fake_attempts)) {
            $type = $issuance?->certificateType;
            $variables = $this->verificationNotificationVariables($tenantId, [
                'action' => 'fake_attempt',
                'status' => 'invalid',
                'status_label' => 'Invalid',
                'certificate_number' => (string) $outcome['number'],
                'certificate_type' => $type?->name ?? '',
                'certificate_type_code' => $type?->code ?? '',
                'recipient_name' => $issuance?->recipient_name ?? '',
                'verification_method' => $this->verificationMethodLabel($log->method),
                'verification_result' => 'invalid',
                'verification_result_label' => 'Invalid',
                'verifier_ip' => (string) ($context['ip_address'] ?? ''),
                'verifier_location' => (string) ($context['location_label'] ?? ''),
                'verifier_device' => (string) ($context['device_type'] ?? ''),
                'verifier_browser' => (string) ($context['browser'] ?? ''),
                'attempt_count' => (string) $count,
                'reason' => (string) $outcome['reason'],
                'message' => 'Repeated fake certificate verification attempts detected ('.$count.' attempts within '.$window.' minutes) for '.$outcome['number'].'.',
            ]);
            $this->verificationNotifyFakeAttempt($tenantId, $variables, $this->verificationAdminUserIds($tenantId));
        }

        return $attempt->fresh();
    }

    protected function notifyNewLocation(array $outcome, CertificateVerificationLog $log, array $priorLocations): void
    {
        /** @var CertificateIssuance $issuance */
        $issuance = $outcome['issuance'];
        $settingsModel = $outcome['settings_model'];
        if ($settingsModel && ! $settingsModel->notify_holder_new_location) {
            return;
        }
        $targets = $this->certificateRecipientUserIds($issuance);
        if ($targets === []) {
            return;
        }
        $location = (string) ($log->location_label ?: 'Unknown');
        $number = (string) $issuance->certificate_number;
        $alertMessage = 'আপনার Certificate একটি নতুন Location থেকে Verify হয়েছে। Certificate: '.$number.', Location: '.$location.', Time: '.$log->verified_at?->format('Y-m-d H:i').'.';
        foreach ($targets as $userId) {
            CertificateHolderAlert::create([
                'tenant_id' => $issuance->tenant_id,
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => $number,
                'recipient_user_id' => $userId,
                'alert_type' => 'new_location',
                'title' => 'নতুন Location থেকে Certificate Verification',
                'message' => $alertMessage,
                'verification_log_id' => $log->id,
                'country' => $log->country,
                'city' => $log->city,
                'location_label' => $log->location_label,
                'is_read' => false,
                'metadata' => ['previous_locations' => $priorLocations],
            ]);
        }
        $type = $issuance->certificateType;
        $variables = $this->verificationNotificationVariables($issuance->tenant_id, [
            'action' => 'new_location',
            'status' => 'authentic',
            'status_label' => 'Authentic',
            'certificate_type' => $type?->name ?? '',
            'certificate_type_code' => $type?->code ?? '',
            'certificate_number' => $number,
            'recipient_name' => $issuance->recipient_name,
            'issue_date' => $issuance->issue_date?->format('Y-m-d') ?? '',
            'verification_method' => $this->verificationMethodLabel($log->method),
            'verification_result' => 'authentic',
            'verification_result_label' => 'Authentic',
            'verifier_location' => $location,
            'verifier_device' => (string) ($log->device_type ?? ''),
            'verifier_browser' => (string) ($log->browser ?? ''),
            'location' => $location,
            'alert_title' => 'আপনার Certificate একটি নতুন Location থেকে Verify হয়েছে',
            'alert_message' => $alertMessage,
            'message' => $alertMessage,
        ]);
        $this->verificationNotifyNewLocation($issuance->tenant_id, $variables, $targets);
    }

    protected function publicResponse(array $outcome, CertificateVerificationLog $log): array
    {
        $result = (string) $outcome['result'];
        $badge = $outcome['badge'];

        return [
            'verification_id' => $log->id,
            'verified_at' => $log->verified_at?->toIso8601String(),
            'certificate_number' => $outcome['number'],
            'method' => $log->method,
            'method_label' => $this->verificationMethodLabel($log->method),
            'result' => $result,
            'is_valid' => $result === 'authentic',
            'badge' => $badge,
            'message' => $result === 'authentic' ? $badge['message'] : $this->publicFailureMessage($result, $outcome['reason']),
            'certificate' => $outcome['certificate'],
            'privacy_note' => 'শুধুমাত্র নাম, Certificate Type, Issue Date, Status ও Issuing School দেখানো হচ্ছে। বিস্তারিত Marks বা Personal তথ্য দেখানো হয় না।',
            'log_hash' => $log->log_hash,
        ];
    }

    protected function publicFailureMessage(string $result, ?string $reason): string
    {
        return match ($result) {
            'revoked' => 'This certificate has been revoked by the issuing school.',
            'expired' => 'This certificate has expired.',
            default => match ($reason) {
                'tamper_hash_mismatch', 'qr_hash_mismatch', 'qr_number_mismatch', 'qr_school_mismatch', 'qr_name_hash_mismatch', 'qr_url_mismatch', 'qr_expiry_mismatch' => 'Certificate data hash mismatch. This certificate may be tampered or fake.',
                'recipient_name_mismatch' => 'Recipient name does not match the certificate number.',
                'issuing_school_inactive' => 'Issuing school is not active on the platform.',
                'not_issued' => 'Certificate is not currently valid.',
                default => 'Certificate not found or verification failed.',
            },
        };
    }

    protected function apiFlatResponse(array $outcome, string $number): array
    {
        $certificate = $outcome['certificate'];
        $result = (string) $outcome['result'];
        $status = match ($result) {
            'authentic' => 'active',
            'revoked' => 'revoked',
            'expired' => 'expired',
            default => 'invalid',
        };

        return [
            'certificate_number' => $certificate['certificate_number'] ?? $number,
            'is_valid' => $result === 'authentic',
            'recipient_name' => $certificate['recipient_name'] ?? null,
            'certificate_type' => $certificate['certificate_type'] ?? null,
            'issue_date' => $certificate['issue_date'] ?? null,
            'issuing_school' => $certificate['issuing_school'] ?? null,
            'status' => $status,
        ];
    }

    // ===== Verification logs =====

    public function logPayload(CertificateVerificationLog $log): array
    {
        $log->loadMissing('apiKey:id,name,key_prefix');

        return [
            'id' => $log->id,
            'tenant_id' => $log->tenant_id,
            'certificate_issuance_id' => $log->certificate_issuance_id,
            'certificate_number' => $log->certificate_number,
            'method' => $log->method,
            'method_label' => CertificateVerificationLog::METHODS[$log->method] ?? $log->method,
            'source' => $log->source,
            'source_label' => CertificateVerificationLog::SOURCES[$log->source] ?? $log->source,
            'result' => $log->result,
            'result_label' => CertificateVerificationLog::RESULTS[$log->result] ?? $log->result,
            'badge' => $this->verificationBadge((string) $log->result),
            'reason' => $log->reason,
            'verified_at' => $log->verified_at?->toIso8601String(),
            'ip_address' => $log->ip_address,
            'country' => $log->country,
            'city' => $log->city,
            'location_label' => $log->location_label,
            'device_type' => $log->device_type,
            'browser' => $log->browser,
            'app_name' => $log->app_name,
            'user_agent' => $log->user_agent,
            'referral_source' => $log->referral_source,
            'api_key_id' => $log->api_key_id,
            'api_key' => $log->apiKey ? [
                'id' => $log->apiKey->id,
                'name' => $log->apiKey->name,
                'key_prefix' => $log->apiKey->key_prefix,
            ] : null,
            'verifier_user_id' => $log->verifier_user_id,
            'is_suspicious' => (bool) $log->is_suspicious,
            'log_hash' => $log->log_hash,
            'previous_hash' => $log->previous_hash,
            'metadata' => $log->metadata,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    public function logsIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateVerificationLog::where('tenant_id', $tenantId)->with('apiKey:id,name,key_prefix');
        if (! empty($filters['result'])) {
            $query->where('result', $filters['result']);
        }
        if (! empty($filters['method'])) {
            $query->where('method', $filters['method']);
        }
        if (! empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }
        if (! empty($filters['certificate_number'])) {
            $query->where('certificate_number', 'ilike', '%'.trim((string) $filters['certificate_number']).'%');
        }
        if (! empty($filters['country'])) {
            $query->where('country', 'ilike', '%'.trim((string) $filters['country']).'%');
        }
        if (isset($filters['suspicious']) && $filters['suspicious'] !== null && $filters['suspicious'] !== '') {
            $query->where('is_suspicious', filter_var($filters['suspicious'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['date_from'])) {
            $query->where('verified_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('verified_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        if (! empty($filters['search'])) {
            $pattern = '%'.trim((string) $filters['search']).'%';
            $query->where(function ($where) use ($pattern) {
                $where->where('certificate_number', 'ilike', $pattern)
                    ->orWhere('ip_address', 'ilike', $pattern)
                    ->orWhere('location_label', 'ilike', $pattern)
                    ->orWhere('browser', 'ilike', $pattern);
            });
        }
        $query->orderByDesc('verified_at')->orderByDesc('id');

        return $query->paginate($perPage)->through(fn (CertificateVerificationLog $log) => $this->logPayload($log));
    }

    public function findLog(string $tenantId, string $id): CertificateVerificationLog
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $log = CertificateVerificationLog::where('tenant_id', $tenantId)->find($id);
        if (! $log) {
            abort(404);
        }

        return $log;
    }

    public function logShow(string $tenantId, string $id): array
    {
        $log = $this->findLog($tenantId, $id);
        $payload = $this->logPayload($log);
        $payload['hash_valid'] = $this->verificationVerifyLogChain($tenantId, $log->certificate_issuance_id ?: null)['chain_valid'];
        if ($log->certificate_issuance_id) {
            $issuance = CertificateIssuance::where('tenant_id', $tenantId)->with('certificateType:id,name,code')->find($log->certificate_issuance_id);
            $payload['issuance'] = $issuance ? [
                'id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'recipient_name' => $issuance->recipient_name,
                'certificate_type' => $issuance->certificateType?->name,
                'status' => $issuance->status,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
            ] : null;
        } else {
            $payload['issuance'] = null;
        }

        return $payload;
    }

    public function logVerify(string $tenantId): array
    {
        return $this->verificationVerifyLogChain($tenantId);
    }

    // ===== Fake attempts =====

    public function fakeAttemptPayload(CertificateFakeAttempt $attempt): array
    {
        return [
            'id' => $attempt->id,
            'tenant_id' => $attempt->tenant_id,
            'certificate_issuance_id' => $attempt->certificate_issuance_id,
            'certificate_number' => $attempt->certificate_number,
            'attempt_type' => $attempt->attempt_type,
            'attempt_type_label' => CertificateFakeAttempt::TYPES[$attempt->attempt_type] ?? $attempt->attempt_type,
            'ip_address' => $attempt->ip_address,
            'country' => $attempt->country,
            'city' => $attempt->city,
            'location_label' => $attempt->location_label,
            'device_type' => $attempt->device_type,
            'browser' => $attempt->browser,
            'user_agent' => $attempt->user_agent,
            'referral_source' => $attempt->referral_source,
            'verification_log_id' => $attempt->verification_log_id,
            'attempt_count' => (int) $attempt->attempt_count,
            'repeated_alert_sent' => (bool) $attempt->repeated_alert_sent,
            'alerted_at' => $attempt->alerted_at?->toIso8601String(),
            'metadata' => $attempt->metadata,
            'created_at' => $attempt->created_at?->toIso8601String(),
        ];
    }

    public function fakeAttempts(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateFakeAttempt::where('tenant_id', $tenantId);
        if (! empty($filters['attempt_type'])) {
            $query->where('attempt_type', $filters['attempt_type']);
        }
        if (! empty($filters['certificate_number'])) {
            $query->where('certificate_number', 'ilike', '%'.trim((string) $filters['certificate_number']).'%');
        }
        if (! empty($filters['ip_address'])) {
            $query->where('ip_address', 'ilike', '%'.trim((string) $filters['ip_address']).'%');
        }
        if (isset($filters['repeated']) && $filters['repeated'] !== null && $filters['repeated'] !== '') {
            $query->where('repeated_alert_sent', filter_var($filters['repeated'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        $query->orderByDesc('created_at')->orderByDesc('id');

        return $query->paginate($perPage)->through(fn (CertificateFakeAttempt $attempt) => $this->fakeAttemptPayload($attempt));
    }

    // ===== Suspicious reports =====

    public function reportPayload(CertificateSuspiciousReport $report): array
    {
        $report->loadMissing('issuance:id,certificate_number,recipient_name,certificate_type_id,status,issue_date');

        return [
            'id' => $report->id,
            'tenant_id' => $report->tenant_id,
            'certificate_issuance_id' => $report->certificate_issuance_id,
            'certificate_number' => $report->certificate_number,
            'reason' => $report->reason,
            'reason_label' => CertificateSuspiciousReport::REASONS[$report->reason] ?? $report->reason,
            'description' => $report->description,
            'reporter_name' => $report->reporter_name,
            'reporter_email' => $report->reporter_email,
            'reporter_phone' => $report->reporter_phone,
            'reporter_user_id' => $report->reporter_user_id,
            'ip_address' => $report->ip_address,
            'source' => $report->source,
            'status' => $report->status,
            'status_label' => CertificateSuspiciousReport::STATUSES[$report->status] ?? $report->status,
            'investigation_notes' => $report->investigation_notes,
            'outcome' => $report->outcome,
            'outcome_label' => $report->outcome ? (CertificateSuspiciousReport::OUTCOMES[$report->outcome] ?? $report->outcome) : null,
            'investigated_by' => $report->investigated_by,
            'investigated_at' => $report->investigated_at?->toIso8601String(),
            'resolved_by' => $report->resolved_by,
            'resolved_at' => $report->resolved_at?->toIso8601String(),
            'admin_notified_at' => $report->admin_notified_at?->toIso8601String(),
            'issuance' => $report->issuance ? [
                'id' => $report->issuance->id,
                'certificate_number' => $report->issuance->certificate_number,
                'recipient_name' => $report->issuance->recipient_name,
                'status' => $report->issuance->status,
                'issue_date' => $report->issuance->issue_date?->format('Y-m-d'),
            ] : null,
            'metadata' => $report->metadata,
            'created_at' => $report->created_at?->toIso8601String(),
            'updated_at' => $report->updated_at?->toIso8601String(),
        ];
    }

    public function suspiciousReports(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateSuspiciousReport::where('tenant_id', $tenantId)
            ->with('issuance:id,certificate_number,recipient_name,certificate_type_id,status,issue_date');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['reason'])) {
            $query->where('reason', $filters['reason']);
        }
        if (! empty($filters['outcome'])) {
            $query->where('outcome', $filters['outcome']);
        }
        if (! empty($filters['certificate_number'])) {
            $query->where('certificate_number', 'ilike', '%'.trim((string) $filters['certificate_number']).'%');
        }
        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        $query->orderByDesc('created_at')->orderByDesc('id');

        return $query->paginate($perPage)->through(fn (CertificateSuspiciousReport $report) => $this->reportPayload($report));
    }

    public function findSuspiciousReport(string $tenantId, string $id): CertificateSuspiciousReport
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $report = CertificateSuspiciousReport::where('tenant_id', $tenantId)->find($id);
        if (! $report) {
            abort(404);
        }

        return $report;
    }

    public function suspiciousReportShow(string $tenantId, string $id): array
    {
        $report = $this->findSuspiciousReport($tenantId, $id);
        $logs = CertificateVerificationLog::where('tenant_id', $tenantId)
            ->when($report->certificate_issuance_id, fn ($q) => $q->where('certificate_issuance_id', $report->certificate_issuance_id), fn ($q) => $q->where('certificate_number', $report->certificate_number))
            ->orderByDesc('verified_at')
            ->limit(20)
            ->get()
            ->map(fn (CertificateVerificationLog $log) => $this->logPayload($log))
            ->values()
            ->all();
        $fakeAttempts = CertificateFakeAttempt::where('tenant_id', $tenantId)
            ->when($report->certificate_issuance_id, fn ($q) => $q->where('certificate_issuance_id', $report->certificate_issuance_id), fn ($q) => $q->where('certificate_number', $report->certificate_number))
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(fn (CertificateFakeAttempt $attempt) => $this->fakeAttemptPayload($attempt))
            ->values()
            ->all();

        return $this->reportPayload($report) + [
            'related_logs' => $logs,
            'related_fake_attempts' => $fakeAttempts,
        ];
    }

    public function reportSuspicious(array $input, Request $request): array
    {
        $qr = $this->verificationExtractQrString($input);
        $parsed = $this->verificationParseInput($qr, isset($input['certificate_number']) ? (string) $input['certificate_number'] : null, null, null);
        $number = trim((string) ($parsed['number'] ?? ''));
        if ($number === '') {
            $this->fail('certificate_number', 'Certificate number is required.');
        }
        $reason = (string) ($input['reason'] ?? '');
        if (! array_key_exists($reason, CertificateSuspiciousReport::REASONS)) {
            $this->fail('reason', 'Please select a valid report reason.');
        }
        $issuance = CertificateIssuance::where('certificate_number', $number)->orderByDesc('issued_at')->first();
        if (! $issuance) {
            $this->fail('certificate_number', 'Certificate number not found in our records.');
        }
        $description = trim((string) ($input['description'] ?? ''));
        if ($reason === 'other' && $description === '') {
            $this->fail('description', 'Description is required when selecting Other.');
        }
        $context = $this->verificationClientContext($request, 'public_verification');
        $report = CertificateSuspiciousReport::create([
            'tenant_id' => $issuance->tenant_id,
            'certificate_issuance_id' => $issuance->id,
            'certificate_number' => $number,
            'reason' => $reason,
            'description' => $description !== '' ? $description : null,
            'reporter_name' => isset($input['reporter_name']) ? Str::limit(trim((string) $input['reporter_name']), 150, '') : null,
            'reporter_email' => isset($input['reporter_email']) ? Str::limit(trim((string) $input['reporter_email']), 150, '') : null,
            'reporter_phone' => isset($input['reporter_phone']) ? Str::limit(trim((string) $input['reporter_phone']), 50, '') : null,
            'reporter_user_id' => $request->user()?->id,
            'ip_address' => $context['ip_address'] ?? null,
            'source' => 'public',
            'status' => 'open',
            'metadata' => [
                'device_type' => $context['device_type'] ?? null,
                'browser' => $context['browser'] ?? null,
                'location_label' => $context['location_label'] ?? null,
            ],
        ]);

        $type = $issuance->certificateType ?: $issuance->certificateType()->first();
        $variables = $this->verificationNotificationVariables($issuance->tenant_id, [
            'action' => 'suspicious_report',
            'status' => 'open',
            'status_label' => 'Open',
            'certificate_number' => $number,
            'certificate_type' => $type?->name ?? '',
            'certificate_type_code' => $type?->code ?? '',
            'recipient_name' => $issuance->recipient_name,
            'issue_date' => $issuance->issue_date?->format('Y-m-d') ?? '',
            'report_reason' => $reason,
            'report_reason_label' => CertificateSuspiciousReport::REASONS[$reason] ?? $reason,
            'report_description' => $description,
            'reporter_name' => $report->reporter_name ?? '',
            'reporter_email' => $report->reporter_email ?? '',
            'reporter_phone' => $report->reporter_phone ?? '',
            'verifier_ip' => (string) ($context['ip_address'] ?? ''),
            'verifier_location' => (string) ($context['location_label'] ?? ''),
            'message' => 'A suspicious certificate report was submitted for '.$number.'. Reason: '.(CertificateSuspiciousReport::REASONS[$reason] ?? $reason).'. Investigation is required.',
        ]);
        $this->verificationNotifySuspiciousReport($issuance->tenant_id, $variables, $this->verificationAdminUserIds($issuance->tenant_id));
        $report->update(['admin_notified_at' => now()]);

        return [
            'id' => $report->id,
            'reference' => 'RPT-'.strtoupper(substr((string) $report->id, 0, 8)),
            'certificate_number' => $report->certificate_number,
            'reason' => $report->reason,
            'reason_label' => CertificateSuspiciousReport::REASONS[$report->reason] ?? $report->reason,
            'status' => $report->status,
            'status_label' => CertificateSuspiciousReport::STATUSES[$report->status] ?? $report->status,
            'submitted_at' => $report->created_at?->toIso8601String(),
            'message' => 'Report submitted. School admin will investigate this certificate.',
        ];
    }

    public function suspiciousReportInvestigate(string $tenantId, string $id, array $data, User $actor): array
    {
        $report = $this->findSuspiciousReport($tenantId, $id);
        if (! in_array($report->status, ['open', 'under_investigation'], true)) {
            $this->fail('status', 'Only open or under investigation reports can be updated.');
        }
        $notes = trim((string) ($data['investigation_notes'] ?? $data['notes'] ?? ''));
        $existing = trim((string) ($report->investigation_notes ?? ''));
        $combined = $existing;
        if ($notes !== '') {
            $combined = ($existing !== '' ? $existing."\n" : '').'['.now()->format('Y-m-d H:i').' - '.$this->certificateDisplayName($actor).'] '.$notes;
        }
        $report->update([
            'status' => 'under_investigation',
            'investigation_notes' => $combined !== '' ? $combined : $report->investigation_notes,
            'investigated_by' => $actor->id,
            'investigated_at' => now(),
        ]);

        return $this->reportPayload($report->fresh());
    }

    public function suspiciousReportResolve(string $tenantId, string $id, array $data, User $actor): array
    {
        $report = $this->findSuspiciousReport($tenantId, $id);
        if (in_array($report->status, ['resolved', 'dismissed'], true) && ! empty($data['reopen'])) {
            // allow re-resolution update of outcome; otherwise already closed
        }
        $outcome = (string) ($data['outcome'] ?? '');
        if (! array_key_exists($outcome, CertificateSuspiciousReport::OUTCOMES)) {
            $this->fail('outcome', 'Please select a valid investigation outcome.');
        }
        $notes = trim((string) ($data['investigation_notes'] ?? $data['resolution_notes'] ?? $data['notes'] ?? ''));
        $existing = trim((string) ($report->investigation_notes ?? ''));
        $combined = $existing;
        if ($notes !== '') {
            $combined = ($existing !== '' ? $existing."\n" : '').'['.now()->format('Y-m-d H:i').' - '.$this->certificateDisplayName($actor).' - '.$outcome.'] '.$notes;
        }
        $report->update([
            'status' => $outcome === 'dismissed' ? 'dismissed' : 'resolved',
            'outcome' => $outcome,
            'investigation_notes' => $combined !== '' ? $combined : $report->investigation_notes,
            'investigated_by' => $report->investigated_by ?: $actor->id,
            'investigated_at' => $report->investigated_at ?: now(),
            'resolved_by' => $actor->id,
            'resolved_at' => now(),
        ]);

        return $this->reportPayload($report->fresh());
    }

    // ===== Verification analytics =====

    public function analytics(string $tenantId, array $filters = []): array
    {
        $base = CertificateVerificationLog::where('tenant_id', $tenantId);
        if (! empty($filters['date_from'])) {
            $base->where('verified_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $base->where('verified_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }

        $total = (clone $base)->count();
        $byResultRaw = (clone $base)->selectRaw('result, count(*) as total')->groupBy('result')->pluck('total', 'result');
        $byMethodRaw = (clone $base)->selectRaw('method, count(*) as total')->groupBy('method')->pluck('total', 'method');
        $bySourceRaw = (clone $base)->selectRaw('source, count(*) as total')->groupBy('source')->pluck('total', 'source');
        $byResult = [];
        foreach (array_keys(CertificateVerificationLog::RESULTS) as $key) {
            $byResult[$key] = (int) ($byResultRaw[$key] ?? 0);
        }
        $byMethod = [];
        foreach (array_keys(CertificateVerificationLog::METHODS) as $key) {
            $byMethod[$key] = (int) ($byMethodRaw[$key] ?? 0);
        }
        $bySource = [];
        foreach (array_keys(CertificateVerificationLog::SOURCES) as $key) {
            $bySource[$key] = (int) ($bySourceRaw[$key] ?? 0);
        }

        $verifiedTimes = (clone $base)->whereNotNull('verified_at')->pluck('verified_at')
            ->map(fn ($value) => Carbon::parse($value))
            ->sort()
            ->values();
        $dailyMap = [];
        $monthlyMap = [];
        $annualMap = [];
        $hourlyMap = array_fill(0, 24, 0);
        $today = now()->format('Y-m-d');
        $thisMonth = now()->format('Y-m');
        $thisYear = now()->format('Y');
        $todayCount = 0;
        $monthCount = 0;
        $yearCount = 0;
        foreach ($verifiedTimes as $moment) {
            $day = $moment->format('Y-m-d');
            $month = $moment->format('Y-m');
            $year = $moment->format('Y');
            $dailyMap[$day] = ($dailyMap[$day] ?? 0) + 1;
            $monthlyMap[$month] = ($monthlyMap[$month] ?? 0) + 1;
            $annualMap[$year] = ($annualMap[$year] ?? 0) + 1;
            $hourlyMap[(int) $moment->format('G')]++;
            if ($day === $today) {
                $todayCount++;
            }
            if ($month === $thisMonth) {
                $monthCount++;
            }
            if ($year === $thisYear) {
                $yearCount++;
            }
        }
        ksort($dailyMap);
        ksort($monthlyMap);
        ksort($annualMap);
        if (empty($filters['date_from']) && count($dailyMap) > 30) {
            $dailyMap = array_slice($dailyMap, -30, null, true);
        }
        if (empty($filters['date_from']) && count($monthlyMap) > 12) {
            $monthlyMap = array_slice($monthlyMap, -12, null, true);
        }
        $peakHour = null;
        $peakHourCount = 0;
        foreach ($hourlyMap as $hour => $count) {
            if ($count > $peakHourCount) {
                $peakHourCount = $count;
                $peakHour = $hour;
            }
        }

        $byType = CertificateVerificationLog::where('certificate_verification_logs.tenant_id', $tenantId)
            ->when(! empty($filters['date_from']), fn ($q) => $q->where('certificate_verification_logs.verified_at', '>=', Carbon::parse($filters['date_from'])->startOfDay()))
            ->when(! empty($filters['date_to']), fn ($q) => $q->where('certificate_verification_logs.verified_at', '<=', Carbon::parse($filters['date_to'])->endOfDay()))
            ->join('certificate_issuances as ci', 'ci.id', '=', 'certificate_verification_logs.certificate_issuance_id')
            ->leftJoin('certificate_types as ct', 'ct.id', '=', 'ci.certificate_type_id')
            ->selectRaw("ct.id as certificate_type_id, ct.name as certificate_type, ct.code as certificate_type_code, count(*) as total, sum(case when certificate_verification_logs.result = 'authentic' then 1 else 0 end) as authentic, sum(case when certificate_verification_logs.result = 'invalid' then 1 else 0 end) as invalid")
            ->groupBy('ct.id', 'ct.name', 'ct.code')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'certificate_type_id' => $row->certificate_type_id,
                'certificate_type' => $row->certificate_type,
                'certificate_type_code' => $row->certificate_type_code,
                'total' => (int) $row->total,
                'authentic' => (int) $row->authentic,
                'invalid' => (int) $row->invalid,
            ])->values()->all();

        $mostVerified = CertificateVerificationLog::where('certificate_verification_logs.tenant_id', $tenantId)
            ->when(! empty($filters['date_from']), fn ($q) => $q->where('certificate_verification_logs.verified_at', '>=', Carbon::parse($filters['date_from'])->startOfDay()))
            ->when(! empty($filters['date_to']), fn ($q) => $q->where('certificate_verification_logs.verified_at', '<=', Carbon::parse($filters['date_to'])->endOfDay()))
            ->whereNotNull('certificate_verification_logs.certificate_issuance_id')
            ->join('certificate_issuances as ci', 'ci.id', '=', 'certificate_verification_logs.certificate_issuance_id')
            ->leftJoin('certificate_types as ct', 'ct.id', '=', 'ci.certificate_type_id')
            ->selectRaw("certificate_verification_logs.certificate_issuance_id as issuance_id, certificate_verification_logs.certificate_number as certificate_number, ci.recipient_name as recipient_name, ct.name as certificate_type, count(*) as total, sum(case when certificate_verification_logs.result = 'authentic' then 1 else 0 end) as authentic")
            ->groupBy('certificate_verification_logs.certificate_issuance_id', 'certificate_verification_logs.certificate_number', 'ci.recipient_name', 'ct.name')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'certificate_issuance_id' => $row->issuance_id,
                'certificate_number' => $row->certificate_number,
                'recipient_name' => $row->recipient_name,
                'certificate_type' => $row->certificate_type,
                'total_verifications' => (int) $row->total,
                'authentic_verifications' => (int) $row->authentic,
            ])->values()->all();

        $geo = (clone $base)
            ->selectRaw('country, city, location_label, count(*) as total')
            ->groupBy('country', 'city', 'location_label')
            ->orderByDesc('total')
            ->limit(25)
            ->get()
            ->map(fn ($row) => [
                'country' => $row->country,
                'city' => $row->city,
                'location_label' => $row->location_label,
                'total' => (int) $row->total,
            ])->values()->all();

        $fakeAttemptsQuery = CertificateFakeAttempt::where('tenant_id', $tenantId)
            ->when(! empty($filters['date_from']), fn ($q) => $q->where('created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay()))
            ->when(! empty($filters['date_to']), fn ($q) => $q->where('created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay()));
        $fakeAttemptsTotal = (clone $fakeAttemptsQuery)->count();
        $fakeByType = (clone $fakeAttemptsQuery)->selectRaw('attempt_type, count(*) as total')->groupBy('attempt_type')->pluck('total', 'attempt_type');

        return [
            'filters' => [
                'date_from' => $filters['date_from'] ?? null,
                'date_to' => $filters['date_to'] ?? null,
            ],
            'total_verifications' => $total,
            'period_counts' => [
                'daily' => $todayCount,
                'monthly' => $monthCount,
                'annual' => $yearCount,
            ],
            'series' => [
                'daily' => array_map(fn ($date, $count) => ['date' => $date, 'total' => $count], array_keys($dailyMap), array_values($dailyMap)),
                'monthly' => array_map(fn ($month, $count) => ['month' => $month, 'total' => $count], array_keys($monthlyMap), array_values($monthlyMap)),
                'annual' => array_map(fn ($year, $count) => ['year' => (string) $year, 'total' => $count], array_keys($annualMap), array_values($annualMap)),
            ],
            'by_result' => $byResult,
            'by_method' => $byMethod,
            'by_source' => $bySource,
            'by_certificate_type' => $byType,
            'most_verified_certificates' => $mostVerified,
            'geographic_distribution' => $geo,
            'peak_verification_time' => [
                'hour' => $peakHour,
                'hour_label' => $peakHour !== null ? str_pad((string) $peakHour, 2, '0', STR_PAD_LEFT).':00' : null,
                'count' => $peakHourCount,
                'hourly_distribution' => array_map(fn ($hour, $count) => ['hour' => $hour, 'total' => $count], array_keys($hourlyMap), array_values($hourlyMap)),
            ],
            'failed_verifications' => [
                'invalid' => $byResult['invalid'] ?? 0,
                'revoked' => $byResult['revoked'] ?? 0,
                'expired' => $byResult['expired'] ?? 0,
                'fake_attempts' => $fakeAttemptsTotal,
                'fake_attempts_by_type' => $fakeByType->map(fn ($count) => (int) $count)->all(),
            ],
            'third_party_api_usage' => $this->apiUsageSummary($tenantId, $filters),
        ];
    }

    public function apiUsageSummary(string $tenantId, array $filters = []): array
    {
        $base = CertificateVerificationLog::where('tenant_id', $tenantId)->where('source', 'api');
        if (! empty($filters['date_from'])) {
            $base->where('verified_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $base->where('verified_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        $totals = (clone $base)->selectRaw('result, count(*) as total')->groupBy('result')->pluck('total', 'result');
        $keyCounts = (clone $base)->whereNotNull('api_key_id')->selectRaw('api_key_id, count(*) as total')->groupBy('api_key_id')->pluck('total', 'api_key_id');
        $apiLogQuery = ApiLog::where('tenant_id', $tenantId)->where('endpoint', 'like', '%certificates/verify%');
        if (! empty($filters['date_from'])) {
            $apiLogQuery->where('created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $apiLogQuery->where('created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }

        return [
            'total_verifications' => (int) collect($totals)->sum(),
            'authentic' => (int) ($totals['authentic'] ?? 0),
            'invalid' => (int) ($totals['invalid'] ?? 0),
            'revoked' => (int) ($totals['revoked'] ?? 0),
            'expired' => (int) ($totals['expired'] ?? 0),
            'unique_api_keys' => $keyCounts->count(),
            'api_requests_logged' => (clone $apiLogQuery)->count(),
            'by_api_key' => $keyCounts->map(fn ($count, $keyId) => ['api_key_id' => $keyId, 'total' => (int) $count])->values()->all(),
        ];
    }

    public function apiUsage(string $tenantId, array $filters = [], int $perPage = 25): array
    {
        $settings = $this->verificationSettings($tenantId, false);
        $logsQuery = CertificateVerificationLog::where('tenant_id', $tenantId)->where('source', 'api')->with('apiKey:id,name,key_prefix');
        if (! empty($filters['date_from'])) {
            $logsQuery->where('verified_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $logsQuery->where('verified_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        $recentLogs = (clone $logsQuery)->orderByDesc('verified_at')->limit(50)->get()
            ->map(fn (CertificateVerificationLog $log) => $this->logPayload($log))->values()->all();

        $counts = (clone $logsQuery)->whereNotNull('api_key_id')->selectRaw('api_key_id, count(*) as total')->groupBy('api_key_id')->pluck('total', 'api_key_id');
        $keys = ApiKey::where('tenant_id', $tenantId)->orderBy('name')->get();
        $byKey = $keys->map(fn (ApiKey $key) => [
            'id' => $key->id,
            'name' => $key->name,
            'key_prefix' => $key->key_prefix,
            'key_type' => $key->key_type,
            'status' => $key->status,
            'allowed_modules' => $key->allowed_modules,
            'allowed_ips' => $key->allowed_ips,
            'rate_limit_per_min' => (int) $key->rate_limit_per_min,
            'usage_count' => (int) $key->usage_count,
            'last_used_at' => $key->last_used_at?->toIso8601String(),
            'expires_at' => $key->expires_at?->toIso8601String(),
            'revoked_at' => $key->revoked_at?->toIso8601String(),
            'certificate_verifications' => (int) ($counts[$key->id] ?? 0),
        ])->values()->all();

        $apiLogQuery = ApiLog::where('tenant_id', $tenantId)->where('endpoint', 'like', '%certificates/verify%');
        if (! empty($filters['date_from'])) {
            $apiLogQuery->where('created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $apiLogQuery->where('created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        $apiLogTotal = (clone $apiLogQuery)->count();
        $apiLogs = (clone $apiLogQuery)->with('apiKey:id,name,key_prefix')->orderByDesc('created_at')->limit(50)->get()
            ->map(fn (ApiLog $log) => [
                'id' => $log->id,
                'api_key_id' => $log->api_key_id,
                'api_key' => $log->apiKey ? ['id' => $log->apiKey->id, 'name' => $log->apiKey->name, 'key_prefix' => $log->apiKey->key_prefix] : null,
                'endpoint' => $log->endpoint,
                'method' => $log->method,
                'ip_address' => $log->ip_address,
                'status_code' => $log->status_code,
                'response_time_ms' => $log->response_time_ms,
                'error_message' => $log->error_message,
                'created_at' => $log->created_at?->toIso8601String(),
            ])->values()->all();

        return [
            'api_enabled' => $settings ? (bool) $settings->api_enabled : true,
            'rate_limit_per_min' => $settings ? (int) $settings->api_rate_limit_per_min : 60,
            'endpoints' => [
                'post' => url('/api/external/certificates/verify'),
                'get' => url('/api/external/certificates/verify/{certificate_number}'),
                'auth_header' => 'X-Api-Key',
                'module_scope' => 'external',
                'response_fields' => ['certificate_number', 'is_valid', 'recipient_name', 'certificate_type', 'issue_date', 'issuing_school', 'status'],
            ],
            'summary' => $this->apiUsageSummary($tenantId, $filters),
            'by_api_key' => $byKey,
            'recent_verifications' => $recentLogs,
            'api_logs_total' => $apiLogTotal,
            'recent_api_calls' => $apiLogs,
        ];
    }

    // ===== Certificate holder dashboard =====

    public function holderDashboard(User $user): array
    {
        $tenantId = (string) $user->tenant_id;
        $certificates = $this->holderCertificatesQuery($user)->orderByDesc('issue_date')->orderByDesc('created_at')->get();
        $issuanceIds = $certificates->pluck('id')->values()->all();
        $logs = $issuanceIds === [] ? collect() : CertificateVerificationLog::whereIn('certificate_issuance_id', $issuanceIds)
            ->orderByDesc('verified_at')
            ->get(['id', 'certificate_issuance_id', 'certificate_number', 'result', 'method', 'device_type', 'location_label', 'verified_at']);
        $logsByIssuance = $logs->groupBy('certificate_issuance_id');
        $alertsQuery = CertificateHolderAlert::where('tenant_id', $tenantId)->where('recipient_user_id', $user->id);
        $unreadAlerts = (clone $alertsQuery)->where('is_read', false)->count();
        $alerts = (clone $alertsQuery)->orderByDesc('created_at')->limit(50)->get();

        $certificateRows = $certificates->map(function (CertificateIssuance $issuance) use ($logsByIssuance) {
            $issuanceLogs = $logsByIssuance->get($issuance->id, collect());
            $last = $issuanceLogs->first();
            $locations = $issuanceLogs->pluck('location_label')->filter()->unique()->values();
            $type = $issuance->certificateType;

            return [
                'id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'certificate_type' => $type?->name,
                'certificate_type_code' => $type?->code,
                'recipient_name' => $issuance->recipient_name,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'expiry_date' => $this->verificationResolveExpiryDate($issuance),
                'status' => $issuance->status,
                'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
                'is_revoked' => $issuance->status === 'revoked',
                'verify_url' => $issuance->verify_url,
                'verification_count' => $issuanceLogs->count(),
                'authentic_count' => $issuanceLogs->where('result', 'authentic')->count(),
                'last_verified_at' => $last?->verified_at?->toIso8601String(),
                'last_location' => $last?->location_label,
                'locations_count' => $locations->count(),
            ];
        })->values()->all();

        $recentVerifications = $logs->take(30)->map(fn (CertificateVerificationLog $log) => [
            'id' => $log->id,
            'certificate_issuance_id' => $log->certificate_issuance_id,
            'certificate_number' => $log->certificate_number,
            'result' => $log->result,
            'result_label' => CertificateVerificationLog::RESULTS[$log->result] ?? $log->result,
            'badge' => $this->verificationBadge((string) $log->result),
            'method' => $log->method,
            'method_label' => CertificateVerificationLog::METHODS[$log->method] ?? $log->method,
            'device_type' => $log->device_type,
            'approximate_location' => $log->location_label ?: 'Unknown',
            'verified_at' => $log->verified_at?->toIso8601String(),
        ])->values()->all();

        return [
            'summary' => [
                'total_certificates' => count($certificateRows),
                'active_certificates' => $certificates->where('status', 'issued')->count(),
                'revoked_certificates' => $certificates->where('status', 'revoked')->count(),
                'total_verifications' => $logs->count(),
                'authentic_verifications' => $logs->where('result', 'authentic')->count(),
                'failed_verifications' => $logs->whereIn('result', ['invalid', 'revoked', 'expired'])->count(),
                'unread_alerts' => $unreadAlerts,
                'last_verified_at' => $logs->first()?->verified_at?->toIso8601String(),
            ],
            'certificates' => $certificateRows,
            'recent_verifications' => $recentVerifications,
            'alerts' => $alerts->map(fn (CertificateHolderAlert $alert) => $this->alertPayload($alert))->values()->all(),
            'privacy_note' => 'Approximate location (country/city) is shown for verification activity. IP addresses and personal verifier details are not exposed.',
        ];
    }

    public function holderAlerts(User $user, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateHolderAlert::where('tenant_id', $user->tenant_id)->where('recipient_user_id', $user->id);
        if (! empty($filters['alert_type'])) {
            $query->where('alert_type', $filters['alert_type']);
        }
        if (isset($filters['is_read']) && $filters['is_read'] !== null && $filters['is_read'] !== '') {
            $query->where('is_read', filter_var($filters['is_read'], FILTER_VALIDATE_BOOLEAN));
        }
        $query->orderByDesc('created_at')->orderByDesc('id');

        return $query->paginate($perPage)->through(fn (CertificateHolderAlert $alert) => $this->alertPayload($alert));
    }

    public function holderAlertRead(User $user, string $alertId): array
    {
        if (! Str::isUuid($alertId)) {
            abort(404);
        }
        $alert = CertificateHolderAlert::where('tenant_id', $user->tenant_id)
            ->where('recipient_user_id', $user->id)
            ->find($alertId);
        if (! $alert) {
            abort(404);
        }
        if (! $alert->is_read) {
            $alert->update(['is_read' => true, 'read_at' => now()]);
        }

        return $this->alertPayload($alert->fresh());
    }

    public function alertPayload(CertificateHolderAlert $alert): array
    {
        return [
            'id' => $alert->id,
            'tenant_id' => $alert->tenant_id,
            'certificate_issuance_id' => $alert->certificate_issuance_id,
            'certificate_number' => $alert->certificate_number,
            'alert_type' => $alert->alert_type,
            'alert_type_label' => CertificateHolderAlert::TYPES[$alert->alert_type] ?? $alert->alert_type,
            'title' => $alert->title,
            'message' => $alert->message,
            'verification_log_id' => $alert->verification_log_id,
            'country' => $alert->country,
            'city' => $alert->city,
            'location_label' => $alert->location_label,
            'is_read' => (bool) $alert->is_read,
            'read_at' => $alert->read_at?->toIso8601String(),
            'metadata' => $alert->metadata,
            'created_at' => $alert->created_at?->toIso8601String(),
        ];
    }

    protected function holderCertificatesQuery(User $user)
    {
        $tenantId = (string) $user->tenant_id;
        $studentIds = $this->certificateLinkedStudentIds($tenantId, $user);
        $staffIds = Teacher::where('tenant_id', $tenantId)->where('user_id', $user->id)->pluck('id')
            ->merge(Employee::where('tenant_id', $tenantId)->where('user_id', $user->id)->pluck('id'))
            ->unique()->values()->all();
        if ($user->profile_id) {
            $staffIds[] = (string) $user->profile_id;
        }
        $staffIds = array_values(array_unique(array_filter($staffIds)));
        $requestIds = \App\Models\CertificateRequest::where('tenant_id', $tenantId)
            ->where('requester_user_id', $user->id)
            ->pluck('id')->all();
        $alertIssuanceIds = CertificateHolderAlert::where('tenant_id', $tenantId)
            ->where('recipient_user_id', $user->id)
            ->whereNotNull('certificate_issuance_id')
            ->pluck('certificate_issuance_id')
            ->all();

        return CertificateIssuance::where('tenant_id', $tenantId)
            ->whereIn('status', ['issued', 'revoked'])
            ->where(function ($where) use ($studentIds, $staffIds, $requestIds, $alertIssuanceIds, $user) {
                $has = false;
                if ($studentIds !== []) {
                    $where->orWhere(function ($q) use ($studentIds) {
                        $q->where('recipient_type', 'student')->whereIn('recipient_id', $studentIds);
                    });
                    $has = true;
                }
                if ($staffIds !== []) {
                    $where->orWhere(function ($q) use ($staffIds) {
                        $q->where('recipient_type', 'staff')->whereIn('recipient_id', $staffIds);
                    });
                    $has = true;
                }
                if ($requestIds !== []) {
                    $where->orWhereIn('request_id', $requestIds);
                    $has = true;
                }
                if ($alertIssuanceIds !== []) {
                    $where->orWhereIn('id', $alertIssuanceIds);
                    $has = true;
                }
                if (! empty($user->email)) {
                    $where->orWhere('recipient_email', $user->email);
                    $has = true;
                }
                if (! $has) {
                    $where->whereRaw('1 = 0');
                }
            })
            ->with(['certificateType:id,name,code']);
    }
}
