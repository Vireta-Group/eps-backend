<?php

namespace App\Services\Certificate;

use App\Models\CertificateBlockchainRecord;
use App\Models\CertificateBlockchainSetting;
use App\Models\CertificateIssuance;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateAnalyticsHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class CertificateBlockchainService
{
    use CertificateAnalyticsHelpers;

    protected function settingsDefaults(): array
    {
        return [
            'enabled' => false,
            'premium_enabled' => false,
            'auto_anchor' => false,
            'network' => 'ethereum',
            'provider' => 'simulated',
            'chain_id' => null,
            'contract_address' => null,
            'rpc_endpoint' => null,
            'explorer_base_url' => null,
            'hash_algorithm' => 'sha256',
        ];
    }

    protected function settingsValues(?CertificateBlockchainSetting $setting): array
    {
        $values = $setting
            ? array_merge($this->settingsDefaults(), $setting->only(array_keys($this->settingsDefaults())))
            : $this->settingsDefaults();
        foreach (['enabled', 'premium_enabled', 'auto_anchor'] as $flag) {
            $values[$flag] = (bool) ($values[$flag] ?? false);
        }
        $values['network'] = $values['network'] ?: 'ethereum';
        $values['provider'] = $values['provider'] ?: 'simulated';
        $values['hash_algorithm'] = $values['hash_algorithm'] ?: 'sha256';

        return $values;
    }

    public function meta(string $tenantId): array
    {
        $settings = CertificateBlockchainSetting::where('tenant_id', $tenantId)->first();
        $records = CertificateBlockchainRecord::where('tenant_id', $tenantId);

        return [
            'feature' => 'Blockchain Certificate Verification',
            'premium_feature' => true,
            'mode' => 'simulated_integration_ready',
            'enabled' => (bool) ($settings?->enabled),
            'premium_enabled' => (bool) ($settings?->premium_enabled),
            'auto_anchor' => (bool) ($settings?->auto_anchor),
            'options' => [
                'networks' => collect(CertificateBlockchainSetting::NETWORKS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
                'providers' => collect(CertificateBlockchainSetting::PROVIDERS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
                'hash_algorithms' => collect(CertificateBlockchainSetting::HASH_ALGORITHMS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
                'statuses' => collect(CertificateBlockchainRecord::STATUSES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            ],
            'stats' => [
                'total_records' => (clone $records)->count(),
                'confirmed_records' => (clone $records)->where('status', 'confirmed')->count(),
                'pending_records' => (clone $records)->where('status', 'pending')->count(),
                'failed_records' => (clone $records)->where('status', 'failed')->count(),
                'anchored_certificates' => (clone $records)->distinct('certificate_issuance_id')->count('certificate_issuance_id'),
            ],
            'notes' => [
                'Certificate hashes are stored on a simulated, integration-ready ledger without making external network calls.',
                'Anchored proof records can be verified through the public blockchain verification endpoint.',
                'Blockchain verification is an optional premium feature.',
            ],
        ];
    }

    public function settingsShow(string $tenantId): array
    {
        $setting = CertificateBlockchainSetting::where('tenant_id', $tenantId)->first();

        return $this->settingsPayload($tenantId, $setting);
    }

    protected function settingsPayload(string $tenantId, ?CertificateBlockchainSetting $setting): array
    {
        $meta = $this->meta($tenantId);
        $values = $this->settingsValues($setting);
        $values['network_label'] = CertificateBlockchainSetting::NETWORKS[$values['network']] ?? $values['network'];
        $values['provider_label'] = CertificateBlockchainSetting::PROVIDERS[$values['provider']] ?? $values['provider'];
        $values['hash_algorithm_label'] = CertificateBlockchainSetting::HASH_ALGORITHMS[$values['hash_algorithm']] ?? $values['hash_algorithm'];
        $values['updated_at'] = $setting?->updated_at?->toIso8601String();
        $values['updated_by'] = $setting?->updated_by;

        return [
            'tenant_id' => $tenantId,
            'settings' => $values,
            'options' => $meta['options'],
            'stats' => $meta['stats'],
            'premium_required' => true,
            'mode' => 'simulated_integration_ready',
            'notes' => $meta['notes'],
        ];
    }

    public function settingsUpdate(string $tenantId, array $data, User $actor): array
    {
        $setting = CertificateBlockchainSetting::where('tenant_id', $tenantId)->first();
        $oldValues = $setting ? $setting->only(array_keys($this->settingsDefaults())) : null;
        $values = $this->settingsValues($setting);

        foreach (['enabled', 'premium_enabled', 'auto_anchor'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $values[$flag] = (bool) $data[$flag];
            }
        }
        if (array_key_exists('network', $data) && $data['network'] !== null) {
            $network = (string) $data['network'];
            if (! array_key_exists($network, CertificateBlockchainSetting::NETWORKS)) {
                $this->fail('network', 'Please select a valid blockchain network.');
            }
            $values['network'] = $network;
        }
        if (array_key_exists('provider', $data) && $data['provider'] !== null) {
            $provider = (string) $data['provider'];
            if (! array_key_exists($provider, CertificateBlockchainSetting::PROVIDERS)) {
                $this->fail('provider', 'Please select a valid blockchain provider.');
            }
            $values['provider'] = $provider;
        }
        if (array_key_exists('hash_algorithm', $data) && $data['hash_algorithm'] !== null) {
            $algorithm = (string) $data['hash_algorithm'];
            if (! array_key_exists($algorithm, CertificateBlockchainSetting::HASH_ALGORITHMS)) {
                $this->fail('hash_algorithm', 'Please select a valid hash algorithm.');
            }
            $values['hash_algorithm'] = $algorithm;
        }
        foreach (['chain_id', 'contract_address', 'rpc_endpoint', 'explorer_base_url'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = trim((string) ($data[$field] ?? ''));
                $values[$field] = $value !== '' ? $value : null;
            }
        }
        foreach (['rpc_endpoint', 'explorer_base_url'] as $urlField) {
            if (! empty($values[$urlField]) && ! filter_var($values[$urlField], FILTER_VALIDATE_URL)) {
                $this->fail($urlField, 'Please provide a valid URL for '.Str::headline($urlField).'.');
            }
        }
        if ($values['enabled'] && ! $values['premium_enabled']) {
            $this->fail('enabled', 'Blockchain verification is an optional premium feature. Enable premium access before enabling blockchain verification.');
        }
        if ($values['auto_anchor'] && (! $values['enabled'] || ! $values['premium_enabled'])) {
            $this->fail('auto_anchor', 'Auto-anchoring requires blockchain verification and premium access to be enabled.');
        }

        $metadata = is_array($setting?->metadata) ? $setting->metadata : [];
        $metadata['mode'] = 'simulated_integration_ready';
        $metadata['integration_ready'] = true;
        $metadata['last_configured_at'] = now()->toIso8601String();
        $metadata['last_configured_by'] = $actor->id;
        if (array_key_exists('notes', $data) && trim((string) ($data['notes'] ?? '')) !== '') {
            $metadata['notes'] = trim((string) $data['notes']);
        }

        $payload = $values + [
            'metadata' => $metadata,
            'updated_by' => $actor->id,
        ];
        if ($setting) {
            $setting->update($payload);
        } else {
            $setting = CertificateBlockchainSetting::create($payload + ['tenant_id' => $tenantId]);
        }
        $setting->refresh();

        $reason = trim((string) ($data['reason'] ?? $data['notes'] ?? 'Blockchain verification settings updated.'));
        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'blockchain_settings_updated',
            'certificate_settings',
            $setting->id,
            $oldValues,
            [
                'enabled' => (bool) $setting->enabled,
                'premium_enabled' => (bool) $setting->premium_enabled,
                'auto_anchor' => (bool) $setting->auto_anchor,
                'network' => $setting->network,
                'provider' => $setting->provider,
                'hash_algorithm' => $setting->hash_algorithm,
                'chain_id' => $setting->chain_id,
                'contract_address' => $setting->contract_address,
                'reason' => $reason !== '' ? $reason : 'Blockchain verification settings updated.',
            ]
        );

        return $this->settingsPayload($tenantId, $setting);
    }

    protected function explorerUrl(?CertificateBlockchainRecord $record): ?string
    {
        if (! $record) {
            return null;
        }
        $base = trim((string) ($record->metadata['explorer_base_url'] ?? ''));
        if ($base === '') {
            $setting = CertificateBlockchainSetting::where('tenant_id', $record->tenant_id)->first();
            $base = trim((string) ($setting?->explorer_base_url ?? ''));
        }
        if ($base === '') {
            return null;
        }

        return rtrim($base, '/').'/tx/'.rawurlencode((string) $record->transaction_hash);
    }

    protected function uniqueTransactionHash(string $seed): string
    {
        $attempt = 0;
        do {
            $hash = '0x'.hash('sha256', $seed.'|'.$attempt.'|'.Str::random(24));
            $exists = CertificateBlockchainRecord::where('transaction_hash', $hash)->exists();
            $attempt++;
        } while ($exists);

        return $hash;
    }

    public function anchorCertificate(string $tenantId, string $issuanceId, array $data, ?User $actor = null): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $issuanceId);
        if (! in_array($issuance->status, ['issued', 'revoked'], true)) {
            $this->fail('status', 'Only issued or revoked certificates can be anchored on the blockchain.');
        }
        $setting = CertificateBlockchainSetting::where('tenant_id', $tenantId)->first();
        if (! $setting || ! $setting->enabled || ! $setting->premium_enabled) {
            $this->fail('enabled', 'Blockchain verification is not enabled. Enable this optional premium feature in blockchain settings first.');
        }
        $network = (string) ($setting->network ?: 'ethereum');
        $provider = (string) ($setting->provider ?: 'simulated');
        $algorithm = (string) ($setting->hash_algorithm ?: 'sha256');
        $certificateHash = $this->analyticsCertificateHash($issuance, $algorithm);

        $existing = CertificateBlockchainRecord::where('tenant_id', $tenantId)
            ->where('certificate_issuance_id', $issuance->id)
            ->where('network', $network)
            ->first();
        if ($existing) {
            if (hash_equals((string) $existing->certificate_hash, $certificateHash)) {
                return [
                    'record' => $this->recordPayload($existing, true),
                    'verification' => $this->verificationResult($existing),
                    'already_anchored' => true,
                ];
            }
            $this->fail('certificate_hash', 'The certificate data has changed after blockchain anchoring. The original anchored record has been preserved for tamper evidence.');
        }

        $now = now();
        $transactionHash = $this->uniqueTransactionHash($tenantId.'|'.$issuance->id.'|'.$certificateHash.'|'.$network);
        $blockNumber = (int) floor($now->timestamp / 12) + (crc32($transactionHash) % 100000);
        $blockTimestamp = $now->copy()->subSeconds(random_int(2, 30));
        $confirmations = max(1, min(64, (int) $blockTimestamp->diffInSeconds($now, true)));
        $verificationUrl = url('/api/v1/certificates/blockchain/verify/'.rawurlencode((string) $issuance->certificate_number));
        $sibling = hash('sha256', $transactionHash.'|'.$certificateHash);
        $root = hash('sha256', $certificateHash.'|'.$sibling);
        $signature = '0x'.hash_hmac('sha256', $certificateHash.'|'.$transactionHash.'|'.$blockNumber, (string) (config('app.key') ?: 'certificate-blockchain-proof'));
        $proof = [
            'type' => 'certificate_hash_anchor',
            'version' => 1,
            'certificate_number' => $issuance->certificate_number,
            'certificate_hash' => $certificateHash,
            'algorithm' => $algorithm,
            'network' => $network,
            'provider' => $provider,
            'chain_id' => $setting->chain_id,
            'contract_address' => $setting->contract_address,
            'transaction_hash' => $transactionHash,
            'block_number' => $blockNumber,
            'block_timestamp' => $blockTimestamp->toIso8601String(),
            'confirmations' => $confirmations,
            'merkle_proof' => [
                'leaf' => $certificateHash,
                'siblings' => [$sibling],
                'root' => $root,
            ],
            'signature' => $signature,
            'verification_url' => $verificationUrl,
            'simulated' => true,
            'integration_ready' => true,
            'immutable' => true,
        ];
        $school = $this->certificateSchoolInfo($tenantId);
        $metadata = [
            'mode' => 'simulated_integration_ready',
            'explorer_base_url' => $setting->explorer_base_url,
            'issuance_snapshot' => [
                'certificate_type_id' => $issuance->certificate_type_id,
                'certificate_type_name' => $issuance->certificateType?->name,
                'recipient_type' => $issuance->recipient_type,
                'recipient_name' => $issuance->recipient_name,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'status' => $issuance->status,
                'school_name' => $school['name'] ?? null,
                'tamper_hash' => $issuance->tamper_hash,
            ],
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
        ];

        $record = CertificateBlockchainRecord::create([
            'tenant_id' => $tenantId,
            'certificate_issuance_id' => $issuance->id,
            'certificate_number' => $issuance->certificate_number,
            'certificate_hash' => $certificateHash,
            'hash_algorithm' => $algorithm,
            'network' => $network,
            'provider' => $provider,
            'chain_id' => $setting->chain_id,
            'contract_address' => $setting->contract_address,
            'transaction_hash' => $transactionHash,
            'block_number' => $blockNumber,
            'block_timestamp' => $blockTimestamp,
            'confirmations' => $confirmations,
            'status' => 'confirmed',
            'verification_url' => $verificationUrl,
            'proof' => $proof,
            'metadata' => $metadata,
            'anchored_at' => $now,
            'anchored_by' => $actor?->id,
        ]);
        $record->refresh();
        $record->loadMissing(['anchorer:id,name_en,name_bn,email']);

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'blockchain_anchored',
            'certificate_blockchain',
            $record->id,
            null,
            [
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'certificate_hash' => $certificateHash,
                'hash_algorithm' => $algorithm,
                'network' => $network,
                'provider' => $provider,
                'transaction_hash' => $transactionHash,
                'block_number' => $blockNumber,
                'status' => 'confirmed',
                'verification_url' => $verificationUrl,
                'reason' => trim((string) ($data['reason'] ?? $data['notes'] ?? 'Certificate hash anchored on blockchain.')) ?: 'Certificate hash anchored on blockchain.',
            ]
        );

        return [
            'record' => $this->recordPayload($record, true),
            'verification' => $this->verificationResult($record),
            'already_anchored' => false,
        ];
    }

    public function autoAnchor(string $tenantId, string $issuanceId, ?User $actor = null): ?array
    {
        $setting = CertificateBlockchainSetting::where('tenant_id', $tenantId)->first();
        if (! $setting || ! $setting->enabled || ! $setting->premium_enabled || ! $setting->auto_anchor) {
            return null;
        }
        $issuance = CertificateIssuance::where('tenant_id', $tenantId)->find($issuanceId);
        if (! $issuance || ! in_array($issuance->status, ['issued', 'revoked'], true)) {
            return null;
        }

        return $this->anchorCertificate($tenantId, $issuanceId, [
            'reason' => 'Automatically anchored after certificate issuance.',
        ], $actor);
    }

    // ===== Records, Verification & Public Proof =====

    public function findRecord(string $tenantId, string $id): CertificateBlockchainRecord
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $record = CertificateBlockchainRecord::where('tenant_id', $tenantId)->find($id);
        if (! $record) {
            abort(404);
        }

        return $record;
    }

    public function recordPayload(CertificateBlockchainRecord $record, bool $withProof = true): array
    {
        $record->loadMissing(['issuance.certificateType:id,name,code', 'anchorer:id,name_en,name_bn,email']);
        $data = [
            'id' => $record->id,
            'tenant_id' => $record->tenant_id,
            'certificate_issuance_id' => $record->certificate_issuance_id,
            'certificate_number' => $record->certificate_number,
            'certificate_hash' => $record->certificate_hash,
            'hash_algorithm' => $record->hash_algorithm,
            'hash_algorithm_label' => CertificateBlockchainSetting::HASH_ALGORITHMS[$record->hash_algorithm] ?? $record->hash_algorithm,
            'network' => $record->network,
            'network_label' => CertificateBlockchainSetting::NETWORKS[$record->network] ?? $record->network,
            'provider' => $record->provider,
            'provider_label' => CertificateBlockchainSetting::PROVIDERS[$record->provider] ?? $record->provider,
            'chain_id' => $record->chain_id,
            'contract_address' => $record->contract_address,
            'transaction_hash' => $record->transaction_hash,
            'block_number' => $record->block_number !== null ? (int) $record->block_number : null,
            'block_timestamp' => $record->block_timestamp?->toIso8601String(),
            'confirmations' => (int) $record->confirmations,
            'status' => $record->status,
            'status_label' => CertificateBlockchainRecord::STATUSES[$record->status] ?? $record->status,
            'verification_url' => $record->verification_url,
            'explorer_url' => $this->explorerUrl($record),
            'anchored_at' => $record->anchored_at?->toIso8601String(),
            'anchored_by' => $record->anchored_by,
            'anchored_by_name' => $record->anchorer ? $this->certificateDisplayName($record->anchorer) : null,
            'metadata' => $record->metadata ?? [],
            'created_at' => $record->created_at?->toIso8601String(),
            'updated_at' => $record->updated_at?->toIso8601String(),
        ];
        if ($withProof) {
            $data['proof'] = $record->proof ?? [];
        }
        if ($record->relationLoaded('issuance') && $record->issuance) {
            $data['certificate'] = [
                'id' => $record->issuance->id,
                'certificate_number' => $record->issuance->certificate_number,
                'certificate_type' => $record->issuance->certificateType ? [
                    'id' => $record->issuance->certificateType->id,
                    'name' => $record->issuance->certificateType->name,
                    'code' => $record->issuance->certificateType->code,
                ] : null,
                'recipient_type' => $record->issuance->recipient_type,
                'recipient_name' => $record->issuance->recipient_name,
                'issue_date' => $record->issuance->issue_date?->format('Y-m-d'),
                'status' => $record->issuance->status,
            ];
        }

        return $data;
    }

    public function recordsIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateBlockchainRecord::where('tenant_id', $tenantId);
        if (! empty($filters['network'])) {
            $query->where('network', (string) $filters['network']);
        }
        if (! empty($filters['provider'])) {
            $query->where('provider', (string) $filters['provider']);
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
            $query->where('anchored_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('anchored_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $pattern = '%'.$search.'%';
            $query->where(function ($where) use ($pattern) {
                $where->where('certificate_number', 'ilike', $pattern)
                    ->orWhere('certificate_hash', 'ilike', $pattern)
                    ->orWhere('transaction_hash', 'ilike', $pattern)
                    ->orWhere('network', 'ilike', $pattern);
            });
        }

        $paginator = $query->with(['issuance.certificateType:id,name,code', 'anchorer:id,name_en,name_bn,email'])
            ->orderByDesc('anchored_at')
            ->orderByDesc('created_at')
            ->paginate($perPage);
        $paginator->getCollection()->transform(fn (CertificateBlockchainRecord $record) => $this->recordPayload($record, false));

        return $paginator;
    }

    public function recordShow(string $tenantId, string $id): array
    {
        $record = $this->findRecord($tenantId, $id);
        $record->load(['issuance.certificateType:id,name,code', 'anchorer:id,name_en,name_bn,email']);

        return [
            'record' => $this->recordPayload($record, true),
            'verification' => $this->verificationResult($record),
        ];
    }

    public function verifyRecord(string $tenantId, string $id): array
    {
        $record = $this->findRecord($tenantId, $id);
        $record->load(['issuance.certificateType:id,name,code', 'anchorer:id,name_en,name_bn,email']);

        return [
            'record' => $this->recordPayload($record, true),
            'verification' => $this->verificationResult($record),
        ];
    }

    protected function verificationResult(CertificateBlockchainRecord $record): array
    {
        $record->loadMissing(['issuance.certificateType:id,name,code']);
        $issuance = $record->issuance;
        if (! $issuance) {
            return [
                'record_id' => $record->id,
                'certificate_number' => $record->certificate_number,
                'verified' => false,
                'hash_matches' => false,
                'tamper_detected' => true,
                'stored_hash' => $record->certificate_hash,
                'current_hash' => null,
                'hash_algorithm' => $record->hash_algorithm,
                'blockchain_status' => $record->status,
                'certificate_status' => null,
                'reason' => 'Certificate issuance record not found for local verification.',
                'verified_at' => now()->toIso8601String(),
            ];
        }
        $currentHash = $this->analyticsCertificateHash($issuance, (string) ($record->hash_algorithm ?: 'sha256'));
        $hashMatches = hash_equals((string) $record->certificate_hash, $currentHash);
        $certificateStatus = $this->analyticsVerificationStatus($issuance);

        return [
            'record_id' => $record->id,
            'certificate_issuance_id' => $issuance->id,
            'certificate_number' => $record->certificate_number,
            'verified' => $hashMatches && $record->status === 'confirmed',
            'hash_matches' => $hashMatches,
            'tamper_detected' => ! $hashMatches,
            'stored_hash' => $record->certificate_hash,
            'current_hash' => $currentHash,
            'hash_algorithm' => $record->hash_algorithm,
            'blockchain_status' => $record->status,
            'certificate_status' => $certificateStatus,
            'reason' => $hashMatches
                ? 'Stored blockchain hash matches the current certificate data.'
                : 'Certificate data does not match the anchored blockchain hash. Possible tampering detected.',
            'verified_at' => now()->toIso8601String(),
        ];
    }

    public function proofDownload(string $tenantId, string $recordId): array
    {
        $record = $this->findRecord($tenantId, $recordId);
        $record->load(['issuance.certificateType:id,name,code', 'anchorer:id,name_en,name_bn,email']);
        $verification = $this->verificationResult($record);
        $payload = [
            'proof_type' => 'certificate_blockchain_anchor',
            'version' => 1,
            'generated_at' => now()->toIso8601String(),
            'certificate' => [
                'certificate_issuance_id' => $record->certificate_issuance_id,
                'certificate_number' => $record->certificate_number,
                'certificate_hash' => $record->certificate_hash,
                'hash_algorithm' => $record->hash_algorithm,
                'network' => $record->network,
                'network_label' => CertificateBlockchainSetting::NETWORKS[$record->network] ?? $record->network,
                'provider' => $record->provider,
                'provider_label' => CertificateBlockchainSetting::PROVIDERS[$record->provider] ?? $record->provider,
                'chain_id' => $record->chain_id,
                'contract_address' => $record->contract_address,
                'transaction_hash' => $record->transaction_hash,
                'block_number' => $record->block_number,
                'block_timestamp' => $record->block_timestamp?->toIso8601String(),
                'confirmations' => (int) $record->confirmations,
                'status' => $record->status,
                'verification_url' => $record->verification_url,
                'explorer_url' => $this->explorerUrl($record),
                'anchored_at' => $record->anchored_at?->toIso8601String(),
            ],
            'proof' => $record->proof ?? [],
            'verification' => $verification,
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $safeNumber = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $record->certificate_number) ?: 'certificate';

        return [
            'record_id' => $record->id,
            'certificate_number' => $record->certificate_number,
            'filename' => 'blockchain-proof-'.$safeNumber.'-'.$record->network.'.json',
            'mime_type' => 'application/json',
            'proof' => $payload,
            'json' => $json,
            'base64' => base64_encode($json),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function publicVerify(string $number): array
    {
        $number = trim(rawurldecode($number));
        $checkedAt = now()->toIso8601String();
        if ($number === '') {
            return [
                'verified' => false,
                'anchored' => false,
                'certificate_number' => null,
                'checked_at' => $checkedAt,
                'message' => 'Certificate number is required.',
            ];
        }
        $record = CertificateBlockchainRecord::where('certificate_number', $number)
            ->whereIn('status', ['confirmed', 'pending'])
            ->orderByRaw("CASE WHEN status = 'confirmed' THEN 0 ELSE 1 END")
            ->orderByDesc('anchored_at')
            ->first();
        if (! $record) {
            return [
                'verified' => false,
                'anchored' => false,
                'certificate_number' => $number,
                'checked_at' => $checkedAt,
                'message' => 'No blockchain anchor record was found for this certificate number.',
            ];
        }

        return [
            'verified' => $record->status === 'confirmed',
            'anchored' => true,
            'certificate_number' => $record->certificate_number,
            'certificate_hash' => $record->certificate_hash,
            'hash_algorithm' => $record->hash_algorithm,
            'hash_algorithm_label' => CertificateBlockchainSetting::HASH_ALGORITHMS[$record->hash_algorithm] ?? $record->hash_algorithm,
            'network' => $record->network,
            'network_label' => CertificateBlockchainSetting::NETWORKS[$record->network] ?? $record->network,
            'provider' => $record->provider,
            'provider_label' => CertificateBlockchainSetting::PROVIDERS[$record->provider] ?? $record->provider,
            'chain_id' => $record->chain_id,
            'contract_address' => $record->contract_address,
            'transaction_hash' => $record->transaction_hash,
            'block_number' => $record->block_number !== null ? (int) $record->block_number : null,
            'block_timestamp' => $record->block_timestamp?->toIso8601String(),
            'confirmations' => (int) $record->confirmations,
            'status' => $record->status,
            'status_label' => CertificateBlockchainRecord::STATUSES[$record->status] ?? $record->status,
            'verification_url' => $record->verification_url ?: url('/api/v1/certificates/blockchain/verify/'.rawurlencode((string) $record->certificate_number)),
            'explorer_url' => $this->explorerUrl($record),
            'anchored_at' => $record->anchored_at?->toIso8601String(),
            'proof' => $record->proof ?? [],
            'tamper_proof' => true,
            'verified_against' => 'blockchain_anchor_record',
            'independent_of_certificate_records' => true,
            'checked_at' => $checkedAt,
            'message' => $record->status === 'confirmed'
                ? 'Certificate hash is anchored and verified on the blockchain.'
                : 'Certificate hash anchor is pending confirmation.',
        ];
    }
}
