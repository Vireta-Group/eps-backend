<?php

namespace App\Services\Certificate\Concerns;

use App\Models\CertificateIssuance;
use App\Models\CertificateRevocation;
use App\Models\CertificateVerificationLog;
use App\Models\CertificateVerificationSetting;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait CertificateVerificationHelpers
{
    use CertificateIssueHelpers;

    // ===== Settings =====

    protected function verificationSettingsDefaults(): array
    {
        return [
            'portal_enabled' => true,
            'public_verification_enabled' => true,
            'require_name_match' => false,
            'allow_offline_verification' => true,
            'offline_cache_hours' => 24,
            'api_enabled' => true,
            'api_rate_limit_per_min' => 60,
            'fake_attempt_threshold' => 3,
            'fake_attempt_window_minutes' => 60,
            'notify_admin_fake_attempts' => true,
            'notify_holder_new_location' => true,
            'notify_holder_on_revocation' => true,
            'qr_error_correction' => 'H',
            'qr_size' => 320,
            'qr_foreground_color' => '#111827',
            'qr_background_color' => '#ffffff',
            'qr_quiet_zone' => 4,
            'qr_border_width' => 1,
            'qr_logo_enabled' => false,
            'qr_logo_url' => null,
        ];
    }

    protected function verificationSettings(string $tenantId, bool $create = true): ?CertificateVerificationSetting
    {
        $settings = CertificateVerificationSetting::where('tenant_id', $tenantId)->first();
        if ($settings || ! $create) {
            return $settings;
        }

        return CertificateVerificationSetting::create(
            array_merge($this->verificationSettingsDefaults(), ['tenant_id' => $tenantId])
        );
    }

    protected function verificationSettingsPayload(string $tenantId, ?CertificateVerificationSetting $settings = null): array
    {
        $settings = $settings ?: $this->verificationSettings($tenantId, false);
        $defaults = $this->verificationSettingsDefaults();
        $values = $settings ? $settings->toArray() : $defaults;
        $merged = array_merge($defaults, array_filter($values, fn ($value) => $value !== null));

        return [
            'id' => $settings?->id,
            'tenant_id' => $tenantId,
            'portal_enabled' => (bool) ($merged['portal_enabled'] ?? true),
            'public_verification_enabled' => (bool) ($merged['public_verification_enabled'] ?? true),
            'require_name_match' => (bool) ($merged['require_name_match'] ?? false),
            'allow_offline_verification' => (bool) ($merged['allow_offline_verification'] ?? true),
            'offline_cache_hours' => (int) ($merged['offline_cache_hours'] ?? 24),
            'api_enabled' => (bool) ($merged['api_enabled'] ?? true),
            'api_rate_limit_per_min' => (int) ($merged['api_rate_limit_per_min'] ?? 60),
            'fake_attempt_threshold' => (int) ($merged['fake_attempt_threshold'] ?? 3),
            'fake_attempt_window_minutes' => (int) ($merged['fake_attempt_window_minutes'] ?? 60),
            'notify_admin_fake_attempts' => (bool) ($merged['notify_admin_fake_attempts'] ?? true),
            'notify_holder_new_location' => (bool) ($merged['notify_holder_new_location'] ?? true),
            'notify_holder_on_revocation' => (bool) ($merged['notify_holder_on_revocation'] ?? true),
            'qr_error_correction' => (string) ($merged['qr_error_correction'] ?? 'H'),
            'qr_size' => (int) ($merged['qr_size'] ?? 320),
            'qr_foreground_color' => (string) ($merged['qr_foreground_color'] ?? '#111827'),
            'qr_background_color' => (string) ($merged['qr_background_color'] ?? '#ffffff'),
            'qr_quiet_zone' => (int) ($merged['qr_quiet_zone'] ?? 4),
            'qr_border_width' => (int) ($merged['qr_border_width'] ?? 1),
            'qr_logo_enabled' => (bool) ($merged['qr_logo_enabled'] ?? false),
            'qr_logo_url' => $merged['qr_logo_url'] ?? null,
            'verification_page_title' => $merged['verification_page_title'] ?? null,
            'verification_page_message' => $merged['verification_page_message'] ?? null,
            'revocation_policy' => $merged['revocation_policy'] ?? null,
            'qr_properties' => [
                'error_correction_level' => (string) ($merged['qr_error_correction'] ?? 'H'),
                'error_correction_label' => CertificateVerificationSetting::ERROR_CORRECTION_LEVELS[(string) ($merged['qr_error_correction'] ?? 'H')] ?? 'High (30%)',
                'size' => (int) ($merged['qr_size'] ?? 320),
                'foreground_color' => (string) ($merged['qr_foreground_color'] ?? '#111827'),
                'background_color' => (string) ($merged['qr_background_color'] ?? '#ffffff'),
                'quiet_zone' => (int) ($merged['qr_quiet_zone'] ?? 4),
                'border_width' => (int) ($merged['qr_border_width'] ?? 1),
                'logo_enabled' => (bool) ($merged['qr_logo_enabled'] ?? false),
                'logo_url' => $merged['qr_logo_url'] ?? null,
            ],
            'updated_at' => $settings?->updated_at?->toIso8601String(),
        ];
    }

    // ===== QR payload / hash helpers =====

    protected function verificationRecipientNameHash(string $tenantId, string $certificateNumber, ?string $recipientName): string
    {
        $key = (string) (config('app.key') ?: 'certificate-verification');
        $normalized = $this->verificationNormalizeName($recipientName);
        $hash = hash_hmac('sha256', $tenantId.'|'.$certificateNumber.'|'.$normalized, $key);

        return substr($hash, 0, 32);
    }

    protected function verificationNormalizeName(?string $name): string
    {
        $value = trim((string) $name);

        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    protected function verificationBuildQrPayload(
        string $tenantId,
        string $certificateNumber,
        string $certificateTypeName,
        string $certificateTypeCode,
        string $recipientName,
        string $issueDate,
        string $verifyUrl,
        ?string $expiryDate,
        string $tamperHash
    ): array {
        return [
            'version' => 1,
            'certificate_number' => $certificateNumber,
            'certificate_type' => $certificateTypeName,
            'certificate_type_code' => $certificateTypeCode,
            'recipient_name_hash' => $this->verificationRecipientNameHash($tenantId, $certificateNumber, $recipientName),
            'issue_date' => $issueDate,
            'issuing_school_id' => $tenantId,
            'verification_url' => $verifyUrl,
            'expiry_date' => $expiryDate,
            'tamper_hash' => $tamperHash,
        ];
    }

    protected function verificationQrPayloadString(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    protected function verificationQrPayloadFromString(?string $raw): ?array
    {
        if (! is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || empty($decoded['certificate_number'])) {
            return null;
        }

        return $decoded;
    }

    protected function verificationTamperPayloadForIssuance(CertificateIssuance $issuance): ?array
    {
        $metadata = is_array($issuance->metadata) ? $issuance->metadata : [];
        if (is_array($metadata['tamper_payload'] ?? null) && ! empty($metadata['tamper_payload'])) {
            return $metadata['tamper_payload'];
        }
        if (! $issuance->certificate_number) {
            return null;
        }
        $issuance->loadMissing(['certificateType', 'template']);
        $type = $issuance->certificateType
            ?: ($issuance->certificate_type_id ? \App\Models\CertificateType::find($issuance->certificate_type_id) : null);
        if (! $type) {
            return null;
        }
        $snapshot = is_array($issuance->template_snapshot) ? $issuance->template_snapshot : [];
        $templateName = (string) ($snapshot['name'] ?? $issuance->template?->name ?? '');
        $recipient = [
            'recipient_name' => $issuance->recipient_name,
            'recipient_code' => $issuance->recipient_code,
        ];

        return $this->certificateTamperPayload(
            $issuance->tenant_id,
            $issuance->certificate_number,
            $type,
            $recipient,
            $issuance->issue_date?->format('Y-m-d') ?: (string) $issuance->issue_date,
            (string) ($issuance->verify_url ?: $this->certificateVerifyUrl($issuance->certificate_number)),
            $templateName
        );
    }

    protected function verificationRecomputeTamperHash(CertificateIssuance $issuance): ?string
    {
        $payload = $this->verificationTamperPayloadForIssuance($issuance);

        return is_array($payload) ? $this->certificateTamperHashFromPayload($payload) : null;
    }

    protected function verificationExtractQrString(Request|array $source): ?string
    {
        $get = function (string $key) use ($source) {
            if ($source instanceof Request) {
                return $source->input($key);
            }

            return $source[$key] ?? null;
        };
        foreach (['qr_data', 'qr_payload', 'qr', 'payload', 'encoded_data'] as $key) {
            $value = $get($key);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            if (is_array($value) && ! empty($value['certificate_number'])) {
                return $this->verificationQrPayloadString($value);
            }
        }

        return null;
    }

    /**
     * Parse QR / manual number / combined input.
     *
     * @return array{method:string,number:?string,name:?string,qr_payload:?array,qr_raw:?string,from_qr:bool}
     */
    protected function verificationParseInput(?string $qr, ?string $number, ?string $name, ?string $requestedMethod = null): array
    {
        $qr = is_string($qr) ? trim($qr) : null;
        $number = is_string($number) ? trim($number) : null;
        $name = is_string($name) ? trim($name) : null;

        $payload = null;
        $qrRaw = null;
        $fromQr = false;
        if ($qr !== null && $qr !== '') {
            $qrRaw = $qr;
            $decoded = $this->verificationQrPayloadFromString($qr);
            if ($decoded) {
                $payload = $decoded;
                $fromQr = true;
                if (! $number) {
                    $number = (string) ($decoded['certificate_number'] ?? '');
                }
            } elseif (str_contains($qr, '/verify/')) {
                $path = parse_url($qr, PHP_URL_PATH) ?: $qr;
                $parts = explode('/verify/', $path, 2);
                $candidate = trim((string) end($parts), '/');
                $number = $number ?: rawurldecode($candidate);
                $fromQr = true;
            } else {
                $number = $number ?: $qr;
                $fromQr = true;
            }
        }

        $number = $number !== null && $number !== '' ? $number : null;
        $name = $name !== null && $name !== '' ? $name : null;

        $method = $requestedMethod;
        if (! is_string($method) || $method === '') {
            if ($fromQr && $payload) {
                $method = 'qr_scan';
            } elseif ($name !== null) {
                $method = 'combined';
            } else {
                $method = 'manual_number';
            }
        }

        return [
            'method' => $method,
            'number' => $number,
            'name' => $name,
            'qr_payload' => $payload,
            'qr_raw' => $qrRaw,
            'from_qr' => $fromQr,
        ];
    }

    protected function verificationBadge(string $result): array
    {
        return match ($result) {
            'authentic' => ['key' => 'authentic', 'label' => 'AUTHENTIC', 'color' => 'green', 'icon' => '✅', 'message' => 'Certificate is authentic and valid.'],
            'revoked' => ['key' => 'revoked', 'label' => 'REVOKED', 'color' => 'orange', 'icon' => '⚠️', 'message' => 'This certificate has been revoked.'],
            'expired' => ['key' => 'expired', 'label' => 'EXPIRED', 'color' => 'gray', 'icon' => '⌛', 'message' => 'This certificate has expired.'],
            default => ['key' => 'invalid', 'label' => 'INVALID', 'color' => 'red', 'icon' => '❌', 'message' => 'Certificate not found or not authentic.'],
        };
    }

    protected function verificationMethodLabel(?string $method): string
    {
        $key = (string) $method;

        return CertificateVerificationLog::METHODS[$key] ?? CertificateVerificationLog::METHODS['manual_number'];
    }

    // ===== Request context =====

    protected function verificationClientContext(Request $request, ?string $appName = null): array
    {
        $ip = $request->ip();
        $isLocal = $this->verificationIsLocalIp($ip);
        $country = $this->verificationCleanHeader($request->header('CF-IPCountry') ?: $request->header('X-Country') ?: $request->header('X-Country-Code'));
        $city = $this->verificationCleanHeader($request->header('X-City') ?: $request->header('CF-IPCity') ?: $request->input('city'));
        if ($isLocal) {
            $country = $country ?: 'Local Network';
            $city = $city ?: 'Local';
        }
        $country = $country !== '' ? Str::limit($country, 100, '') : null;
        $city = $city !== '' ? Str::limit($city, 100, '') : null;
        $locationLabel = trim(implode(', ', array_filter([$city, $country])));
        $locationLabel = $locationLabel !== '' ? Str::limit($locationLabel, 150, '') : ($isLocal ? 'Local Network' : 'Unknown');

        $ua = (string) ($request->userAgent() ?: '');
        $referral = $request->header('X-Referral-Source')
            ?: $request->input('referral_source')
            ?: ($request->headers->get('referer') ?: null);
        if (is_string($referral) && $referral !== '') {
            $refererHost = parse_url($referral, PHP_URL_HOST);
            $referral = $refererHost ?: $referral;
            $referral = Str::limit(trim((string) $referral), 150, '');
        }

        $app = $appName
            ?: $request->header('X-App-Name')
            ?: $request->input('app_name');

        return [
            'ip_address' => $ip,
            'country' => $country,
            'city' => $city,
            'location_label' => $locationLabel,
            'device_type' => $this->verificationDeviceType($ua),
            'browser' => $this->verificationBrowser($ua),
            'app_name' => $app ? Str::limit((string) $app, 120, '') : null,
            'user_agent' => $ua !== '' ? Str::limit($ua, 1000, '') : null,
            'referral_source' => $referral ?: null,
        ];
    }

    protected function verificationIsLocalIp(?string $ip): bool
    {
        if (! $ip) {
            return true;
        }
        if (in_array($ip, ['127.0.0.1', '::1'], true)) {
            return true;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    protected function verificationCleanHeader(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        return trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $value) ?? '');
    }

    protected function verificationDeviceType(string $agent): string
    {
        $lower = strtolower($agent);
        if ($lower === '') {
            return 'Unknown';
        }
        if (preg_match('/bot|crawl|spider|slurp|facebookexternalhit|curl|wget|python|postman/i', $lower)) {
            return 'Bot';
        }
        if (preg_match('/ipad|tablet|playbook|silk|(android(?!.*mobile))/i', $lower)) {
            return 'Tablet';
        }
        if (preg_match('/mobile|iphone|ipod|android.*mobile|windows phone|blackberry|opera mini/i', $lower)) {
            return 'Mobile';
        }

        return 'Desktop';
    }

    protected function verificationBrowser(string $agent): string
    {
        $lower = strtolower($agent);
        if ($lower === '') {
            return 'Unknown';
        }
        $map = [
            'Edg' => '/edg\//',
            'Opera' => '/opr\/|opera/',
            'Chrome' => '/chrome|crios/',
            'Firefox' => '/firefox|fxios/',
            'Safari' => '/safari/',
            'Postman' => '/postman/',
            'curl' => '/curl/',
        ];
        foreach ($map as $name => $pattern) {
            if (preg_match($pattern, $lower)) {
                return $name;
            }
        }

        return 'Other';
    }

    // ===== Tenant / status checks =====

    protected function verificationTenantIsActive(?Tenant $tenant): bool
    {
        if (! $tenant || $tenant->trashed()) {
            return false;
        }
        $status = (string) ($tenant->tenant_status ?? '');

        return in_array($status, ['active', 'trial'], true);
    }

    protected function verificationResolveExpiryDate(CertificateIssuance $issuance): ?string
    {
        if ($issuance->expiry_date) {
            return $issuance->expiry_date->format('Y-m-d');
        }
        $issuance->loadMissing('certificateType');
        $days = (int) ($issuance->certificateType?->validity_period_days ?? 0);
        if ($days <= 0) {
            return null;
        }
        $base = $issuance->issue_date ? Carbon::parse($issuance->issue_date) : ($issuance->issued_at ? Carbon::parse($issuance->issued_at) : null);
        if (! $base) {
            return null;
        }

        return $base->copy()->addDays($days)->format('Y-m-d');
    }

    // ===== Immutable hash-chained verification log =====

    protected function verificationLogHash(array $data, ?string $previousHash): string
    {
        $payload = [
            'tenant_id' => $data['tenant_id'] ?? null,
            'certificate_issuance_id' => $data['certificate_issuance_id'] ?? null,
            'certificate_number' => $data['certificate_number'] ?? null,
            'method' => $data['method'] ?? null,
            'source' => $data['source'] ?? null,
            'result' => $data['result'] ?? null,
            'reason' => $data['reason'] ?? null,
            'verified_at' => $data['verified_at'] ?? null,
            'ip_address' => $data['ip_address'] ?? null,
            'country' => $data['country'] ?? null,
            'city' => $data['city'] ?? null,
            'device_type' => $data['device_type'] ?? null,
            'browser' => $data['browser'] ?? null,
            'api_key_id' => $data['api_key_id'] ?? null,
            'previous_hash' => $previousHash,
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    protected function verificationAppendLog(array $attributes): CertificateVerificationLog
    {
        $tenantId = $attributes['tenant_id'] ?? null;
        $previous = CertificateVerificationLog::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId), fn ($q) => $q->whereNull('tenant_id'))
            ->orderByDesc('verified_at')
            ->orderByDesc('id')
            ->value('log_hash');
        $verifiedAt = $attributes['verified_at'] ?? now();
        $verifiedAt = $verifiedAt instanceof Carbon ? $verifiedAt : Carbon::parse($verifiedAt);
        $attributes['verified_at'] = $verifiedAt;
        $attributes['previous_hash'] = $previous;
        $attributes['log_hash'] = $this->verificationLogHash([
            'tenant_id' => $tenantId,
            'certificate_issuance_id' => $attributes['certificate_issuance_id'] ?? null,
            'certificate_number' => $attributes['certificate_number'] ?? null,
            'method' => $attributes['method'] ?? null,
            'source' => $attributes['source'] ?? null,
            'result' => $attributes['result'] ?? null,
            'reason' => $attributes['reason'] ?? null,
            'verified_at' => $verifiedAt->toIso8601String(),
            'ip_address' => $attributes['ip_address'] ?? null,
            'country' => $attributes['country'] ?? null,
            'city' => $attributes['city'] ?? null,
            'device_type' => $attributes['device_type'] ?? null,
            'browser' => $attributes['browser'] ?? null,
            'api_key_id' => $attributes['api_key_id'] ?? null,
        ], $previous);
        $attributes['created_at'] = $verifiedAt;

        return CertificateVerificationLog::create($attributes);
    }

    protected function verificationVerifyLogChain(string $tenantId, ?string $certificateIssuanceId = null): array
    {
        $query = CertificateVerificationLog::where('tenant_id', $tenantId)
            ->when($certificateIssuanceId, fn ($q) => $q->where('certificate_issuance_id', $certificateIssuanceId))
            ->orderBy('verified_at')
            ->orderBy('id');
        $total = (clone $query)->count();
        $previous = null;
        $checked = 0;
        $broken = [];
        foreach ($query->cursor() as $log) {
            $checked++;
            $expected = $this->verificationLogHash([
                'tenant_id' => $log->tenant_id,
                'certificate_issuance_id' => $log->certificate_issuance_id,
                'certificate_number' => $log->certificate_number,
                'method' => $log->method,
                'source' => $log->source,
                'result' => $log->result,
                'reason' => $log->reason,
                'verified_at' => $log->verified_at?->toIso8601String(),
                'ip_address' => $log->ip_address,
                'country' => $log->country,
                'city' => $log->city,
                'device_type' => $log->device_type,
                'browser' => $log->browser,
                'api_key_id' => $log->api_key_id,
            ], $previous);
            if (! hash_equals((string) $log->log_hash, $expected) || (string) $log->previous_hash !== (string) $previous) {
                $broken[] = [
                    'log_id' => $log->id,
                    'certificate_number' => $log->certificate_number,
                    'verified_at' => $log->verified_at?->toIso8601String(),
                    'reason' => (string) $log->previous_hash !== (string) $previous ? 'previous_hash_mismatch' : 'log_hash_mismatch',
                ];
                if (count($broken) >= 20) {
                    break;
                }
            }
            $previous = $log->log_hash;
        }

        return [
            'chain_valid' => $broken === [],
            'total_logs' => $total,
            'checked' => $checked,
            'broken_count' => count($broken),
            'broken_entries' => $broken,
            'message' => $broken === [] ? 'Verification log hash chain is intact.' : 'Verification log hash chain has mismatches.',
        ];
    }

    // ===== Notification helpers =====

    protected function verificationAdminUserIds(string $tenantId): array
    {
        return $this->certificateApproverUserIds($tenantId, ['school_admin', 'principal', 'admin']);
    }

    protected function verificationNotificationVariables(string $tenantId, array $values = []): array
    {
        $now = now();

        return array_merge([
            'message' => '',
            'school_name' => $this->certificateNotificationSchoolName($tenantId),
            'date' => $now->format('Y-m-d'),
            'time' => $now->format('H:i'),
            'subject' => '',
            'action' => '',
            'status' => '',
            'status_label' => '',
            'certificate_type' => '',
            'certificate_type_code' => '',
            'certificate_number' => '',
            'recipient_name' => '',
            'student_name' => '',
            'student_code' => '',
            'class_name' => '',
            'section_name' => '',
            'issue_date' => '',
            'expiry_date' => '',
            'authority_name' => '',
            'issued_by' => '',
            'reason' => '',
            'rejection_reason' => '',
            'verification_method' => '',
            'verification_result' => '',
            'verification_result_label' => '',
            'verification_url' => '',
            'verifier_ip' => '',
            'verifier_location' => '',
            'verifier_device' => '',
            'verifier_browser' => '',
            'attempt_count' => '',
            'report_reason' => '',
            'report_reason_label' => '',
            'report_description' => '',
            'reporter_name' => '',
            'reporter_email' => '',
            'reporter_phone' => '',
            'location' => '',
            'alert_title' => '',
            'alert_message' => '',
            'revocation_certificate_number' => '',
            'revocation_date' => '',
            'reinstatement_reason' => '',
            'revoked_by' => '',
        ], $values);
    }

    protected function verificationNotifyFakeAttempt(string $tenantId, array $variables, array $userIds = []): array
    {
        $context = $this->certificateEngineContext($userIds);
        if ($context === []) {
            return $this->emptyCertificateNotificationResult();
        }
        try {
            return $this->engine->trigger($tenantId, 'certificate.verification.fake_attempt', $variables, $context);
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function verificationNotifySuspiciousReport(string $tenantId, array $variables, array $userIds = []): array
    {
        $context = $this->certificateEngineContext($userIds);
        if ($context === []) {
            return $this->emptyCertificateNotificationResult();
        }
        try {
            return $this->engine->trigger($tenantId, 'certificate.verification.suspicious_report', $variables, $context);
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function verificationNotifyRevoked(string $tenantId, array $variables, array $userIds = []): array
    {
        $context = $this->certificateEngineContext($userIds);
        if ($context === []) {
            return $this->emptyCertificateNotificationResult();
        }
        try {
            return $this->engine->trigger($tenantId, 'certificate.revoked', $variables, $context);
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function verificationNotifyNewLocation(string $tenantId, array $variables, array $userIds = []): array
    {
        $context = $this->certificateEngineContext($userIds);
        if ($context === []) {
            return $this->emptyCertificateNotificationResult();
        }
        try {
            return $this->engine->trigger($tenantId, 'certificate.verification.new_location', $variables, $context);
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }
}
