<?php

namespace App\Services\Certificate;

use App\Models\CertificateIntegrationSetting;
use App\Models\CertificateIntegrationSubmission;
use App\Models\CertificateIssuance;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateAnalyticsHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class CertificateIntegrationService
{
    use CertificateAnalyticsHelpers;

    protected function typeDescription(string $type): string
    {
        return match ($type) {
            'university_admission' => 'Send student certificates to university admission systems through API.',
            'government_portal' => 'Submit certificate records to government education portals.',
            'professional_body' => 'Verify certificates for professional certification bodies.',
            'hr_system' => 'Push and validate staff certificates with the HR system.',
            default => 'External certificate integration.',
        };
    }

    protected function typePrefix(string $type): string
    {
        return match ($type) {
            'university_admission' => 'UNI',
            'government_portal' => 'GOV',
            'professional_body' => 'PRO',
            'hr_system' => 'HR',
            default => 'EXT',
        };
    }

    protected function defaultSettings(string $type): array
    {
        return [
            'integration_type' => $type,
            'name' => CertificateIntegrationSetting::TYPES[$type] ?? Str::headline($type),
            'is_enabled' => false,
            'endpoint_url' => null,
            'auth_type' => 'api_key',
            'api_key_configured' => false,
            'api_key_last4' => null,
            'callback_url' => null,
            'settings' => [
                'simulate_failure' => false,
                'timeout_seconds' => 15,
            ],
            'metadata' => [],
        ];
    }

    protected function settingValues(?CertificateIntegrationSetting $setting, string $type): array
    {
        if (! $setting) {
            return $this->defaultSettings($type);
        }
        $defaults = $this->defaultSettings($type);
        $values = array_merge($defaults, $setting->only([
            'integration_type', 'name', 'is_enabled', 'endpoint_url', 'auth_type',
            'api_key_last4', 'callback_url', 'settings', 'metadata',
        ]));
        $values['is_enabled'] = (bool) $setting->is_enabled;
        $values['api_key_configured'] = ! empty($setting->api_key_hash);
        $values['api_key_last4'] = $setting->api_key_last4;
        $values['settings'] = array_merge($defaults['settings'], is_array($setting->settings) ? $setting->settings : []);
        $values['metadata'] = is_array($setting->metadata) ? $setting->metadata : [];
        $values['updated_at'] = $setting->updated_at?->toIso8601String();
        $values['updated_by'] = $setting->updated_by;

        return $values;
    }

    protected function settingsPayload(?CertificateIntegrationSetting $setting, string $type): array
    {
        $values = $this->settingValues($setting, $type);
        $values['integration_type_label'] = CertificateIntegrationSetting::TYPES[$type] ?? Str::headline($type);
        $values['auth_type_label'] = CertificateIntegrationSetting::AUTH_TYPES[$values['auth_type'] ?? 'api_key'] ?? ($values['auth_type'] ?? 'api_key');
        $values['description'] = $this->typeDescription($type);
        $values['configured'] = $setting !== null;
        $values['mode'] = 'simulated_integration_ready';
        if ($setting) {
            $values['id'] = $setting->id;
        }

        return $values;
    }

    public function meta(string $tenantId): array
    {
        $settings = CertificateIntegrationSetting::where('tenant_id', $tenantId)->get()->keyBy('integration_type');
        $submissions = CertificateIntegrationSubmission::where('tenant_id', $tenantId);

        return [
            'integration_types' => collect(CertificateIntegrationSetting::TYPES)->map(fn ($label, $key) => [
                'value' => $key,
                'label' => $label,
                'description' => $this->typeDescription($key),
                'configured' => $settings->has($key),
                'enabled' => (bool) ($settings->get($key)?->is_enabled),
            ])->values()->all(),
            'auth_types' => collect(CertificateIntegrationSetting::AUTH_TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'statuses' => collect(CertificateIntegrationSubmission::STATUSES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'stats' => [
                'configured_integrations' => $settings->count(),
                'enabled_integrations' => $settings->where('is_enabled', true)->count(),
                'total_submissions' => (clone $submissions)->count(),
                'accepted_submissions' => (clone $submissions)->where('status', 'accepted')->count(),
                'verified_submissions' => (clone $submissions)->where('status', 'verified')->count(),
                'failed_submissions' => (clone $submissions)->where('status', 'failed')->count(),
            ],
            'mode' => 'simulated_integration_ready',
            'notes' => [
                'External integrations use a local simulation layer and never call external networks.',
                'API keys are stored as hashes with only the last 4 characters retained for display.',
                'Set settings.simulate_failure to true to test failed submission and retry flows.',
            ],
        ];
    }

    public function settingsIndex(string $tenantId): array
    {
        $settings = CertificateIntegrationSetting::where('tenant_id', $tenantId)->get()->keyBy('integration_type');
        $items = [];
        foreach (array_keys(CertificateIntegrationSetting::TYPES) as $type) {
            $items[] = $this->settingsPayload($settings->get($type), $type);
        }

        return [
            'integrations' => $items,
            'meta' => $this->meta($tenantId),
        ];
    }

    public function settingsShow(string $tenantId, string $type): array
    {
        $this->assertType($type);
        $setting = CertificateIntegrationSetting::where('tenant_id', $tenantId)
            ->where('integration_type', $type)
            ->first();

        return [
            'integration' => $this->settingsPayload($setting, $type),
            'auth_types' => collect(CertificateIntegrationSetting::AUTH_TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
        ];
    }

    public function settingsUpdate(string $tenantId, string $type, array $data, User $actor): array
    {
        $this->assertType($type);
        $setting = CertificateIntegrationSetting::where('tenant_id', $tenantId)
            ->where('integration_type', $type)
            ->first();
        $oldValues = $setting ? $this->settingsPayload($setting, $type) : null;
        $current = $this->settingValues($setting, $type);
        $updates = [];

        if (array_key_exists('name', $data)) {
            $name = trim((string) ($data['name'] ?? ''));
            $updates['name'] = $name !== '' ? Str::limit($name, 150, '') : (CertificateIntegrationSetting::TYPES[$type] ?? Str::headline($type));
        }
        $enabledInput = array_key_exists('is_enabled', $data) ? $data['is_enabled'] : ($data['enabled'] ?? null);
        $isEnabled = $enabledInput !== null ? filter_var($enabledInput, FILTER_VALIDATE_BOOLEAN) : (bool) $current['is_enabled'];
        if (array_key_exists('is_enabled', $data) || array_key_exists('enabled', $data)) {
            $updates['is_enabled'] = $isEnabled;
        }
        if (array_key_exists('endpoint_url', $data)) {
            $endpoint = trim((string) ($data['endpoint_url'] ?? ''));
            $updates['endpoint_url'] = $endpoint !== '' ? $endpoint : null;
        }
        $effectiveEndpoint = $updates['endpoint_url'] ?? $current['endpoint_url'];
        if (! empty($effectiveEndpoint) && ! filter_var($effectiveEndpoint, FILTER_VALIDATE_URL)) {
            $this->fail('endpoint_url', 'Please provide a valid endpoint URL.');
        }
        if ($isEnabled && trim((string) $effectiveEndpoint) === '') {
            $this->fail('endpoint_url', 'Endpoint URL is required when enabling an integration.');
        }
        if (array_key_exists('auth_type', $data)) {
            $authType = (string) ($data['auth_type'] ?? 'api_key');
            if (! array_key_exists($authType, CertificateIntegrationSetting::AUTH_TYPES)) {
                $this->fail('auth_type', 'Please select a valid authentication type.');
            }
            $updates['auth_type'] = $authType;
        }
        if (array_key_exists('callback_url', $data)) {
            $callback = trim((string) ($data['callback_url'] ?? ''));
            if ($callback !== '' && ! filter_var($callback, FILTER_VALIDATE_URL)) {
                $this->fail('callback_url', 'Please provide a valid callback URL.');
            }
            $updates['callback_url'] = $callback !== '' ? $callback : null;
        }
        if (! empty($data['clear_api_key'])) {
            $updates['api_key_hash'] = null;
            $updates['api_key_last4'] = null;
        }
        $apiKey = trim((string) ($data['api_key'] ?? ''));
        if ($apiKey !== '') {
            if (strlen($apiKey) < 4) {
                $this->fail('api_key', 'API key must be at least 4 characters long.');
            }
            $updates['api_key_hash'] = hash('sha256', $apiKey);
            $updates['api_key_last4'] = substr($apiKey, -4);
        }
        $settings = is_array($current['settings']) ? $current['settings'] : [];
        if (array_key_exists('settings', $data) && is_array($data['settings'])) {
            $incoming = $data['settings'];
            unset($incoming['api_key'], $incoming['api_key_hash'], $incoming['password']);
            $settings = array_merge($settings, $incoming);
        }
        if (array_key_exists('simulate_failure', $data)) {
            $settings['simulate_failure'] = filter_var($data['simulate_failure'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('simulate_failure', $settings)) {
            $settings['simulate_failure'] = filter_var($settings['simulate_failure'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('timeout_seconds', $settings)) {
            $settings['timeout_seconds'] = max(1, min(120, (int) $settings['timeout_seconds']));
        }
        $updates['settings'] = $settings;
        if (array_key_exists('notes', $data)) {
            $notes = trim((string) ($data['notes'] ?? ''));
            $metadata = is_array($current['metadata']) ? $current['metadata'] : [];
            $metadata['notes'] = $notes !== '' ? $notes : null;
            $updates['metadata'] = $metadata;
        }
        $updates['updated_by'] = $actor->id;

        if ($setting) {
            $setting->update($updates);
        } else {
            $setting = CertificateIntegrationSetting::create($updates + [
                'tenant_id' => $tenantId,
                'integration_type' => $type,
                'created_by' => $actor->id,
            ]);
        }
        $setting->refresh();
        $newPayload = $this->settingsPayload($setting, $type);
        $oldSafe = is_array($oldValues) ? array_intersect_key($oldValues, array_flip([
            'name', 'is_enabled', 'endpoint_url', 'auth_type', 'api_key_last4', 'callback_url', 'settings',
        ])) : null;
        $newSafe = array_intersect_key($newPayload, array_flip([
            'name', 'is_enabled', 'endpoint_url', 'auth_type', 'api_key_last4', 'callback_url', 'settings',
        ]));
        $newSafe['api_key_configured'] = $newPayload['api_key_configured'];
        $reason = trim((string) ($data['reason'] ?? $data['notes'] ?? 'External integration settings updated.'));
        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'certificate_integration_settings_updated',
            'certificate_integration',
            $setting->id,
            $oldSafe,
            $newSafe + [
                'integration_type' => $type,
                'target_system' => $setting->name,
                'reason' => $reason !== '' ? $reason : 'External integration settings updated.',
            ]
        );

        return $this->settingsShow($tenantId, $type);
    }

    protected function assertType(string $type): void
    {
        if (! array_key_exists($type, CertificateIntegrationSetting::TYPES)) {
            $this->fail('integration_type', 'Please select a valid external integration type.');
        }
    }

    protected function requireSetting(string $tenantId, string $type): CertificateIntegrationSetting
    {
        $setting = CertificateIntegrationSetting::where('tenant_id', $tenantId)
            ->where('integration_type', $type)
            ->first();
        if (! $setting || ! $setting->is_enabled) {
            $label = CertificateIntegrationSetting::TYPES[$type] ?? Str::headline($type);
            $this->fail('integration_type', $label.' integration is not enabled for this school.');
        }

        return $setting;
    }

    protected function findIssuanceByNumber(string $tenantId, string $number): CertificateIssuance
    {
        $number = trim($number);
        if ($number === '') {
            $this->fail('certificate_number', 'Certificate number is required.');
        }
        $issuance = CertificateIssuance::where('tenant_id', $tenantId)
            ->where('certificate_number', $number)
            ->first();
        if (! $issuance) {
            $this->fail('certificate_number', 'Certificate not found in this school.');
        }
        $issuance->loadMissing(['certificateType:id,name,code']);

        return $issuance;
    }

    // ===== Submissions & Verification =====

    protected function uniqueReference(string $tenantId): string
    {
        do {
            $reference = 'INT-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));
        } while (CertificateIntegrationSubmission::where('tenant_id', $tenantId)
            ->where('reference_number', $reference)
            ->exists());

        return $reference;
    }

    public function findSubmission(string $tenantId, string $id): CertificateIntegrationSubmission
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $submission = CertificateIntegrationSubmission::where('tenant_id', $tenantId)->find($id);
        if (! $submission) {
            abort(404);
        }

        return $submission;
    }

    public function submissionPayload(CertificateIntegrationSubmission $submission, bool $withPayloads = true): array
    {
        $submission->loadMissing(['issuance.certificateType:id,name,code']);
        $data = [
            'id' => $submission->id,
            'tenant_id' => $submission->tenant_id,
            'integration_setting_id' => $submission->integration_setting_id,
            'integration_type' => $submission->integration_type,
            'integration_type_label' => CertificateIntegrationSetting::TYPES[$submission->integration_type] ?? Str::headline((string) $submission->integration_type),
            'target_system' => $submission->target_system,
            'certificate_issuance_id' => $submission->certificate_issuance_id,
            'certificate_number' => $submission->certificate_number,
            'status' => $submission->status,
            'status_label' => CertificateIntegrationSubmission::STATUSES[$submission->status] ?? $submission->status,
            'reference_number' => $submission->reference_number,
            'external_reference' => $submission->external_reference,
            'endpoint_url' => $submission->endpoint_url,
            'error_message' => $submission->error_message,
            'retry_count' => (int) $submission->retry_count,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'last_attempted_at' => $submission->last_attempted_at?->toIso8601String(),
            'submitted_by' => $submission->submitted_by,
            'submitted_by_name' => $submission->submitted_by_name,
            'metadata' => $submission->metadata ?? [],
            'created_at' => $submission->created_at?->toIso8601String(),
            'updated_at' => $submission->updated_at?->toIso8601String(),
        ];
        if ($withPayloads) {
            $data['request_payload'] = $submission->request_payload ?? [];
            $data['response_payload'] = $submission->response_payload ?? [];
        }
        if ($submission->relationLoaded('issuance') && $submission->issuance) {
            $data['certificate'] = [
                'id' => $submission->issuance->id,
                'certificate_number' => $submission->issuance->certificate_number,
                'certificate_type' => $submission->issuance->certificateType ? [
                    'id' => $submission->issuance->certificateType->id,
                    'name' => $submission->issuance->certificateType->name,
                    'code' => $submission->issuance->certificateType->code,
                ] : null,
                'recipient_type' => $submission->issuance->recipient_type,
                'recipient_name' => $submission->issuance->recipient_name,
                'issue_date' => $submission->issuance->issue_date?->format('Y-m-d'),
                'status' => $submission->issuance->status,
            ];
        }

        return $data;
    }

    public function submissionsIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateIntegrationSubmission::where('tenant_id', $tenantId);
        if (! empty($filters['integration_type'])) {
            $query->where('integration_type', (string) $filters['integration_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['certificate_issuance_id']) && Str::isUuid((string) $filters['certificate_issuance_id'])) {
            $query->where('certificate_issuance_id', (string) $filters['certificate_issuance_id']);
        }
        if (! empty($filters['certificate_number'])) {
            $query->where('certificate_number', 'ilike', '%'.trim((string) $filters['certificate_number']).'%');
        }
        if (! empty($filters['date_from'])) {
            $query->where('submitted_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('submitted_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $pattern = '%'.$search.'%';
            $query->where(function ($where) use ($pattern) {
                $where->where('reference_number', 'ilike', $pattern)
                    ->orWhere('external_reference', 'ilike', $pattern)
                    ->orWhere('certificate_number', 'ilike', $pattern)
                    ->orWhere('target_system', 'ilike', $pattern)
                    ->orWhere('integration_type', 'ilike', $pattern);
            });
        }

        $paginator = $query->with('issuance.certificateType:id,name,code')
            ->orderByDesc('submitted_at')
            ->orderByDesc('created_at')
            ->paginate($perPage);
        $paginator->getCollection()->transform(fn (CertificateIntegrationSubmission $submission) => $this->submissionPayload($submission, false));

        return $paginator;
    }

    public function submissionShow(string $tenantId, string $id): array
    {
        $submission = $this->findSubmission($tenantId, $id);
        $submission->load(['issuance.certificateType:id,name,code']);

        return $this->submissionPayload($submission, true);
    }

    protected function assertSubmittable(string $type, CertificateIssuance $issuance): void
    {
        if ($issuance->status !== 'issued') {
            $this->fail('certificate_issuance_id', 'Only active issued certificates can be submitted to external systems.');
        }
        if ($type === 'hr_system' && $issuance->recipient_type !== 'staff') {
            $this->fail('certificate_issuance_id', 'HR system integration only accepts staff certificates.');
        }
    }

    protected function buildRequestPayload(
        string $type,
        CertificateIntegrationSetting $setting,
        CertificateIssuance $issuance,
        string $reference,
        User $actor,
        array $extra = []
    ): array {
        $issuance->loadMissing(['certificateType:id,name,code']);
        $school = $this->certificateSchoolInfo($issuance->tenant_id);
        $authority = is_array($issuance->authority_snapshot) ? $issuance->authority_snapshot : [];

        return [
            'reference_number' => $reference,
            'integration_type' => $type,
            'target_system' => $setting->name ?: (CertificateIntegrationSetting::TYPES[$type] ?? Str::headline($type)),
            'certificate' => [
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'certificate_type' => $issuance->certificateType ? [
                    'id' => $issuance->certificateType->id,
                    'name' => $issuance->certificateType->name,
                    'code' => $issuance->certificateType->code,
                ] : null,
                'recipient_type' => $issuance->recipient_type,
                'recipient_name' => $issuance->recipient_name,
                'recipient_code' => $issuance->recipient_code,
                'recipient_class' => $issuance->recipient_class,
                'recipient_section' => $issuance->recipient_section,
                'recipient_department' => $issuance->recipient_department,
                'recipient_designation' => $issuance->recipient_designation,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'expiry_date' => $issuance->expiry_date?->format('Y-m-d'),
                'status' => $issuance->status,
                'issued_by_name' => $issuance->issued_by_name,
                'authority_name' => $authority['authority_name'] ?? ($authority['principal_name'] ?? null),
                'verify_url' => $issuance->verify_url ?: $this->certificateVerifyUrl((string) $issuance->certificate_number),
                'tamper_hash' => $issuance->tamper_hash,
            ],
            'institution' => [
                'name' => $school['name'] ?? null,
                'name_en' => $school['name_en'] ?? null,
                'eiin_number' => $school['eiin_number'] ?? null,
                'address' => $school['address'] ?? null,
                'website' => $school['website'] ?? null,
            ],
            'callback_url' => $setting->callback_url,
            'submitted_at' => now()->toIso8601String(),
            'submitted_by' => $this->certificateDisplayName($actor),
            'notes' => trim((string) ($extra['notes'] ?? '')) ?: null,
            'simulated' => true,
            'integration_ready' => true,
        ];
    }

    protected function simulationOutcome(
        CertificateIntegrationSetting $setting,
        string $type,
        CertificateIssuance $issuance,
        string $reference
    ): array {
        $settings = is_array($setting->settings) ? $setting->settings : [];
        $simulateFailure = filter_var($settings['simulate_failure'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $target = $setting->name ?: (CertificateIntegrationSetting::TYPES[$type] ?? Str::headline($type));
        $nowIso = now()->toIso8601String();
        if ($simulateFailure) {
            $message = 'External system rejected the submission (simulated failure).';

            return [
                'status' => 'failed',
                'external_reference' => null,
                'error_message' => $message,
                'response_payload' => [
                    'success' => false,
                    'status' => 'failed',
                    'reference_number' => $reference,
                    'target_system' => $target,
                    'error' => ['code' => 'SIMULATED_FAILURE', 'message' => $message],
                    'attempted_at' => $nowIso,
                    'simulated' => true,
                    'integration_ready' => true,
                ],
            ];
        }
        $externalReference = $this->typePrefix($type).'-'.strtoupper(Str::random(10));
        $message = 'Certificate accepted by '.$target.'.';

        return [
            'status' => 'accepted',
            'external_reference' => $externalReference,
            'error_message' => null,
            'response_payload' => [
                'success' => true,
                'status' => 'accepted',
                'reference_number' => $reference,
                'external_reference' => $externalReference,
                'target_system' => $target,
                'integration_type' => $type,
                'certificate_number' => $issuance->certificate_number,
                'accepted_at' => $nowIso,
                'estimated_processing' => 'Instant (simulated)',
                'message' => $message,
                'simulated' => true,
                'integration_ready' => true,
            ],
        ];
    }

    public function submit(string $tenantId, array $data, User $actor): array
    {
        $type = (string) ($data['integration_type'] ?? '');
        $this->assertType($type);
        $setting = $this->requireSetting($tenantId, $type);
        $issuance = $this->findCertificateIssuance($tenantId, (string) ($data['certificate_issuance_id'] ?? ''));
        $issuance->loadMissing(['certificateType:id,name,code']);
        $this->assertSubmittable($type, $issuance);

        $reference = $this->uniqueReference($tenantId);
        $now = now();
        $notes = trim((string) ($data['notes'] ?? ''));
        $requestPayload = $this->buildRequestPayload($type, $setting, $issuance, $reference, $actor, ['notes' => $notes]);
        $outcome = $this->simulationOutcome($setting, $type, $issuance, $reference);
        $target = $setting->name ?: (CertificateIntegrationSetting::TYPES[$type] ?? Str::headline($type));
        $submission = CertificateIntegrationSubmission::create([
            'tenant_id' => $tenantId,
            'integration_setting_id' => $setting->id,
            'integration_type' => $type,
            'target_system' => $target,
            'certificate_issuance_id' => $issuance->id,
            'certificate_number' => $issuance->certificate_number,
            'status' => $outcome['status'],
            'reference_number' => $reference,
            'external_reference' => $outcome['external_reference'],
            'endpoint_url' => $setting->endpoint_url,
            'request_payload' => $requestPayload,
            'response_payload' => $outcome['response_payload'],
            'error_message' => $outcome['error_message'],
            'retry_count' => 0,
            'submitted_at' => $now,
            'last_attempted_at' => $now,
            'submitted_by' => $actor->id,
            'submitted_by_name' => $this->certificateDisplayName($actor),
            'metadata' => [
                'mode' => 'simulated_integration_ready',
                'auth_type' => $setting->auth_type,
                'api_key_last4' => $setting->api_key_last4,
                'notes' => $notes !== '' ? $notes : null,
            ],
        ]);
        $submission->refresh()->load('issuance.certificateType:id,name,code');

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'certificate_integration_submitted',
            'certificate_integration',
            $submission->id,
            null,
            [
                'integration_type' => $type,
                'target_system' => $target,
                'reference_number' => $reference,
                'external_reference' => $submission->external_reference,
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'status' => $submission->status,
                'error_message' => $submission->error_message,
                'reason' => $notes !== '' ? $notes : 'Certificate submitted to '.$target.'.',
            ]
        );

        return $this->submissionPayload($submission, true);
    }

    public function retry(string $tenantId, string $id, array $data, User $actor): array
    {
        $submission = $this->findSubmission($tenantId, $id);
        if ($submission->status !== 'failed') {
            $this->fail('status', 'Only failed submissions can be retried.');
        }
        $type = (string) $submission->integration_type;
        $this->assertType($type);
        $setting = $this->requireSetting($tenantId, $type);
        $issuance = $submission->certificate_issuance_id
            ? CertificateIssuance::where('tenant_id', $tenantId)->find($submission->certificate_issuance_id)
            : null;
        if (! $issuance) {
            $this->fail('certificate_issuance_id', 'The certificate record for this submission no longer exists.');
        }
        $issuance->loadMissing(['certificateType:id,name,code']);
        $this->assertSubmittable($type, $issuance);

        $reference = (string) ($submission->reference_number ?: $this->uniqueReference($tenantId));
        $now = now();
        $notes = trim((string) ($data['notes'] ?? ($submission->metadata['notes'] ?? '')));
        $requestPayload = $this->buildRequestPayload($type, $setting, $issuance, $reference, $actor, ['notes' => $notes]);
        $outcome = $this->simulationOutcome($setting, $type, $issuance, $reference);
        $previousStatus = $submission->status;
        $previousRetryCount = (int) $submission->retry_count;
        $metadata = is_array($submission->metadata) ? $submission->metadata : [];
        $metadata['last_retried_at'] = $now->toIso8601String();
        $metadata['last_retried_by'] = $actor->id;
        $metadata['notes'] = $notes !== '' ? $notes : null;
        $submission->update([
            'integration_setting_id' => $setting->id,
            'target_system' => $setting->name ?: (CertificateIntegrationSetting::TYPES[$type] ?? Str::headline($type)),
            'certificate_issuance_id' => $issuance->id,
            'certificate_number' => $issuance->certificate_number,
            'status' => $outcome['status'],
            'reference_number' => $reference,
            'external_reference' => $outcome['external_reference'],
            'endpoint_url' => $setting->endpoint_url,
            'request_payload' => $requestPayload,
            'response_payload' => $outcome['response_payload'],
            'error_message' => $outcome['error_message'],
            'retry_count' => $previousRetryCount + 1,
            'submitted_at' => $submission->submitted_at ?: $now,
            'last_attempted_at' => $now,
            'metadata' => $metadata,
        ]);
        $submission->refresh()->load('issuance.certificateType:id,name,code');

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'certificate_integration_retried',
            'certificate_integration',
            $submission->id,
            ['status' => $previousStatus, 'retry_count' => $previousRetryCount],
            [
                'integration_type' => $type,
                'target_system' => $submission->target_system,
                'reference_number' => $reference,
                'external_reference' => $submission->external_reference,
                'certificate_number' => $issuance->certificate_number,
                'retry_count' => (int) $submission->retry_count,
                'status' => $submission->status,
                'error_message' => $submission->error_message,
                'reason' => trim((string) ($data['notes'] ?? 'Failed submission retried.')),
            ]
        );

        return $this->submissionPayload($submission, true);
    }

    public function professionalBodyVerify(string $tenantId, array $data, User $actor): array
    {
        $this->assertType('professional_body');
        $setting = $this->requireSetting($tenantId, 'professional_body');
        $issuance = $this->findIssuanceByNumber($tenantId, (string) ($data['certificate_number'] ?? ''));
        $statusInfo = $this->analyticsVerificationStatus($issuance);
        $verified = $issuance->status === 'issued' && $statusInfo['code'] === 'verified';
        $reference = $this->uniqueReference($tenantId);
        $now = now();
        $target = $setting->name ?: CertificateIntegrationSetting::TYPES['professional_body'];
        $bodyName = trim((string) ($data['body_name'] ?? ($data['requested_by'] ?? '')));
        $requestPayload = [
            'reference_number' => $reference,
            'integration_type' => 'professional_body',
            'target_system' => $target,
            'action' => 'verify_certificate',
            'certificate_number' => $issuance->certificate_number,
            'requested_by' => $bodyName !== '' ? $bodyName : 'Professional Certification Body',
            'requested_at' => $now->toIso8601String(),
            'simulated' => true,
        ];
        $responsePayload = [
            'success' => $verified,
            'status' => $verified ? 'verified' : 'failed',
            'reference_number' => $reference,
            'certificate_number' => $issuance->certificate_number,
            'verified' => $verified,
            'verification_result' => $statusInfo,
            'holder_name' => $issuance->recipient_name,
            'certificate_type' => $issuance->certificateType?->name,
            'issue_date' => $issuance->issue_date?->format('Y-m-d'),
            'expiry_date' => $issuance->expiry_date?->format('Y-m-d'),
            'verify_url' => $issuance->verify_url ?: $this->certificateVerifyUrl((string) $issuance->certificate_number),
            'verified_at' => $now->toIso8601String(),
            'message' => $verified ? 'Certificate verified successfully.' : 'Certificate is '.$statusInfo['label'].'.',
            'simulated' => true,
            'integration_ready' => true,
        ];
        $externalReference = $verified ? 'PBV-'.strtoupper(Str::random(10)) : null;
        $errorMessage = $verified ? null : 'Certificate is '.$statusInfo['label'].'.';
        $submission = CertificateIntegrationSubmission::create([
            'tenant_id' => $tenantId,
            'integration_setting_id' => $setting->id,
            'integration_type' => 'professional_body',
            'target_system' => $target,
            'certificate_issuance_id' => $issuance->id,
            'certificate_number' => $issuance->certificate_number,
            'status' => $verified ? 'verified' : 'failed',
            'reference_number' => $reference,
            'external_reference' => $externalReference,
            'endpoint_url' => $setting->endpoint_url,
            'request_payload' => $requestPayload,
            'response_payload' => $responsePayload,
            'error_message' => $errorMessage,
            'retry_count' => 0,
            'submitted_at' => $now,
            'last_attempted_at' => $now,
            'submitted_by' => $actor->id,
            'submitted_by_name' => $this->certificateDisplayName($actor),
            'metadata' => [
                'mode' => 'simulated_integration_ready',
                'body_name' => $bodyName !== '' ? $bodyName : null,
                'verification_verified' => $verified,
            ],
        ]);
        $submission->refresh()->load('issuance.certificateType:id,name,code');

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'certificate_integration_verified',
            'certificate_integration',
            $submission->id,
            null,
            [
                'integration_type' => 'professional_body',
                'target_system' => $target,
                'reference_number' => $reference,
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'status' => $submission->status,
                'verified' => $verified,
                'reason' => $verified ? 'Certificate verified for professional certification body.' : 'Professional body verification failed: certificate is '.$statusInfo['label'].'.',
            ]
        );

        return [
            'submission' => $this->submissionPayload($submission, true),
            'verification' => [
                'verified' => $verified,
                'certificate_number' => $issuance->certificate_number,
                'certificate_status' => $statusInfo,
                'message' => $verified ? 'Certificate verified successfully.' : 'Certificate is '.$statusInfo['label'].'.',
            ],
        ];
    }

    public function validateHrCertificate(string $tenantId, array $data, User $actor): array
    {
        $this->assertType('hr_system');
        $setting = $this->requireSetting($tenantId, 'hr_system');
        $issuance = $this->findIssuanceByNumber($tenantId, (string) ($data['certificate_number'] ?? ''));
        if ($issuance->recipient_type !== 'staff') {
            $this->fail('certificate_number', 'HR system integration only validates staff certificates.');
        }
        $statusInfo = $this->analyticsVerificationStatus($issuance);
        $valid = $issuance->status === 'issued' && $statusInfo['code'] === 'verified';
        $school = $this->certificateSchoolInfo($tenantId);
        $result = [
            'valid' => $valid,
            'certificate_number' => $issuance->certificate_number,
            'certificate_status' => $statusInfo,
            'staff' => [
                'staff_id' => $issuance->recipient_id,
                'employee_id' => $issuance->recipient_code ?: ($issuance->recipient_snapshot['employee_id'] ?? null),
                'name' => $issuance->recipient_name,
                'name_en' => $issuance->recipient_name_en,
                'name_bn' => $issuance->recipient_name_bn,
                'designation' => $issuance->recipient_designation,
                'department' => $issuance->recipient_department,
                'email' => $issuance->recipient_email,
            ],
            'certificate' => [
                'certificate_type_id' => $issuance->certificate_type_id,
                'certificate_type' => $issuance->certificateType?->name,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'expiry_date' => $issuance->expiry_date?->format('Y-m-d'),
                'status' => $issuance->status,
                'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
                'issued_by_name' => $issuance->issued_by_name,
                'verify_url' => $issuance->verify_url ?: $this->certificateVerifyUrl((string) $issuance->certificate_number),
            ],
            'institution' => [
                'name' => $school['name'] ?? null,
                'eiin_number' => $school['eiin_number'] ?? null,
            ],
            'target_system' => $setting->name ?: CertificateIntegrationSetting::TYPES['hr_system'],
            'checked_at' => now()->toIso8601String(),
            'message' => $valid ? 'Staff certificate is valid.' : 'Staff certificate is '.$statusInfo['label'].'.',
            'simulated' => true,
            'integration_ready' => true,
        ];

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'certificate_integration_verified',
            'certificate_integration',
            $issuance->id,
            null,
            [
                'integration_type' => 'hr_system',
                'target_system' => $setting->name ?: CertificateIntegrationSetting::TYPES['hr_system'],
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'employee_id' => $result['staff']['employee_id'],
                'status' => $valid ? 'verified' : 'failed',
                'verified' => $valid,
                'reason' => $valid ? 'Staff certificate validated for HR system.' : 'HR validation failed: certificate is '.$statusInfo['label'].'.',
            ]
        );

        return $result;
    }
}
