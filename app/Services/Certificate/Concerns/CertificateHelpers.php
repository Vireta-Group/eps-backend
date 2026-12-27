<?php

namespace App\Services\Certificate\Concerns;

use App\Models\CertificateLogo;
use App\Models\CertificateSeal;
use App\Models\CertificateSignature;
use App\Models\CertificateTemplate;
use App\Models\CertificateTemplateVersion;
use App\Models\CertificateType;
use App\Models\CertificateTypeField;
use App\Models\Student;
use App\Models\Tenant;
use App\Models\TenantBranding;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait CertificateHelpers
{
    protected function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /**
     * Append a certificate module audit entry. Never throws so existing flows are unaffected.
     */
    protected function certificateLogAudit(
        string $tenantId,
        ?User $actor,
        string $action,
        ?string $entityType = null,
        ?string $entityId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        bool $success = true,
        ?string $errorMessage = null
    ): void {
        try {
            app(\App\Services\Certificate\CertificateAuditService::class)->recordAction(
                $tenantId,
                $actor,
                $action,
                $entityType,
                $entityId,
                $oldValues,
                $newValues,
                $success,
                $errorMessage
            );
        } catch (\Throwable) {
            // Audit failures must never block certificate operations.
        }
    }

    protected function findCertificateType(string $tenantId, string $id): CertificateType
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $type = CertificateType::where('tenant_id', $tenantId)->find($id);
        if (! $type) {
            abort(404);
        }

        return $type;
    }

    protected function findCertificateTypeField(string $tenantId, string $typeId, string $id): CertificateTypeField
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $field = CertificateTypeField::where('tenant_id', $tenantId)
            ->where('certificate_type_id', $typeId)
            ->find($id);
        if (! $field) {
            abort(404);
        }

        return $field;
    }

    protected function findCertificateTemplate(string $tenantId, string $id): CertificateTemplate
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $template = CertificateTemplate::where('tenant_id', $tenantId)->find($id);
        if (! $template) {
            abort(404);
        }

        return $template;
    }

    protected function findCertificateTemplateVersion(string $tenantId, string $templateId, int $version): CertificateTemplateVersion
    {
        $record = CertificateTemplateVersion::where('tenant_id', $tenantId)
            ->where('template_id', $templateId)
            ->where('version', $version)
            ->first();
        if (! $record) {
            abort(404);
        }

        return $record;
    }

    protected function findCertificateLogo(string $tenantId, string $id): CertificateLogo
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $logo = CertificateLogo::where('tenant_id', $tenantId)->find($id);
        if (! $logo) {
            abort(404);
        }

        return $logo;
    }

    protected function findCertificateSignature(string $tenantId, string $id): CertificateSignature
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $signature = CertificateSignature::where('tenant_id', $tenantId)->find($id);
        if (! $signature) {
            abort(404);
        }

        return $signature;
    }

    protected function findCertificateSeal(string $tenantId, string $id): CertificateSeal
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $seal = CertificateSeal::where('tenant_id', $tenantId)->find($id);
        if (! $seal) {
            abort(404);
        }

        return $seal;
    }

    protected function certificateNormalizeRoles(mixed $roles): array
    {
        $list = is_array($roles) ? $roles : [];
        $clean = [];
        foreach ($list as $role) {
            $slug = strtolower(trim((string) $role));
            if ($slug !== '' && ! in_array($slug, $clean, true)) {
                $clean[] = $slug;
            }
        }

        return array_values($clean);
    }

    protected function certificateCodeSeed(string $value): string
    {
        $slug = Str::upper(Str::slug(trim($value), '-'));
        $slug = preg_replace('/[^A-Z0-9\-]/', '', $slug);

        return $slug !== '' ? $slug : 'CERT-TYPE';
    }

    protected function certificateUniqueCode(string $tenantId, string $base, ?string $ignoreId = null): string
    {
        $candidate = $base;
        $suffix = 2;
        while (true) {
            $query = CertificateType::where('tenant_id', $tenantId)->where('code', $candidate);
            if ($ignoreId) {
                $query->where('id', '!=', $ignoreId);
            }
            if (! $query->exists()) {
                return $candidate;
            }
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }
    }

    protected function certificateSchoolInfo(string $tenantId): array
    {
        $tenant = Tenant::find($tenantId);
        $branding = TenantBranding::where('tenant_id', $tenantId)->first();
        $address = null;
        $contacts = [];
        if ($tenant) {
            $addressRow = $tenant->addresses()->where('is_primary', true)->first()
                ?: $tenant->addresses()->first();
            if ($addressRow) {
                $address = $addressRow->full_address ?: trim(implode(', ', array_filter([
                    $addressRow->village_area,
                    $addressRow->upazila,
                    $addressRow->district,
                    $addressRow->division,
                    $addressRow->post_code,
                ])));
            }
            $contacts = $tenant->contacts()->orderByDesc('is_primary')->get()
                ->map(fn ($contact) => [
                    'id' => $contact->id,
                    'contact_type' => $contact->contact_type,
                    'name' => $contact->name_en ?: ($contact->name_bn ?: ''),
                    'name_bn' => $contact->name_bn,
                    'name_en' => $contact->name_en,
                    'designation' => $contact->designation,
                    'mobile' => $contact->mobile,
                    'email' => $contact->email,
                    'is_primary' => (bool) $contact->is_primary,
                    'signature_url' => $contact->signature_url,
                    'photo_url' => $contact->photo_url,
                ])->all();
        }

        $principal = null;
        foreach ($contacts as $contact) {
            $type = strtolower((string) ($contact['contact_type'] ?? ''));
            $designation = strtolower((string) ($contact['designation'] ?? ''));
            if (str_contains($type, 'principal') || str_contains($designation, 'principal')) {
                $principal = $contact;
                break;
            }
        }
        if (! $principal && $contacts !== []) {
            $principal = $contacts[0];
        }

        return [
            'tenant_id' => $tenantId,
            'name' => $tenant?->name_en ?: ($tenant?->name_bn ?: ($tenant?->name_short ?: 'School')),
            'name_en' => $tenant?->name_en,
            'name_bn' => $tenant?->name_bn,
            'name_short' => $tenant?->name_short,
            'slug' => $tenant?->slug,
            'eiin_number' => $tenant?->eiin_number,
            'board_affiliation' => $tenant?->board_affiliation,
            'school_type' => $tenant?->school_type,
            'established_year' => $tenant?->established_year,
            'address' => $address,
            'phone' => $tenant?->phone_primary,
            'phone_secondary' => $tenant?->phone_secondary,
            'email' => $tenant?->email,
            'website' => $tenant?->website_url,
            'default_language' => $tenant?->default_language ?: 'bn',
            'logo_url' => $branding?->logo_primary_url ?: $tenant?->logo_url,
            'logo_landscape_url' => $branding?->logo_landscape_url,
            'logo_dark_url' => $branding?->logo_dark_url,
            'primary_color' => $branding?->primary_color,
            'secondary_color' => $branding?->secondary_color,
            'principal' => $principal,
            'contacts' => $contacts,
        ];
    }

    protected function certificateStudentData(?Student $student): array
    {
        if ($student) {
            $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
            $academic = $student->currentAcademic;
            $name = $student->name_en ?: ($student->name_bn ?: $student->student_id);
            $nameBn = $student->name_bn ?: $name;

            return [
                'recipient_type' => 'student',
                'recipient_id' => $student->id,
                'recipient_id_number' => $student->student_id,
                'recipient_name' => $name,
                'recipient_name_en' => $student->name_en,
                'recipient_name_bn' => $nameBn,
                'recipient_class' => $academic?->schoolClass?->class_name,
                'recipient_class_bn' => $academic?->schoolClass?->class_name_bn,
                'recipient_section' => $academic?->schoolSection?->section_name,
                'recipient_roll' => $academic?->roll_number,
                'recipient_dob' => $student->date_of_birth?->format('Y-m-d'),
                'recipient_gender' => $student->gender,
                'recipient_photo' => $student->photo_url,
                'recipient_mobile' => $student->mobile,
                'recipient_email' => $student->email,
            ];
        }

        return [
            'recipient_type' => 'student',
            'recipient_id' => null,
            'recipient_id_number' => 'STU-2025-0001',
            'recipient_name' => 'Mohammad Rafi',
            'recipient_name_en' => 'Mohammad Rafi',
            'recipient_name_bn' => 'Mohammad Rafi',
            'recipient_class' => 'Class Ten',
            'recipient_class_bn' => 'Class Ten',
            'recipient_section' => 'A',
            'recipient_roll' => 12,
            'recipient_dob' => '2010-01-15',
            'recipient_gender' => 'male',
            'recipient_photo' => null,
            'recipient_mobile' => null,
            'recipient_email' => null,
        ];
    }

    protected function certificatePreviewVariables(string $tenantId, ?CertificateType $type = null, ?Student $student = null, array $extra = []): array
    {
        $school = $this->certificateSchoolInfo($tenantId);
        $recipient = $this->certificateStudentData($student);
        $fields = [];
        $fieldLabels = [];
        if ($type) {
            $type->loadMissing('fields');
            foreach ($type->fields as $field) {
                if (! $field->is_active) {
                    continue;
                }
                $fieldLabels[$field->field_key] = $field->label;
                $value = $field->default_value;
                if ($value === null || $value === '') {
                    if ($field->field_type === 'date') {
                        $value = now()->format('Y-m-d');
                    } elseif ($field->field_type === 'number') {
                        $value = '1';
                    } elseif ($field->field_type === 'dropdown') {
                        $options = (array) ($field->options ?? []);
                        $value = $options[0] ?? $field->label;
                    } else {
                        $value = $field->label;
                    }
                }
                $fields[$field->field_key] = $value;
            }
        }

        $issueDate = Carbon::now();
        $principal = $school['principal'] ?? [];
        $authorityName = $principal['name'] ?? ($school['name'] ?? 'School Authority');
        $authorityDesignation = $principal['designation'] ?? 'Principal';
        $authoritySignature = $principal['signature_url'] ?? null;

        $base = array_merge([
            'school_name' => $school['name'],
            'school_name_en' => $school['name_en'],
            'school_name_bn' => $school['name_bn'],
            'school_address' => $school['address'],
            'school_eiin' => $school['eiin_number'],
            'school_board' => $school['board_affiliation'],
            'school_phone' => $school['phone'],
            'school_email' => $school['email'],
            'school_website' => $school['website'],
            'school_logo' => $school['logo_url'],
            'issuing_school' => $school['name'],
            'certificate_title' => $type?->name ?? 'Certificate',
            'certificate_type' => $type?->name ?? 'Certificate',
            'certificate_code' => $type?->code,
            'certificate_number' => 'TEST-'.now()->format('Y').'-0001',
            'issue_date' => $issueDate->format('Y-m-d'),
            'issue_date_bn' => $issueDate->format('Y-m-d'),
            'issue_date_text' => $issueDate->format('F j, Y'),
            'language' => 'bn',
            'authority_name' => $authorityName,
            'authority_designation' => $authorityDesignation,
            'authority_signature' => $authoritySignature,
            'school_seal' => null,
            'verify_url' => url('/api/v1/certificates/verify/TEST-'.now()->format('Y').'-0001'),
            'qr_data' => url('/api/v1/certificates/verify/TEST-'.now()->format('Y').'-0001'),
            'fields' => $fields,
            'field_labels' => $fieldLabels,
        ], $recipient, $fields);

        return array_merge($base, $extra);
    }

    protected function certificateNormalizeLanguage(?string $language, string $fallback = 'bn'): string
    {
        $language = strtolower(trim((string) $language));
        if ($language !== '' && array_key_exists($language, CertificateTemplate::LANGUAGES)) {
            return $language;
        }

        return array_key_exists($fallback, CertificateTemplate::LANGUAGES) ? $fallback : 'bn';
    }
}
