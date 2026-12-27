<?php

namespace App\Services\Certificate;

use App\Models\CertificateLogo;
use App\Models\CertificateSeal;
use App\Models\CertificateSignature;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateHelpers;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class CertificateAssetService
{
    use CertificateHelpers;

    public function meta(string $tenantId): array
    {
        return [
            'logo_types' => CertificateLogo::LOGO_TYPES,
            'logo_positions' => CertificateLogo::POSITIONS,
            'signature_types' => CertificateSignature::SIGNATURE_TYPES,
            'seal_types' => CertificateSeal::SEAL_TYPES,
            'counts' => [
                'logos' => CertificateLogo::where('tenant_id', $tenantId)->count(),
                'signatures' => CertificateSignature::where('tenant_id', $tenantId)->count(),
                'seals' => CertificateSeal::where('tenant_id', $tenantId)->count(),
            ],
            'defaults' => [
                'logos' => CertificateLogo::where('tenant_id', $tenantId)
                    ->where('is_default', true)
                    ->where('is_active', true)
                    ->get()
                    ->groupBy('logo_type')
                    ->map(fn ($items) => $items->first()->only(['id', 'name', 'logo_type', 'image_url']))
                    ->all(),
                'signatures' => CertificateSignature::where('tenant_id', $tenantId)
                    ->where('is_default', true)
                    ->where('is_active', true)
                    ->get(['id', 'signatory_name', 'designation', 'signature_type', 'image_url']),
                'seals' => CertificateSeal::where('tenant_id', $tenantId)
                    ->where('is_default', true)
                    ->where('is_active', true)
                    ->get(['id', 'name', 'seal_type', 'image_url']),
            ],
        ];
    }

    // ===== Logos =====

    public function listLogos(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateLogo::where('tenant_id', $tenantId)->with('uploader:id,name_en,name_bn,email');
        if (! empty($filters['logo_type'])) {
            $query->where('logo_type', $filters['logo_type']);
        }
        if (isset($filters['is_active']) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['is_default']) && filter_var($filters['is_default'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('is_default', true);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('name', 'ilike', '%'.$search.'%')
                    ->orWhere('alt_text', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('is_default')->orderBy('name')->paginate($perPage);
        $paginator->getCollection()->transform(fn (CertificateLogo $logo) => $this->logoPayload($logo));

        return $paginator;
    }

    public function createLogo(string $tenantId, array $data, User $actor): array
    {
        $logoType = $data['logo_type'] ?? 'main';
        if (! array_key_exists($logoType, CertificateLogo::LOGO_TYPES)) {
            $this->fail('logo_type', 'Invalid logo type selected.');
        }
        $position = $data['position'] ?? 'top_center';
        if (! array_key_exists($position, CertificateLogo::POSITIONS)) {
            $this->fail('position', 'Invalid logo position selected.');
        }
        $isDefault = (bool) ($data['is_default'] ?? false);
        if ($isDefault) {
            $this->clearLogoDefaults($tenantId, $logoType);
        }

        $logo = CertificateLogo::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'logo_type' => $logoType,
            'image_url' => $data['image_url'],
            'alt_text' => $data['alt_text'] ?? null,
            'width_mm' => $data['width_mm'] ?? null,
            'height_mm' => $data['height_mm'] ?? null,
            'position' => $position,
            'custom_position' => $data['custom_position'] ?? null,
            'transparency' => $data['transparency'] ?? 100,
            'metadata' => $data['metadata'] ?? null,
            'is_default' => $isDefault,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'uploaded_by' => $actor->id,
        ]);

        return $this->showLogo($tenantId, $logo->id);
    }

    public function showLogo(string $tenantId, string $id): array
    {
        $logo = $this->findCertificateLogo($tenantId, $id);
        $logo->load('uploader:id,name_en,name_bn,email');

        return $this->logoPayload($logo);
    }

    public function updateLogo(string $tenantId, string $id, array $data, User $actor): array
    {
        $logo = $this->findCertificateLogo($tenantId, $id);
        if (array_key_exists('logo_type', $data) && ! array_key_exists($data['logo_type'], CertificateLogo::LOGO_TYPES)) {
            $this->fail('logo_type', 'Invalid logo type selected.');
        }
        if (array_key_exists('position', $data) && ! array_key_exists($data['position'], CertificateLogo::POSITIONS)) {
            $this->fail('position', 'Invalid logo position selected.');
        }
        $newType = $data['logo_type'] ?? $logo->logo_type;
        if (array_key_exists('is_default', $data) && (bool) $data['is_default']) {
            $this->clearLogoDefaults($tenantId, $newType, $logo->id);
        } elseif ($newType !== $logo->logo_type && $logo->is_default) {
            $this->clearLogoDefaults($tenantId, $newType, $logo->id);
        }

        $logo->update([
            'name' => $data['name'] ?? $logo->name,
            'logo_type' => $newType,
            'image_url' => $data['image_url'] ?? $logo->image_url,
            'alt_text' => array_key_exists('alt_text', $data) ? $data['alt_text'] : $logo->alt_text,
            'width_mm' => array_key_exists('width_mm', $data) ? $data['width_mm'] : $logo->width_mm,
            'height_mm' => array_key_exists('height_mm', $data) ? $data['height_mm'] : $logo->height_mm,
            'position' => $data['position'] ?? $logo->position,
            'custom_position' => array_key_exists('custom_position', $data) ? $data['custom_position'] : $logo->custom_position,
            'transparency' => array_key_exists('transparency', $data) ? $data['transparency'] : $logo->transparency,
            'metadata' => array_key_exists('metadata', $data) ? $data['metadata'] : $logo->metadata,
            'is_default' => array_key_exists('is_default', $data) ? (bool) $data['is_default'] : (bool) $logo->is_default,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $logo->is_active,
        ]);

        return $this->showLogo($tenantId, $logo->id);
    }

    public function deleteLogo(string $tenantId, string $id): array
    {
        $logo = $this->findCertificateLogo($tenantId, $id);
        $wasDefault = (bool) $logo->is_default;
        $type = $logo->logo_type;
        $logo->delete();
        if ($wasDefault) {
            $replacement = CertificateLogo::where('tenant_id', $tenantId)
                ->where('logo_type', $type)
                ->where('is_active', true)
                ->orderByDesc('created_at')
                ->first();
            if ($replacement) {
                $replacement->update(['is_default' => true]);
            }
        }

        return [
            'deleted' => true,
            'id' => $id,
        ];
    }

    public function setDefaultLogo(string $tenantId, string $id): array
    {
        $logo = $this->findCertificateLogo($tenantId, $id);
        if (! $logo->is_active) {
            $this->fail('logo', 'Inactive logo cannot be set as default.');
        }
        $this->clearLogoDefaults($tenantId, $logo->logo_type, $logo->id);
        $logo->update(['is_default' => true]);

        return $this->showLogo($tenantId, $logo->id);
    }

    // ===== Signatures =====

    public function listSignatures(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateSignature::where('tenant_id', $tenantId)
            ->with(['authorizedUser:id,name_en,name_bn,email']);
        if (! empty($filters['signature_type'])) {
            $query->where('signature_type', $filters['signature_type']);
        }
        if (isset($filters['is_active']) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['is_default']) && filter_var($filters['is_default'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('is_default', true);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('signatory_name', 'ilike', '%'.$search.'%')
                    ->orWhere('designation', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('is_default')->orderBy('signatory_name')->paginate($perPage);
        $paginator->getCollection()->transform(fn (CertificateSignature $signature) => $this->signaturePayload($signature));

        return $paginator;
    }

    public function createSignature(string $tenantId, array $data, User $actor): array
    {
        $signatureType = $data['signature_type'] ?? 'scanned';
        if (! array_key_exists($signatureType, CertificateSignature::SIGNATURE_TYPES)) {
            $this->fail('signature_type', 'Invalid signature type selected.');
        }
        $imageUrl = $data['image_url'] ?? null;
        $rawData = $data['signature_data'] ?? null;
        if (($imageUrl === null || $imageUrl === '') && ($rawData === null || $rawData === '')) {
            $this->fail('image_url', 'Signature image or drawn signature data is required.');
        }
        $authorizedUserId = $this->resolveAuthorizedUser($tenantId, $data['authorized_user_id'] ?? null);
        $isDefault = (bool) ($data['is_default'] ?? false);
        if ($isDefault) {
            CertificateSignature::where('tenant_id', $tenantId)->update(['is_default' => false]);
        }

        $encrypted = ($rawData !== null && $rawData !== '') ? Crypt::encryptString((string) $rawData) : null;
        $hashSource = ($rawData !== null && $rawData !== '') ? (string) $rawData : (string) $imageUrl;

        $signature = CertificateSignature::create([
            'tenant_id' => $tenantId,
            'signatory_name' => $data['signatory_name'],
            'designation' => $data['designation'],
            'signature_type' => $signatureType,
            'image_url' => $imageUrl,
            'signature_data_encrypted' => $encrypted,
            'integrity_hash' => hash('sha256', $hashSource),
            'is_encrypted' => true,
            'metadata' => $data['metadata'] ?? null,
            'is_default' => $isDefault,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'authorized_user_id' => $authorizedUserId,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->showSignature($tenantId, $signature->id);
    }

    public function showSignature(string $tenantId, string $id): array
    {
        $signature = $this->findCertificateSignature($tenantId, $id);
        $signature->load('authorizedUser:id,name_en,name_bn,email');

        return $this->signaturePayload($signature);
    }

    public function updateSignature(string $tenantId, string $id, array $data, User $actor): array
    {
        $signature = $this->findCertificateSignature($tenantId, $id);
        $this->assertSignatureEditable($signature, $actor);

        if (array_key_exists('signature_type', $data) && ! array_key_exists($data['signature_type'], CertificateSignature::SIGNATURE_TYPES)) {
            $this->fail('signature_type', 'Invalid signature type selected.');
        }

        $imageUrl = array_key_exists('image_url', $data) ? $data['image_url'] : $signature->image_url;
        $rawData = $data['signature_data'] ?? null;
        if (($imageUrl === null || $imageUrl === '') && $signature->signature_data_encrypted === null && ($rawData === null || $rawData === '')) {
            $this->fail('image_url', 'Signature image or drawn signature data is required.');
        }

        $updates = [
            'signatory_name' => $data['signatory_name'] ?? $signature->signatory_name,
            'designation' => $data['designation'] ?? $signature->designation,
            'signature_type' => $data['signature_type'] ?? $signature->signature_type,
            'image_url' => $imageUrl,
            'metadata' => array_key_exists('metadata', $data) ? $data['metadata'] : $signature->metadata,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $signature->is_active,
            'updated_by' => $actor->id,
        ];

        if (array_key_exists('authorized_user_id', $data)) {
            $updates['authorized_user_id'] = $this->resolveAuthorizedUser($tenantId, $data['authorized_user_id']);
        }
        if (array_key_exists('is_default', $data)) {
            if ((bool) $data['is_default']) {
                CertificateSignature::where('tenant_id', $tenantId)
                    ->where('id', '!=', $signature->id)
                    ->update(['is_default' => false]);
            }
            $updates['is_default'] = (bool) $data['is_default'];
        }

        $payloadChanged = false;
        $hashSource = null;
        $hasEncryptedPayload = $signature->signature_data_encrypted !== null;
        if ($rawData !== null && $rawData !== '') {
            $updates['signature_data_encrypted'] = Crypt::encryptString((string) $rawData);
            $updates['is_encrypted'] = true;
            $hashSource = (string) $rawData;
            $payloadChanged = true;
            $hasEncryptedPayload = true;
        } elseif (! $hasEncryptedPayload && array_key_exists('image_url', $data) && $imageUrl !== null && $imageUrl !== '') {
            $hashSource = (string) $imageUrl;
            $payloadChanged = true;
        }
        if ($payloadChanged && $hashSource !== null) {
            $updates['integrity_hash'] = hash('sha256', $hashSource);
        }

        $signature->update($updates);

        return $this->showSignature($tenantId, $signature->id);
    }

    public function deleteSignature(string $tenantId, string $id, User $actor): array
    {
        $signature = $this->findCertificateSignature($tenantId, $id);
        $this->assertSignatureEditable($signature, $actor);
        $wasDefault = (bool) $signature->is_default;
        $signature->delete();
        if ($wasDefault) {
            $replacement = CertificateSignature::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->orderByDesc('created_at')
                ->first();
            if ($replacement) {
                $replacement->update(['is_default' => true]);
            }
        }

        return [
            'deleted' => true,
            'id' => $id,
        ];
    }

    public function setDefaultSignature(string $tenantId, string $id, User $actor): array
    {
        $signature = $this->findCertificateSignature($tenantId, $id);
        $this->assertSignatureEditable($signature, $actor);
        if (! $signature->is_active) {
            $this->fail('signature', 'Inactive signature cannot be set as default.');
        }
        CertificateSignature::where('tenant_id', $tenantId)
            ->where('id', '!=', $signature->id)
            ->update(['is_default' => false]);
        $signature->update(['is_default' => true, 'updated_by' => $actor->id]);

        return $this->showSignature($tenantId, $signature->id);
    }

    public function verifySignature(string $tenantId, string $id): array
    {
        $signature = $this->findCertificateSignature($tenantId, $id);
        $stored = (string) ($signature->integrity_hash ?? '');
        $computed = null;
        $source = 'missing';
        $decryptOk = null;

        if ($signature->signature_data_encrypted !== null && $signature->signature_data_encrypted !== '') {
            $source = 'encrypted_signature_data';
            try {
                $plain = Crypt::decryptString($signature->signature_data_encrypted);
                $computed = hash('sha256', $plain);
                $decryptOk = true;
            } catch (\Throwable $e) {
                $decryptOk = false;
                $computed = null;
            }
        } elseif ($signature->image_url !== null && $signature->image_url !== '') {
            $source = 'image_url';
            $computed = hash('sha256', (string) $signature->image_url);
        }

        $valid = $stored !== '' && $computed !== null && hash_equals($stored, $computed) && $decryptOk !== false;

        return [
            'signature_id' => $signature->id,
            'signatory_name' => $signature->signatory_name,
            'designation' => $signature->designation,
            'source' => $source,
            'valid' => $valid,
            'is_encrypted' => (bool) $signature->is_encrypted,
            'encrypted_payload_readable' => $decryptOk,
            'stored_hash' => $stored,
            'computed_hash' => $computed,
            'checked_at' => now()->toIso8601String(),
            'message' => $valid ? 'Signature integrity verified.' : 'Signature integrity verification failed. Signature may have been tampered with.',
        ];
    }

    // ===== Seals =====

    public function listSeals(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateSeal::where('tenant_id', $tenantId)->with('uploader:id,name_en,name_bn,email');
        if (! empty($filters['seal_type'])) {
            $query->where('seal_type', $filters['seal_type']);
        }
        if (isset($filters['is_active']) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['is_default']) && filter_var($filters['is_default'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('is_default', true);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where('name', 'ilike', '%'.$search.'%');
        }
        $paginator = $query->orderByDesc('is_default')->orderBy('name')->paginate($perPage);
        $paginator->getCollection()->transform(fn (CertificateSeal $seal) => $this->sealPayload($seal));

        return $paginator;
    }

    public function createSeal(string $tenantId, array $data, User $actor): array
    {
        $sealType = $data['seal_type'] ?? 'school_seal';
        if (! array_key_exists($sealType, CertificateSeal::SEAL_TYPES)) {
            $this->fail('seal_type', 'Invalid seal type selected.');
        }
        $isDefault = (bool) ($data['is_default'] ?? false);
        if ($isDefault) {
            CertificateSeal::where('tenant_id', $tenantId)->update(['is_default' => false]);
        }

        $seal = CertificateSeal::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'seal_type' => $sealType,
            'image_url' => $data['image_url'],
            'integrity_hash' => hash('sha256', (string) $data['image_url']),
            'default_position' => $data['default_position'] ?? null,
            'rotation' => $data['rotation'] ?? 0,
            'transparency' => $data['transparency'] ?? 100,
            'embossed' => (bool) ($data['embossed'] ?? false),
            'is_default' => $isDefault,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'uploaded_by' => $actor->id,
        ]);

        return $this->showSeal($tenantId, $seal->id);
    }

    public function showSeal(string $tenantId, string $id): array
    {
        $seal = $this->findCertificateSeal($tenantId, $id);
        $seal->load('uploader:id,name_en,name_bn,email');

        return $this->sealPayload($seal);
    }

    public function updateSeal(string $tenantId, string $id, array $data): array
    {
        $seal = $this->findCertificateSeal($tenantId, $id);
        if (array_key_exists('seal_type', $data) && ! array_key_exists($data['seal_type'], CertificateSeal::SEAL_TYPES)) {
            $this->fail('seal_type', 'Invalid seal type selected.');
        }
        if (array_key_exists('is_default', $data) && (bool) $data['is_default']) {
            CertificateSeal::where('tenant_id', $tenantId)
                ->where('id', '!=', $seal->id)
                ->update(['is_default' => false]);
        }

        $imageUrl = array_key_exists('image_url', $data) ? $data['image_url'] : $seal->image_url;
        $updates = [
            'name' => $data['name'] ?? $seal->name,
            'seal_type' => $data['seal_type'] ?? $seal->seal_type,
            'image_url' => $imageUrl,
            'default_position' => array_key_exists('default_position', $data) ? $data['default_position'] : $seal->default_position,
            'rotation' => array_key_exists('rotation', $data) ? $data['rotation'] : $seal->rotation,
            'transparency' => array_key_exists('transparency', $data) ? $data['transparency'] : $seal->transparency,
            'embossed' => array_key_exists('embossed', $data) ? (bool) $data['embossed'] : (bool) $seal->embossed,
            'is_default' => array_key_exists('is_default', $data) ? (bool) $data['is_default'] : (bool) $seal->is_default,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $seal->is_active,
        ];
        if (! empty($imageUrl)) {
            $updates['integrity_hash'] = hash('sha256', (string) $imageUrl);
        }
        $seal->update($updates);

        return $this->showSeal($tenantId, $seal->id);
    }

    public function deleteSeal(string $tenantId, string $id): array
    {
        $seal = $this->findCertificateSeal($tenantId, $id);
        $wasDefault = (bool) $seal->is_default;
        $seal->delete();
        if ($wasDefault) {
            $replacement = CertificateSeal::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->orderByDesc('created_at')
                ->first();
            if ($replacement) {
                $replacement->update(['is_default' => true]);
            }
        }

        return [
            'deleted' => true,
            'id' => $id,
        ];
    }

    public function setDefaultSeal(string $tenantId, string $id): array
    {
        $seal = $this->findCertificateSeal($tenantId, $id);
        if (! $seal->is_active) {
            $this->fail('seal', 'Inactive seal cannot be set as default.');
        }
        CertificateSeal::where('tenant_id', $tenantId)
            ->where('id', '!=', $seal->id)
            ->update(['is_default' => false]);
        $seal->update(['is_default' => true]);

        return $this->showSeal($tenantId, $seal->id);
    }

    public function verifySeal(string $tenantId, string $id): array
    {
        $seal = $this->findCertificateSeal($tenantId, $id);
        $stored = (string) ($seal->integrity_hash ?? '');
        $computed = $seal->image_url ? hash('sha256', (string) $seal->image_url) : null;
        $valid = $stored !== '' && $computed !== null && hash_equals($stored, $computed);

        return [
            'seal_id' => $seal->id,
            'name' => $seal->name,
            'valid' => $valid,
            'stored_hash' => $stored,
            'computed_hash' => $computed,
            'checked_at' => now()->toIso8601String(),
            'message' => $valid ? 'Seal integrity verified.' : 'Seal integrity verification failed. Seal image may have been changed.',
        ];
    }

    // ===== Payloads =====

    public function logoPayload(CertificateLogo $logo): array
    {
        $logo->loadMissing('uploader:id,name_en,name_bn,email');
        $data = $logo->toArray();
        $data['logo_type_label'] = CertificateLogo::LOGO_TYPES[$logo->logo_type] ?? $logo->logo_type;
        $data['position_label'] = CertificateLogo::POSITIONS[$logo->position] ?? $logo->position;
        $data['width_mm'] = $logo->width_mm !== null ? (float) $logo->width_mm : null;
        $data['height_mm'] = $logo->height_mm !== null ? (float) $logo->height_mm : null;
        $data['transparency'] = $logo->transparency !== null ? (float) $logo->transparency : null;
        $data['custom_position'] = $logo->custom_position ?? null;
        $data['metadata'] = $logo->metadata ?? null;
        $data['uploaded_by_name'] = $logo->uploader?->name_en ?: ($logo->uploader?->name_bn ?: $logo->uploader?->email);

        return $data;
    }

    public function signaturePayload(CertificateSignature $signature): array
    {
        $signature->loadMissing('authorizedUser:id,name_en,name_bn,email');
        $data = $signature->toArray();
        $data['signature_type_label'] = CertificateSignature::SIGNATURE_TYPES[$signature->signature_type] ?? $signature->signature_type;
        $data['authorized_user_name'] = $signature->authorizedUser?->name_en
            ?: ($signature->authorizedUser?->name_bn ?: $signature->authorizedUser?->email);
        $data['has_signature_data'] = $signature->signature_data_encrypted !== null;
        $data['metadata'] = $signature->metadata ?? null;

        return $data;
    }

    public function sealPayload(CertificateSeal $seal): array
    {
        $seal->loadMissing('uploader:id,name_en,name_bn,email');
        $data = $seal->toArray();
        $data['seal_type_label'] = CertificateSeal::SEAL_TYPES[$seal->seal_type] ?? $seal->seal_type;
        $data['rotation'] = (float) $seal->rotation;
        $data['transparency'] = (float) $seal->transparency;
        $data['default_position'] = $seal->default_position ?? null;
        $data['uploaded_by_name'] = $seal->uploader?->name_en ?: ($seal->uploader?->name_bn ?: $seal->uploader?->email);

        return $data;
    }

    // ===== Internal helpers =====

    protected function clearLogoDefaults(string $tenantId, string $logoType, ?string $exceptId = null): void
    {
        $query = CertificateLogo::where('tenant_id', $tenantId)
            ->where('logo_type', $logoType)
            ->where('is_default', true);
        if ($exceptId) {
            $query->where('id', '!=', $exceptId);
        }
        $query->update(['is_default' => false]);
    }

    protected function resolveAuthorizedUser(string $tenantId, mixed $userId): ?string
    {
        if ($userId === null || $userId === '') {
            return null;
        }
        $user = User::where('tenant_id', $tenantId)->find($userId);
        if (! $user) {
            $this->fail('authorized_user_id', 'Authorized user not found in this school.');
        }

        return $user->id;
    }

    protected function assertSignatureEditable(CertificateSignature $signature, User $actor): void
    {
        if (! $signature->authorized_user_id || $signature->authorized_user_id === $actor->id) {
            return;
        }
        if (in_array($actor->user_type, ['super_admin', 'tenant_admin', 'admin'], true)) {
            return;
        }
        $isAdminRole = $actor->roles()
            ->whereIn('slug', ['super_admin', 'tenant_admin', 'school_admin', 'principal', 'admin'])
            ->exists();
        if (! $isAdminRole) {
            $this->fail('signature', 'You are not authorized to edit this signature.');
        }
    }
}
