<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniPrivacySetting;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Illuminate\Support\Collection;

class AlumniPrivacyService
{
    use AlumniHelpers;

    public const FIELDS = [
        'full_name' => ['label' => 'Full Name', 'group' => 'personal'],
        'photo' => ['label' => 'Profile Photo', 'group' => 'personal'],
        'date_of_birth' => ['label' => 'Date of Birth', 'group' => 'personal'],
        'gender' => ['label' => 'Gender', 'group' => 'personal'],
        'blood_group' => ['label' => 'Blood Group', 'group' => 'personal'],
        'religion' => ['label' => 'Religion', 'group' => 'personal'],
        'bio_about' => ['label' => 'About Me', 'group' => 'personal'],
        'interests_hobbies' => ['label' => 'Interests & Hobbies', 'group' => 'personal'],
        'mobile_primary' => ['label' => 'Primary Mobile', 'group' => 'contact'],
        'mobile_secondary' => ['label' => 'Secondary Mobile', 'group' => 'contact'],
        'email_personal' => ['label' => 'Personal Email', 'group' => 'contact'],
        'email_professional' => ['label' => 'Professional Email', 'group' => 'contact'],
        'whatsapp_number' => ['label' => 'WhatsApp Number', 'group' => 'contact'],
        'social_links' => ['label' => 'Social Media Links', 'group' => 'contact'],
        'emergency_contact' => ['label' => 'Emergency Contact', 'group' => 'contact'],
        'current_job' => ['label' => 'Current Job', 'group' => 'professional'],
        'career_history' => ['label' => 'Career History', 'group' => 'professional'],
        'skills' => ['label' => 'Skills & Expertise', 'group' => 'professional'],
        'education' => ['label' => 'Education History', 'group' => 'professional'],
        'current_location' => ['label' => 'Current Location', 'group' => 'professional'],
    ];

    public function meta(): array
    {
        return [
            'feature' => 'Alumni Profile Privacy',
            'privacy_options' => $this->keyOptions(Alumni::PROFILE_PRIVACY_OPTIONS),
            'privacy_descriptions' => [
                ['value' => Alumni::PRIVACY_PUBLIC, 'label' => 'Public', 'description' => 'Visible to everyone.'],
                ['value' => Alumni::PRIVACY_ALUMNI_ONLY, 'label' => 'Alumni Network Only', 'description' => 'Visible to all logged-in alumni.'],
                ['value' => Alumni::PRIVACY_BATCH_ONLY, 'label' => 'Batch Only', 'description' => 'Visible to same-batch alumni and connected alumni.'],
                ['value' => Alumni::PRIVACY_PRIVATE, 'label' => 'Private', 'description' => 'Visible only to you and administrators.'],
            ],
            'fields' => $this->fieldDefinitions(),
            'groups' => ['personal', 'contact', 'professional'],
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function fieldDefinitions(): array
    {
        $rows = [];
        foreach (self::FIELDS as $key => $meta) {
            $rows[] = [
                'field_key' => $key,
                'label' => $meta['label'],
                'group' => $meta['group'],
            ];
        }

        return $rows;
    }

    public function defaultPrivacy(Alumni $alumni): string
    {
        $default = (string) ($alumni->default_privacy ?: Alumni::PRIVACY_ALUMNI_ONLY);

        return array_key_exists($default, Alumni::PROFILE_PRIVACY_OPTIONS) ? $default : Alumni::PRIVACY_ALUMNI_ONLY;
    }

    /**
     * Effective privacy map for every field (stored override or account default).
     *
     * @return array<string, string>
     */
    public function privacyMap(Alumni $alumni): array
    {
        $default = $this->defaultPrivacy($alumni);
        $rows = AlumniPrivacySetting::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->pluck('privacy', 'field_key');

        $map = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $value = $rows[$field] ?? $default;
            $map[$field] = array_key_exists($value, Alumni::PROFILE_PRIVACY_OPTIONS) ? $value : $default;
        }

        return $map;
    }

    /**
     * Batch-load effective privacy maps for a collection of alumni.
     *
     * @param  Collection<int, Alumni>  $alumni
     * @return array<string, array<string, string>> alumni_id => (field_key => privacy)
     */
    public function privacyMapsFor(Collection $alumni): array
    {
        if ($alumni->isEmpty()) {
            return [];
        }
        $ids = $alumni->pluck('id')->values()->all();
        $tenantId = $alumni->first()->tenant_id;
        $settings = AlumniPrivacySetting::where('tenant_id', $tenantId)
            ->whereIn('alumni_id', $ids)
            ->get()
            ->groupBy('alumni_id');

        $maps = [];
        foreach ($alumni as $record) {
            $default = $this->defaultPrivacy($record);
            $rows = $settings->get($record->id, collect())->pluck('privacy', 'field_key');
            $map = [];
            foreach (array_keys(self::FIELDS) as $field) {
                $value = $rows[$field] ?? $default;
                $map[$field] = array_key_exists($value, Alumni::PROFILE_PRIVACY_OPTIONS) ? $value : $default;
            }
            $maps[$record->id] = $map;
        }

        return $maps;
    }

    public function effectivePrivacy(Alumni $alumni, string $fieldKey): string
    {
        $map = $this->privacyMap($alumni);

        return $map[$fieldKey] ?? $this->defaultPrivacy($alumni);
    }

    /**
     * @return array<string, mixed>
     */
    public function settings(Alumni $alumni): array
    {
        $alumni->refresh();
        $map = $this->privacyMap($alumni);
        $overrideKeys = AlumniPrivacySetting::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->pluck('privacy', 'field_key');
        $default = $this->defaultPrivacy($alumni);

        $fields = [];
        foreach (self::FIELDS as $key => $meta) {
            $privacy = $map[$key];
            $fields[] = [
                'field_key' => $key,
                'label' => $meta['label'],
                'group' => $meta['group'],
                'privacy' => $privacy,
                'privacy_label' => Alumni::PROFILE_PRIVACY_OPTIONS[$privacy] ?? $privacy,
                'is_default' => ! $overrideKeys->has($key),
                'privacy_options' => $this->keyOptions(Alumni::PROFILE_PRIVACY_OPTIONS),
            ];
        }

        return [
            'alumni_id' => $alumni->id,
            'default_privacy' => $default,
            'default_privacy_label' => Alumni::PROFILE_PRIVACY_OPTIONS[$default] ?? $default,
            'privacy_options' => $this->keyOptions(Alumni::PROFILE_PRIVACY_OPTIONS),
            'fields' => $fields,
            'groups' => [
                'personal' => array_values(array_filter($fields, fn ($f) => $f['group'] === 'personal')),
                'contact' => array_values(array_filter($fields, fn ($f) => $f['group'] === 'contact')),
                'professional' => array_values(array_filter($fields, fn ($f) => $f['group'] === 'professional')),
            ],
            'is_private_profile' => $default === Alumni::PRIVACY_PRIVATE,
        ];
    }

    /**
     * Update default privacy, field-level privacy rules and/or bulk privacy.
     */
    public function updateSettings(Alumni $alumni, array $data, AlumniAccount $actor): array
    {
        $old = $this->settings($alumni);
        $oldMap = $this->privacyMap($alumni);
        $oldDefault = $this->defaultPrivacy($alumni);

        $newDefault = $oldDefault;
        if (array_key_exists('default_privacy', $data) && $data['default_privacy'] !== null) {
            $candidate = (string) $data['default_privacy'];
            if (! array_key_exists($candidate, Alumni::PROFILE_PRIVACY_OPTIONS)) {
                $this->fail('Invalid default privacy setting.', 'default_privacy');
            }
            $newDefault = $candidate;
        }

        $changes = [];
        if (array_key_exists('bulk', $data) && filter_var($data['bulk'], FILTER_VALIDATE_BOOLEAN)) {
            $bulkPrivacy = (string) ($data['bulk_privacy'] ?? $newDefault);
            if (! array_key_exists($bulkPrivacy, Alumni::PROFILE_PRIVACY_OPTIONS)) {
                $this->fail('Invalid bulk privacy setting.', 'bulk_privacy');
            }
            $fieldKeys = isset($data['field_keys']) && is_array($data['field_keys']) && $data['field_keys'] !== []
                ? $data['field_keys']
                : array_keys(self::FIELDS);
            foreach ($fieldKeys as $fieldKey) {
                if (! array_key_exists((string) $fieldKey, self::FIELDS)) {
                    $this->fail('Invalid privacy field: '.$fieldKey, 'field_keys');
                }
                $changes[(string) $fieldKey] = $bulkPrivacy;
            }
        }

        if (array_key_exists('settings', $data) && is_array($data['settings'])) {
            foreach ($data['settings'] as $key => $value) {
                if (is_array($value)) {
                    $fieldKey = (string) ($value['field_key'] ?? $key);
                    $privacy = (string) ($value['privacy'] ?? '');
                } else {
                    $fieldKey = (string) $key;
                    $privacy = (string) $value;
                }
                if (! array_key_exists($fieldKey, self::FIELDS)) {
                    $this->fail('Invalid privacy field: '.$fieldKey, 'settings');
                }
                if (! array_key_exists($privacy, Alumni::PROFILE_PRIVACY_OPTIONS)) {
                    $this->fail('Invalid privacy value for '.$fieldKey.'.', 'settings');
                }
                $changes[$fieldKey] = $privacy;
            }
        }

        if ($newDefault !== $oldDefault) {
            $alumni->update(['default_privacy' => $newDefault, 'updated_by' => $actor->id]);
        }

        foreach ($changes as $fieldKey => $privacy) {
            AlumniPrivacySetting::updateOrCreate(
                [
                    'tenant_id' => $alumni->tenant_id,
                    'alumni_id' => $alumni->id,
                    'field_key' => $fieldKey,
                ],
                ['privacy' => $privacy]
            );
        }

        $alumni->refresh();
        $new = $this->settings($alumni);
        $newMap = $this->privacyMap($alumni);

        $oldHistory = ['default_privacy' => $oldDefault, 'fields' => $oldMap];
        $newHistory = ['default_privacy' => $newDefault, 'fields' => $newMap];
        $this->recordHistory($alumni, 'privacy', $oldHistory, $newHistory, $actor, 'portal');
        $this->alumniLogAudit($alumni->tenant_id, $actor, 'alumni_portal_privacy_updated', 'alumni', $alumni->id, $oldHistory, $newHistory);

        return $new;
    }

    /**
     * Field visibility check using preloaded effective privacy map or on-demand lookup.
     */
    public function canViewField(
        Alumni $alumni,
        string $fieldKey,
        ?Alumni $viewer = null,
        bool $isConnected = false,
        bool $isAdmin = false,
        ?array $map = null,
        bool $requestingPublic = false
    ): bool {
        if ($isAdmin) {
            return true;
        }
        if ($viewer && $viewer->id === $alumni->id) {
            return true;
        }

        $map ??= $this->privacyMap($alumni);
        $privacy = $map[$fieldKey] ?? $this->defaultPrivacy($alumni);

        return match ($privacy) {
            Alumni::PRIVACY_PUBLIC => true,
            Alumni::PRIVACY_ALUMNI_ONLY => ! $requestingPublic && $viewer !== null,
            Alumni::PRIVACY_BATCH_ONLY => $isConnected
                || ($viewer !== null && $viewer->batch_id !== null && $viewer->batch_id === $alumni->batch_id),
            default => false,
        };
    }

    public function isConnected(Alumni $target, ?Alumni $viewer): bool
    {
        if (! $viewer || $viewer->id === $target->id) {
            return false;
        }

        return \App\Models\AlumniConnection::where('tenant_id', $target->tenant_id)
            ->where('status', \App\Models\AlumniConnection::STATUS_ACCEPTED)
            ->where(function ($q) use ($target, $viewer) {
                $q->where(function ($inner) use ($target, $viewer) {
                    $inner->where('requester_alumni_id', $viewer->id)->where('addressee_alumni_id', $target->id);
                })->orWhere(function ($inner) use ($target, $viewer) {
                    $inner->where('requester_alumni_id', $target->id)->where('addressee_alumni_id', $viewer->id);
                });
            })
            ->exists();
    }

    /**
     * Determine directory/profile visibility level for a viewer.
     *
     * @return array{level: string, can_see_details: bool, is_self: bool, is_connected: bool, same_batch: bool, reason: ?string}
     */
    public function profileVisibility(Alumni $target, ?Alumni $viewer): array
    {
        $isSelf = $viewer !== null && $viewer->id === $target->id;
        $isConnected = $this->isConnected($target, $viewer);
        $sameBatch = $viewer !== null && $viewer->batch_id !== null && $viewer->batch_id === $target->batch_id;
        $default = $this->defaultPrivacy($target);

        if ($isSelf || $isConnected) {
            return [
                'level' => 'full',
                'can_see_details' => true,
                'is_self' => $isSelf,
                'is_connected' => $isConnected,
                'same_batch' => $sameBatch,
                'reason' => null,
            ];
        }

        if ($default === Alumni::PRIVACY_PRIVATE) {
            return [
                'level' => 'limited',
                'can_see_details' => false,
                'is_self' => false,
                'is_connected' => false,
                'same_batch' => $sameBatch,
                'reason' => 'private',
            ];
        }

        if ($default === Alumni::PRIVACY_BATCH_ONLY && ! $sameBatch) {
            return [
                'level' => 'limited',
                'can_see_details' => false,
                'is_self' => false,
                'is_connected' => false,
                'same_batch' => false,
                'reason' => 'batch_only',
            ];
        }

        return [
            'level' => 'full',
            'can_see_details' => true,
            'is_self' => false,
            'is_connected' => false,
            'same_batch' => $sameBatch,
            'reason' => null,
        ];
    }

    public function isPrivateProfile(Alumni $alumni): bool
    {
        return $this->defaultPrivacy($alumni) === Alumni::PRIVACY_PRIVATE;
    }
}
