<?php

namespace App\Services\Certificate;

use App\Models\CertificateSignature;
use App\Models\CertificateTemplate;
use App\Models\CertificateTemplateVersion;
use App\Models\CertificateType;
use App\Models\Student;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class CertificateTemplateService
{
    use CertificateHelpers;

    public function __construct(
        protected CertificateTypeService $types
    ) {
    }

    public function meta(string $tenantId): array
    {
        $this->types->ensureDefaultTypes($tenantId);
        $types = CertificateType::where('tenant_id', $tenantId)
            ->orderBy('sort_order')
            ->get(['id', 'name', 'code', 'system_key', 'is_active'])
            ->map(fn (CertificateType $type) => [
                'id' => $type->id,
                'name' => $type->name,
                'code' => $type->code,
                'system_key' => $type->system_key,
                'is_active' => (bool) $type->is_active,
            ])->values()->all();

        return [
            'canvas_sizes' => CertificateTemplate::CANVAS_SIZES,
            'background_types' => CertificateTemplate::BACKGROUND_TYPES,
            'element_types' => CertificateTemplate::ELEMENT_TYPES,
            'layers' => CertificateTemplate::LAYERS,
            'languages' => CertificateTemplate::LANGUAGES,
            'fonts' => CertificateTemplate::FONTS,
            'statuses' => CertificateTemplate::STATUSES,
            'preview_modes' => [
                'desktop' => 'Desktop Preview (Browser)',
                'print' => 'Print Preview (Actual Print Size)',
                'mobile' => 'Mobile Preview',
                'pdf' => 'PDF Preview',
            ],
            'dynamic_variables' => [
                ['key' => 'school_name', 'label' => 'School Name'],
                ['key' => 'school_name_en', 'label' => 'School Name (English)'],
                ['key' => 'school_name_bn', 'label' => 'School Name (Bangla)'],
                ['key' => 'school_address', 'label' => 'School Address'],
                ['key' => 'school_eiin', 'label' => 'EIIN Number'],
                ['key' => 'school_logo', 'label' => 'School Logo URL'],
                ['key' => 'recipient_name', 'label' => 'Recipient Name'],
                ['key' => 'recipient_name_en', 'label' => 'Recipient Name (English)'],
                ['key' => 'recipient_name_bn', 'label' => 'Recipient Name (Bangla)'],
                ['key' => 'recipient_id_number', 'label' => 'Recipient ID'],
                ['key' => 'recipient_class', 'label' => 'Recipient Class / Designation'],
                ['key' => 'recipient_section', 'label' => 'Recipient Section'],
                ['key' => 'recipient_roll', 'label' => 'Recipient Roll'],
                ['key' => 'recipient_dob', 'label' => 'Recipient Date of Birth'],
                ['key' => 'recipient_photo', 'label' => 'Recipient Photo URL'],
                ['key' => 'certificate_title', 'label' => 'Certificate Title'],
                ['key' => 'certificate_number', 'label' => 'Certificate Number'],
                ['key' => 'issue_date', 'label' => 'Issue Date'],
                ['key' => 'issue_date_text', 'label' => 'Issue Date (Text)'],
                ['key' => 'authority_name', 'label' => 'Issuing Authority Name'],
                ['key' => 'authority_designation', 'label' => 'Issuing Authority Designation'],
                ['key' => 'authority_signature', 'label' => 'Issuing Authority Signature URL'],
                ['key' => 'school_seal', 'label' => 'School Seal URL'],
                ['key' => 'verify_url', 'label' => 'Verification URL'],
                ['key' => 'qr_data', 'label' => 'QR Code Data'],
            ],
            'certificate_types' => $types,
            'default_settings' => $this->defaultTemplateSettings(),
        ];
    }

    public function listTemplates(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateTemplate::where('tenant_id', $tenantId)
            ->with(['certificateType:id,name,code'])
            ->withCount('versions');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', $filters['certificate_type_id']);
        }
        if (! empty($filters['language'])) {
            $query->where(function ($where) use ($filters) {
                $where->where('default_language', $filters['language'])
                    ->orWhereJsonContains('languages', $filters['language']);
            });
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('name', 'ilike', '%'.$search.'%')
                    ->orWhere('description', 'ilike', '%'.$search.'%');
            });
        }

        $paginator = $query->orderByDesc('updated_at')->paginate($perPage);
        $paginator->getCollection()->transform(function (CertificateTemplate $template) {
            $payload = $this->templatePayload($template);
            $payload['versions_count'] = (int) ($template->versions_count ?? 0);

            return $payload;
        });

        return $paginator;
    }

    public function createTemplate(string $tenantId, array $data, User $actor): array
    {
        $certificateTypeId = $this->resolveCertificateTypeId($tenantId, $data['certificate_type_id'] ?? null);
        $canvasSize = $data['canvas_size'] ?? 'a4_portrait';
        if (! array_key_exists($canvasSize, CertificateTemplate::CANVAS_SIZES)) {
            $this->fail('canvas_size', 'Invalid canvas size selected.');
        }
        [$widthMm, $heightMm] = $this->resolveCanvasDimensions($canvasSize, $data);
        $background = $this->resolveBackground($data);
        $defaultLanguage = $this->certificateNormalizeLanguage($data['default_language'] ?? 'bn');
        $isBilingual = (bool) ($data['is_bilingual'] ?? false);
        $languages = $this->normalizeLanguages($data['languages'] ?? [$defaultLanguage], $defaultLanguage, $isBilingual);
        $elements = $this->normalizeElements($data['elements'] ?? []);
        $settings = array_merge($this->defaultTemplateSettings(), is_array($data['settings'] ?? null) ? $data['settings'] : []);
        $status = $data['status'] ?? 'draft';
        if (! array_key_exists($status, CertificateTemplate::STATUSES)) {
            $status = 'draft';
        }

        $template = CertificateTemplate::create([
            'tenant_id' => $tenantId,
            'certificate_type_id' => $certificateTypeId,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'canvas_size' => $canvasSize,
            'width_mm' => $widthMm,
            'height_mm' => $heightMm,
            'background_type' => $background['background_type'],
            'background_color' => $background['background_color'],
            'background_gradient' => $background['background_gradient'],
            'background_pattern' => $background['background_pattern'],
            'background_image_url' => $background['background_image_url'],
            'background_opacity' => $background['background_opacity'],
            'default_language' => $defaultLanguage,
            'languages' => $languages,
            'is_bilingual' => $isBilingual,
            'bilingual_layout' => $this->normalizeBilingualLayout($data['bilingual_layout'] ?? null, $defaultLanguage, $isBilingual),
            'settings' => $settings,
            'elements' => $elements,
            'status' => $status,
            'version' => 1,
            'published_at' => $status === 'published' ? now() : null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $this->storeVersionSnapshot($template, 'Initial version', $actor->id);
        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'template_created',
            'certificate_template',
            $template->id,
            null,
            [
                'template_name' => $template->name,
                'certificate_type_id' => $template->certificate_type_id,
                'canvas_size' => $template->canvas_size,
                'status' => $template->status,
                'version' => (int) $template->version,
                'reason' => 'Template created with initial version.',
            ]
        );

        return $this->showTemplate($tenantId, $template->id);
    }

    public function showTemplate(string $tenantId, string $id): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);
        $template->load(['certificateType:id,name,code']);
        $template->loadCount('versions');

        $payload = $this->templatePayload($template);
        $payload['versions_count'] = (int) ($template->versions_count ?? 0);
        $payload['latest_versions'] = CertificateTemplateVersion::where('tenant_id', $tenantId)
            ->where('template_id', $template->id)
            ->orderByDesc('version')
            ->limit(5)
            ->get()
            ->map(fn (CertificateTemplateVersion $version) => $this->versionPayload($version, false))
            ->values()
            ->all();

        return $payload;
    }

    public function updateTemplate(string $tenantId, string $id, array $data, User $actor): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);

        $canvasSize = $data['canvas_size'] ?? $template->canvas_size;
        if (! array_key_exists($canvasSize, CertificateTemplate::CANVAS_SIZES)) {
            $this->fail('canvas_size', 'Invalid canvas size selected.');
        }
        [$widthMm, $heightMm] = $this->resolveCanvasDimensions($canvasSize, $data, $template);

        $updates = [
            'canvas_size' => $canvasSize,
            'width_mm' => $widthMm,
            'height_mm' => $heightMm,
            'updated_by' => $actor->id,
        ];

        if (array_key_exists('certificate_type_id', $data)) {
            $updates['certificate_type_id'] = $this->resolveCertificateTypeId($tenantId, $data['certificate_type_id']);
        }
        if (array_key_exists('name', $data)) {
            $updates['name'] = $data['name'];
        }
        if (array_key_exists('description', $data)) {
            $updates['description'] = $data['description'];
        }

        $backgroundKeys = ['background_type', 'background_color', 'background_gradient', 'background_pattern', 'background_image_url', 'background_opacity'];
        if (array_intersect($backgroundKeys, array_keys($data)) !== []) {
            $merged = array_merge([
                'background_type' => $template->background_type,
                'background_color' => $template->background_color,
                'background_gradient' => $template->background_gradient,
                'background_pattern' => $template->background_pattern,
                'background_image_url' => $template->background_image_url,
                'background_opacity' => $template->background_opacity,
            ], array_intersect_key($data, array_flip($backgroundKeys)));
            $background = $this->resolveBackground($merged);
            foreach ($background as $key => $value) {
                $updates[$key] = $value;
            }
        }

        $defaultLanguage = array_key_exists('default_language', $data)
            ? $this->certificateNormalizeLanguage($data['default_language'])
            : $template->default_language;
        $isBilingual = array_key_exists('is_bilingual', $data)
            ? (bool) $data['is_bilingual']
            : (bool) $template->is_bilingual;
        $languagesInput = array_key_exists('languages', $data) ? $data['languages'] : $template->languages;
        $updates['default_language'] = $defaultLanguage;
        $updates['is_bilingual'] = $isBilingual;
        $updates['languages'] = $this->normalizeLanguages($languagesInput, $defaultLanguage, $isBilingual);
        if (array_key_exists('bilingual_layout', $data) || array_key_exists('default_language', $data) || array_key_exists('is_bilingual', $data)) {
            $layoutInput = array_key_exists('bilingual_layout', $data) ? $data['bilingual_layout'] : $template->bilingual_layout;
            $updates['bilingual_layout'] = $this->normalizeBilingualLayout($layoutInput, $defaultLanguage, $isBilingual);
        }
        if (array_key_exists('settings', $data)) {
            $updates['settings'] = array_merge($this->defaultTemplateSettings(), (array) $template->settings, is_array($data['settings']) ? $data['settings'] : []);
        }
        if (array_key_exists('elements', $data)) {
            $updates['elements'] = $this->normalizeElements($data['elements'] ?? []);
        }
        if (array_key_exists('status', $data)) {
            if (! array_key_exists($data['status'], CertificateTemplate::STATUSES)) {
                $this->fail('status', 'Invalid template status selected.');
            }
            $updates['status'] = $data['status'];
            if ($data['status'] === 'published') {
                $updates['published_at'] = $template->published_at ?: now();
            } elseif ($data['status'] === 'draft') {
                $updates['published_at'] = null;
            }
        }

        $newVersion = ((int) CertificateTemplateVersion::where('template_id', $template->id)->max('version')) + 1;
        if ($newVersion < 1) {
            $newVersion = 1;
        }
        $updates['version'] = max($newVersion, (int) $template->version + 1);
        $previousSnapshot = $template->only(['name', 'status', 'version', 'canvas_size', 'certificate_type_id', 'description']);
        $template->update($updates);
        $template->refresh();
        $changeNotes = $data['change_notes'] ?? 'Template updated';
        $this->storeVersionSnapshot($template, $changeNotes, $actor->id);
        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'template_updated',
            'certificate_template',
            $template->id,
            $previousSnapshot,
            [
                'template_name' => $template->name,
                'certificate_type_id' => $template->certificate_type_id,
                'canvas_size' => $template->canvas_size,
                'status' => $template->status,
                'version' => (int) $template->version,
                'change_notes' => $changeNotes,
                'reason' => $changeNotes,
            ]
        );

        return $this->showTemplate($tenantId, $template->id);
    }

    public function deleteTemplate(string $tenantId, string $id, ?User $actor = null): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);
        $previousSnapshot = $template->only(['name', 'status', 'version', 'canvas_size', 'certificate_type_id']);
        CertificateType::where('tenant_id', $tenantId)
            ->where('default_template_id', $template->id)
            ->update(['default_template_id' => null]);
        $template->delete();
        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'template_deleted',
            'certificate_template',
            $id,
            $previousSnapshot,
            [
                'template_name' => $previousSnapshot['name'] ?? null,
                'status' => $previousSnapshot['status'] ?? null,
                'version' => $previousSnapshot['version'] ?? null,
                'reason' => 'Template deleted.',
            ]
        );

        return [
            'deleted' => true,
            'id' => $id,
        ];
    }

    public function publishTemplate(string $tenantId, string $id, User $actor): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);
        $template->update([
            'status' => 'published',
            'published_at' => $template->published_at ?: now(),
            'updated_by' => $actor->id,
        ]);

        $exists = CertificateTemplateVersion::where('template_id', $template->id)
            ->where('version', $template->version)
            ->exists();
        if (! $exists) {
            $this->storeVersionSnapshot($template->fresh(), 'Published version', $actor->id);
        }
        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'template_published',
            'certificate_template',
            $template->id,
            null,
            [
                'template_name' => $template->name,
                'certificate_type_id' => $template->certificate_type_id,
                'status' => 'published',
                'version' => (int) $template->version,
                'reason' => 'Template published.',
            ]
        );

        $payload = $this->showTemplate($tenantId, $template->id);
        $payload['published'] = true;

        return $payload;
    }

    public function listVersions(string $tenantId, string $id): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);
        $versions = CertificateTemplateVersion::where('tenant_id', $tenantId)
            ->where('template_id', $template->id)
            ->with('creator:id,name_en,name_bn,email')
            ->orderByDesc('version')
            ->get()
            ->map(fn (CertificateTemplateVersion $version) => $this->versionPayload($version, false, (int) $template->version))
            ->values()
            ->all();

        return [
            'template_id' => $template->id,
            'template_name' => $template->name,
            'current_version' => (int) $template->version,
            'status' => $template->status,
            'versions' => $versions,
        ];
    }

    public function showVersion(string $tenantId, string $id, int $version): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);
        $record = $this->findCertificateTemplateVersion($tenantId, $template->id, $version);
        $record->load('creator:id,name_en,name_bn,email');
        $template->load('certificateType');

        $payload = $this->versionPayload($record, true, (int) $template->version);
        $snapshot = (array) $record->snapshot;
        $design = array_merge($this->designFromTemplate($template), $snapshot);
        $language = $this->certificateNormalizeLanguage($snapshot['default_language'] ?? $template->default_language, $template->default_language);
        $variables = $this->certificatePreviewVariables($tenantId, $template->certificateType, null, ['language' => $language]);
        $payload['preview_language'] = $language;
        $payload['preview_html'] = $this->renderDesignHtml($design, $variables, $language, $tenantId);

        return [
            'template' => [
                'id' => $template->id,
                'name' => $template->name,
                'current_version' => (int) $template->version,
                'status' => $template->status,
            ],
            'version' => $payload,
        ];
    }

    public function compareVersions(string $tenantId, string $id, int $fromVersion, int $toVersion): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);
        $from = $this->findCertificateTemplateVersion($tenantId, $template->id, $fromVersion);
        $to = $this->findCertificateTemplateVersion($tenantId, $template->id, $toVersion);
        $fromSnapshot = (array) $from->snapshot;
        $toSnapshot = (array) $to->snapshot;

        $changedFields = [];
        $keys = array_unique(array_merge(array_keys($fromSnapshot), array_keys($toSnapshot)));
        foreach ($keys as $key) {
            $left = $fromSnapshot[$key] ?? null;
            $right = $toSnapshot[$key] ?? null;
            if (json_encode($left) !== json_encode($right)) {
                $changedFields[] = $key;
            }
        }

        $elementChanges = $this->compareElements((array) ($fromSnapshot['elements'] ?? []), (array) ($toSnapshot['elements'] ?? []));

        return [
            'template_id' => $template->id,
            'from_version' => $fromVersion,
            'to_version' => $toVersion,
            'changed_fields' => $changedFields,
            'element_changes' => $elementChanges,
            'is_identical' => $changedFields === [],
            'from' => $this->versionPayload($from, true, (int) $template->version),
            'to' => $this->versionPayload($to, true, (int) $template->version),
            'side_by_side' => [
                'old' => $fromSnapshot,
                'new' => $toSnapshot,
            ],
        ];
    }

    public function rollbackTemplate(string $tenantId, string $id, int $version, ?string $changeNotes, User $actor): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);
        $target = $this->findCertificateTemplateVersion($tenantId, $template->id, $version);
        $snapshot = (array) $target->snapshot;

        $design = array_merge($this->designFromTemplate($template), $snapshot);
        $elements = $this->normalizeElements($design['elements'] ?? []);
        $defaultLanguage = $this->certificateNormalizeLanguage($design['default_language'] ?? $template->default_language);
        $isBilingual = (bool) ($design['is_bilingual'] ?? false);
        $newVersion = max(
            (int) $template->version + 1,
            ((int) CertificateTemplateVersion::where('template_id', $template->id)->max('version')) + 1
        );

        $previousSnapshot = $template->only(['name', 'status', 'version', 'canvas_size', 'certificate_type_id', 'description']);
        $template->update([
            'name' => $design['name'] ?? $template->name,
            'description' => $design['description'] ?? $template->description,
            'certificate_type_id' => $design['certificate_type_id'] ?? $template->certificate_type_id,
            'canvas_size' => $design['canvas_size'] ?? $template->canvas_size,
            'width_mm' => $design['width_mm'] ?? $template->width_mm,
            'height_mm' => $design['height_mm'] ?? $template->height_mm,
            'background_type' => $design['background_type'] ?? $template->background_type,
            'background_color' => $design['background_color'] ?? $template->background_color,
            'background_gradient' => $design['background_gradient'] ?? $template->background_gradient,
            'background_pattern' => $design['background_pattern'] ?? $template->background_pattern,
            'background_image_url' => $design['background_image_url'] ?? $template->background_image_url,
            'background_opacity' => $design['background_opacity'] ?? $template->background_opacity,
            'default_language' => $defaultLanguage,
            'languages' => $this->normalizeLanguages($design['languages'] ?? [$defaultLanguage], $defaultLanguage, $isBilingual),
            'is_bilingual' => $isBilingual,
            'bilingual_layout' => $this->normalizeBilingualLayout($design['bilingual_layout'] ?? null, $defaultLanguage, $isBilingual),
            'settings' => array_merge($this->defaultTemplateSettings(), is_array($design['settings'] ?? null) ? $design['settings'] : []),
            'elements' => $elements,
            'status' => 'draft',
            'published_at' => null,
            'version' => $newVersion,
            'updated_by' => $actor->id,
        ]);
        $template->refresh();
        $notes = $changeNotes !== null && trim($changeNotes) !== ''
            ? $changeNotes
            : 'Rolled back to version '.$version;
        $this->storeVersionSnapshot($template, $notes, $actor->id);
        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'template_rolled_back',
            'certificate_template',
            $template->id,
            $previousSnapshot,
            [
                'template_name' => $template->name,
                'rolled_back_from' => $version,
                'version' => $newVersion,
                'change_notes' => $notes,
                'reason' => $notes,
            ]
        );

        $payload = $this->showTemplate($tenantId, $template->id);
        $payload['rolled_back_from'] = $version;
        $payload['new_version'] = $newVersion;

        return $payload;
    }

    public function previewTemplate(string $tenantId, string $id, ?string $language = null, ?string $studentId = null, array $extra = []): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);
        $template->load('certificateType');
        $language = $this->certificateNormalizeLanguage($language, $template->default_language);
        $student = null;
        if ($studentId !== null && trim($studentId) !== '') {
            $identifier = trim($studentId);
            $student = Student::where('tenant_id', $tenantId)
                ->where(function ($where) use ($identifier) {
                    if (Str::isUuid($identifier)) {
                        $where->where('id', $identifier)->orWhere('student_id', $identifier);
                    } else {
                        $where->where('student_id', $identifier);
                    }
                })
                ->first();
            if (! $student) {
                $this->fail('student_id', 'Student not found in this school.');
            }
        }

        $variables = $this->certificatePreviewVariables($tenantId, $template->certificateType, $student, array_merge([
            'certificate_title' => $template->name,
        ], $extra));
        $variables['language'] = $language;
        $variables['certificate_title'] = $template->name;
        $html = $this->renderTemplateHtml($template, $variables, $language);

        return [
            'template_id' => $template->id,
            'template_name' => $template->name,
            'version' => (int) $template->version,
            'status' => $template->status,
            'language' => $language,
            'canvas_size' => $template->canvas_size,
            'width_mm' => (float) $template->width_mm,
            'height_mm' => (float) $template->height_mm,
            'data' => $variables,
            'html' => $html,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function batchPreview(string $tenantId, string $id, array $studentIds, ?string $language = null): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);
        $template->load('certificateType');
        $language = $this->certificateNormalizeLanguage($language, $template->default_language);

        $ids = array_values(array_filter(array_map(fn ($value) => trim((string) $value), $studentIds), fn ($value) => $value !== ''));
        if ($ids === []) {
            $this->fail('student_ids', 'Select at least one student for batch preview.');
        }

        $uuidIds = array_values(array_filter($ids, fn ($id) => Str::isUuid($id)));
        $otherIds = array_values(array_diff($ids, $uuidIds));
        $students = Student::where('tenant_id', $tenantId)
            ->where(function ($where) use ($uuidIds, $otherIds) {
                if ($uuidIds !== []) {
                    $where->whereIn('id', $uuidIds)->orWhereIn('student_id', $uuidIds);
                }
                if ($otherIds !== []) {
                    if ($uuidIds !== []) {
                        $where->orWhereIn('student_id', $otherIds);
                    } else {
                        $where->whereIn('student_id', $otherIds);
                    }
                }
            })
            ->with(['currentAcademic.schoolClass', 'currentAcademic.schoolSection'])
            ->get();
        if ($students->isEmpty()) {
            $this->fail('student_ids', 'No valid students found in this school.');
        }

        $previews = [];
        foreach ($students as $student) {
            $variables = $this->certificatePreviewVariables($tenantId, $template->certificateType, $student, [
                'certificate_title' => $template->name,
                'language' => $language,
            ]);
            $name = $variables['recipient_name'] ?? $student->student_id;
            $previews[] = [
                'student_id' => $student->id,
                'student_identifier' => $student->student_id,
                'recipient_name' => $name,
                'recipient_class' => $variables['recipient_class'] ?? null,
                'recipient_section' => $variables['recipient_section'] ?? null,
                'recipient_roll' => $variables['recipient_roll'] ?? null,
                'language' => $language,
                'html' => $this->renderTemplateHtml($template, $variables, $language),
            ];
        }

        return [
            'template_id' => $template->id,
            'template_name' => $template->name,
            'version' => (int) $template->version,
            'language' => $language,
            'count' => count($previews),
            'previews' => $previews,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function testGenerate(string $tenantId, string $id, array $data, ?string $language, User $actor): array
    {
        $template = $this->findCertificateTemplate($tenantId, $id);
        $template->load('certificateType');
        $language = $this->certificateNormalizeLanguage($language, $template->default_language);

        $extra = [];
        $allowed = [
            'recipient_name', 'recipient_name_en', 'recipient_name_bn', 'recipient_class', 'recipient_section',
            'recipient_roll', 'recipient_id_number', 'recipient_dob', 'recipient_photo', 'certificate_title',
            'issue_date', 'issue_date_text', 'authority_name', 'authority_designation', 'authority_signature',
            'school_seal', 'certificate_number',
        ];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                $extra[$key] = $data[$key];
            }
        }
        $customFields = [];
        if (is_array($data['fields'] ?? null)) {
            foreach ($data['fields'] as $key => $value) {
                if (is_scalar($value) || $value === null) {
                    $customFields[(string) $key] = (string) $value;
                }
            }
        }
        if ($customFields !== []) {
            $extra['fields'] = $customFields;
            foreach ($customFields as $key => $value) {
                $extra[$key] = $value;
            }
        }

        $variables = $this->certificatePreviewVariables($tenantId, $template->certificateType, null, array_merge([
            'certificate_title' => $data['certificate_title'] ?? $template->name,
            'certificate_number' => 'TEST-'.now()->format('Ymd-His'),
            'language' => $language,
        ], $extra));
        $variables['language'] = $language;
        $html = $this->renderTemplateHtml($template, $variables, $language);

        return [
            'template_id' => $template->id,
            'template_name' => $template->name,
            'version' => (int) $template->version,
            'language' => $language,
            'is_test' => true,
            'certificate_number' => $variables['certificate_number'],
            'html' => $html,
            'data' => $variables,
            'generated_at' => now()->toIso8601String(),
            'generated_by' => $actor->name_en ?: ($actor->name_bn ?: $actor->email),
        ];
    }

    // ===== Rendering =====

    public function renderTemplateHtml(CertificateTemplate $template, array $variables, string $language): string
    {
        $design = $this->designFromTemplate($template);
        $language = $this->certificateNormalizeLanguage($language, $template->default_language);

        return $this->renderDesignHtml($design, $variables, $language, $template->tenant_id);
    }

    protected function renderDesignHtml(array $design, array $variables, string $language, ?string $tenantId = null): string
    {
        $width = (float) ($design['width_mm'] ?? 210);
        $height = (float) ($design['height_mm'] ?? 297);
        $settings = array_merge($this->defaultTemplateSettings(), is_array($design['settings'] ?? null) ? $design['settings'] : []);
        $elements = $this->normalizeElements($design['elements'] ?? []);
        $direction = $language === 'ar' ? 'rtl' : 'ltr';
        $backgroundCss = $this->backgroundCss($design);
        $fontFamily = $language === 'ar'
            ? "'Noto Naskh Arabic', 'Amiri', serif"
            : ($language === 'bn' ? "'Kalpurush', 'Siyam Rupali', 'Nikosh', sans-serif" : "'Times New Roman', Georgia, serif");

        $body = '';
        if ($elements === []) {
            $body = $this->renderDefaultDesign($variables, $language, $design, $direction);
        } else {
            $ordered = $elements;
            usort($ordered, function (array $a, array $b) {
                $layerOrder = ['background' => 0, 'content' => 1, 'foreground' => 2];
                $la = $layerOrder[$a['layer']] ?? 1;
                $lb = $layerOrder[$b['layer']] ?? 1;
                if ($la !== $lb) {
                    return $la <=> $lb;
                }

                return ($a['z_index'] ?? 0) <=> ($b['z_index'] ?? 0);
            });
            foreach ($ordered as $element) {
                if (! ($element['visible'] ?? true)) {
                    continue;
                }
                $body .= $this->renderElement($element, $variables, $language, $tenantId);
            }
        }

        $bgOpacity = (float) ($design['background_opacity'] ?? 100);
        $bgLayer = $bgOpacity < 100
            ? '<div style="position:absolute;inset:0;background:rgba(255,255,255,'.(1 - $bgOpacity / 100).');pointer-events:none"></div>'
            : '';

        $title = e((string) ($design['name'] ?? 'Certificate Template'));

        return '<!doctype html><html lang="'.e($language).'"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>'.$title.'</title>'
            .'<style>'
            .'*{box-sizing:border-box}'
            .'body{margin:0;padding:16px;background:#f1f5f9;display:flex;justify-content:center;font-family:'.$fontFamily.';direction:'.$direction.'}'
            .'.cert-sheet{position:relative;width:'.$width.'mm;height:'.$height.'mm;overflow:hidden;background:#fff;'.$backgroundCss.'box-shadow:0 8px 30px rgba(15,23,42,.18);color:#111827}'
            .'.cert-sheet img{max-width:100%}'
            .'table.cert-table{border-collapse:collapse;width:100%;font-size:11pt}table.cert-table th,table.cert-table td{border:1px solid #94a3b8;padding:4px 8px;text-align:left}'
            .'@media print{body{padding:0;background:#fff}.cert-sheet{box-shadow:none;margin:0}}'
            .'@page{size:'.$width.'mm '.$height.'mm;margin:0}'
            .'</style></head><body><div class="cert-sheet">'.$bgLayer.$body.'</div></body></html>';
    }

    protected function renderDefaultDesign(array $variables, string $language, array $design, string $direction): string
    {
        $school = e((string) ($variables['school_name'] ?? 'School'));
        $address = e((string) ($variables['school_address'] ?? ''));
        $logo = ! empty($variables['school_logo'])
            ? '<img src="'.e((string) $variables['school_logo']).'" alt="Logo" style="max-height:74px;max-width:160px">'
            : '';
        $title = e((string) ($variables['certificate_title'] ?? 'Certificate'));
        $recipient = e((string) ($variables['recipient_name'] ?? 'Recipient'));
        $recipientBn = ($language === 'bn' && ! empty($variables['recipient_name_bn']))
            ? '<div style="font-size:18pt;margin-top:4px">'.e((string) $variables['recipient_name_bn']).'</div>'
            : '';
        $fieldRows = '';
        $fields = is_array($variables['fields'] ?? null) ? $variables['fields'] : [];
        $labels = is_array($variables['field_labels'] ?? null) ? $variables['field_labels'] : [];
        foreach ($fields as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $label = e((string) ($labels[$key] ?? Str::headline((string) $key)));
            $fieldRows .= '<tr><th style="width:38%;background:#f8fafc">'.$label.'</th><td>'.nl2br(e((string) $value)).'</td></tr>';
        }
        $fieldsTable = $fieldRows !== '' ? '<table class="cert-table" style="margin:18px auto 0;max-width:78%">'.$fieldRows.'</table>' : '';
        $seal = ! empty($variables['school_seal'])
            ? '<img src="'.e((string) $variables['school_seal']).'" alt="Seal" style="max-height:92px;max-width:92px;margin:0 20px">'
            : '';
        $signatureImg = ! empty($variables['authority_signature'])
            ? '<img src="'.e((string) $variables['authority_signature']).'" alt="Signature" style="max-height:48px;display:block;margin:0 auto 4px">'
            : '';
        $verifyUrl = (string) ($variables['verify_url'] ?? '');
        $qrData = (string) ($variables['qr_data'] ?? '');
        $qrValue = $qrData !== '' ? $qrData : $verifyUrl;
        $qr = $qrValue !== '' ? $this->pseudoQrSvg($qrValue, 86) : '';
        $authorityName = e((string) ($variables['authority_name'] ?? 'Issuing Authority'));
        $authorityDesignation = e((string) ($variables['authority_designation'] ?? 'Principal'));
        $issueDate = e((string) ($variables['issue_date_text'] ?? ($variables['issue_date'] ?? '')));
        $number = e((string) ($variables['certificate_number'] ?? ''));
        $certTitleStyle = 'font-size:30pt;letter-spacing:3px;margin:16px 0 4px;text-transform:uppercase;font-weight:700;color:#1e3a8a';
        $body = '<div style="position:absolute;inset:10mm;border:3px solid #1e3a8a;padding:14mm 12mm;text-align:center;display:flex;flex-direction:column;justify-content:space-between">'
            .'<div><div style="display:flex;align-items:center;justify-content:center;gap:16px">'.$logo.'<div><div style="font-size:22pt;font-weight:700">'.$school.'</div>'
            .($address !== '' ? '<div style="font-size:10pt;color:#475569;margin-top:4px">'.$address.'</div>' : '')
            .'</div></div></div>'
            .'<div><div style="font-size:12pt;letter-spacing:4px;color:#b45309;text-transform:uppercase">Certificate</div>'
            .'<div style="'.$certTitleStyle.'">'.$title.'</div>'
            .'<div style="font-size:13pt;color:#334155;margin-top:10px">This is to certify that</div>'
            .'<div style="font-size:28pt;font-weight:700;margin-top:8px;border-bottom:1px solid #94a3b8;display:inline-block;padding:0 28px 4px">'.$recipient.'</div>'
            .$recipientBn.$fieldsTable.'</div>'
            .'<div style="display:flex;justify-content:space-between;align-items:flex-end;margin-top:18px">'
            .'<div style="text-align:left;font-size:9pt;color:#475569">'.($number !== '' ? 'Certificate No: '.$number.'<br>' : '').($issueDate !== '' ? 'Date: '.$issueDate : '').'</div>'
            .'<div style="display:flex;align-items:flex-end">'.$seal.'<div style="min-width:170px">'.$signatureImg.'<div style="border-top:1px solid #334155;padding-top:5px;font-size:11pt;font-weight:600">'.$authorityName.'</div><div style="font-size:10pt;color:#475569">'.$authorityDesignation.'</div></div></div>'
            .'<div style="text-align:right">'.$qr.'</div>'
            .'</div></div>';

        return $body;
    }

    protected function renderElement(array $element, array $variables, string $language, ?string $tenantId): string
    {
        $x = (float) ($element['x'] ?? 0);
        $y = (float) ($element['y'] ?? 0);
        $w = (float) ($element['width'] ?? 40);
        $h = (float) ($element['height'] ?? 12);
        $rotation = (float) ($element['rotation'] ?? 0);
        $opacity = (float) ($element['opacity'] ?? 100);
        $z = (int) ($element['z_index'] ?? 0);
        $base = 'position:absolute;left:'.$x.'mm;top:'.$y.'mm;width:'.$w.'mm;height:'.$h.'mm;'
            .'transform:rotate('.$rotation.'deg);opacity:'.($opacity / 100).';z-index:'.$z.';';

        $type = $element['type'];
        if ($type === 'text') {
            $content = $this->localizedContent($element, $language);
            $text = nl2br(e($this->replaceVariables($content, $variables)));
            $style = $base
                .'font-family:'.e((string) ($element['font_family'] ?: 'inherit')).';'
                .'font-size:'.((float) ($element['font_size'] ?? 14)).'pt;'
                .'font-weight:'.e((string) ($element['font_weight'] ?? 'normal')).';'
                .'font-style:'.e((string) ($element['font_style'] ?? 'normal')).';'
                .'text-align:'.e((string) ($element['text_align'] ?? 'left')).';'
                .'letter-spacing:'.((float) ($element['letter_spacing'] ?? 0)).'px;'
                .'line-height:'.((float) ($element['line_height'] ?? 1.4)).';'
                .'color:'.e((string) ($element['color'] ?? '#111827')).';'
                .'overflow:hidden;';

            return '<div style="'.$style.'">'.$text.'</div>';
        }

        if ($type === 'image') {
            $sourceType = $element['source_type'] ?? 'custom';
            $url = $this->resolveImageSource($sourceType, $element, $variables);
            if ($sourceType === 'qr_code') {
                $qrValue = $url !== '' ? $url : (string) ($variables['verify_url'] ?? '');
                $svg = $this->pseudoQrSvg($qrValue, 140);

                return '<div style="'.$base.'display:flex;align-items:center;justify-content:center">'.$svg.'</div>';
            }
            if ($url === '') {
                return '<div style="'.$base.'border:1px dashed #cbd5e1;display:flex;align-items:center;justify-content:center;color:#94a3b8;font-size:9pt">'.e((string) ($element['alt'] ?? 'Image')).'</div>';
            }

            return '<div style="'.$base.'display:flex;align-items:center;justify-content:center">'
                .'<img src="'.e($url).'" alt="'.e((string) ($element['alt'] ?? '')).'" style="width:100%;height:100%;object-fit:'.e((string) ($element['object_fit'] ?? 'contain')).'"></div>';
        }

        if ($type === 'shape') {
            $shapeType = $element['shape_type'] ?? 'rectangle';
            $fill = $element['fill'] ?? null;
            $borderColor = $element['border_color'] ?? '#000000';
            $borderWidth = (float) ($element['border_width'] ?? 0);
            $style = $base.'border:'.$borderWidth.'px solid '.e((string) $borderColor).';';
            if ($fill) {
                $style .= 'background:'.e((string) $fill).';';
            }
            if ($shapeType === 'circle') {
                $style .= 'border-radius:50%;';
            } elseif ($shapeType === 'line') {
                $style .= 'height:0;border-width:0;border-top:'.$borderWidth.'px solid '.e((string) $borderColor).';';
            } elseif ($shapeType === 'border_frame') {
                $style .= 'border-style:double;border-width:'.max(3, $borderWidth).'px;';
            } elseif ($shapeType === 'decorative_border') {
                $style .= 'border-style:dashed;border-radius:'.(float) ($element['border_radius'] ?? 0).'mm;';
            } elseif ((float) ($element['border_radius'] ?? 0) > 0) {
                $style .= 'border-radius:'.(float) $element['border_radius'].'mm;';
            }

            return '<div style="'.$style.'"></div>';
        }

        if ($type === 'signature') {
            $signatoryName = (string) ($element['signatory_name'] ?? '');
            $designation = (string) ($element['designation'] ?? '');
            $signatureImage = $element['image_url'] ?? null;
            if (! empty($element['signature_id']) && $tenantId && Str::isUuid((string) $element['signature_id'])) {
                $asset = CertificateSignature::where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->find($element['signature_id']);
                if ($asset) {
                    $signatureImage = $asset->image_url ?: $signatureImage;
                    $signatoryName = $signatoryName !== '' ? $signatoryName : (string) $asset->signatory_name;
                    $designation = $designation !== '' ? $designation : (string) $asset->designation;
                }
            }
            $signatoryName = $signatoryName !== '' ? $signatoryName : (string) ($variables['authority_name'] ?? '');
            $designation = $designation !== '' ? $designation : (string) ($variables['authority_designation'] ?? '');
            $imageHtml = $signatureImage
                ? '<img src="'.e($signatureImage).'" alt="Signature" style="max-height:60%;max-width:80%;display:block;margin:0 auto 3px">'
                : '';
            $dateHtml = '';
            if (($element['show_date'] ?? true)) {
                $dateValue = ($element['date_mode'] ?? 'auto') === 'manual' || ($element['date_mode'] ?? 'auto') === 'fixed'
                    ? (string) ($element['date_value'] ?? '')
                    : (string) ($variables['issue_date_text'] ?? ($variables['issue_date'] ?? ''));
                $dateHtml = $dateValue !== '' ? '<div style="font-size:8pt;color:#475569">'.e($dateValue).'</div>' : '';
            }
            $nameHtml = ($element['show_name'] ?? true) && $signatoryName !== ''
                ? '<div style="border-top:1px solid #334155;padding-top:3px;font-size:10pt;font-weight:600">'.e($signatoryName).'</div>'
                : '';
            $designationHtml = ($element['show_designation'] ?? true) && $designation !== ''
                ? '<div style="font-size:9pt;color:#475569">'.e($designation).'</div>'
                : '';

            return '<div style="'.$base.'text-align:center;display:flex;flex-direction:column;justify-content:flex-end">'
                .$imageHtml.$nameHtml.$designationHtml.$dateHtml.'</div>';
        }

        if ($type === 'qr_code') {
            $configuredValue = trim((string) ($element['value'] ?? ''));
            if ($configuredValue === '' || $configuredValue === '{{verify_url}}') {
                $value = (string) ($variables['qr_data'] ?? $this->replaceVariables('{{verify_url}}', $variables));
            } else {
                $value = $this->replaceVariables($configuredValue, $variables);
            }
            $label = (string) ($element['label'] ?? '');
            $labelHtml = $label !== '' ? '<div style="font-size:8pt;text-align:center;margin-top:2px">'.e($this->replaceVariables($label, $variables)).'</div>' : '';

            return '<div style="'.$base.'display:flex;flex-direction:column;align-items:center;justify-content:center">'
                .$this->pseudoQrSvg($value, 120).$labelHtml.'</div>';
        }

        if ($type === 'barcode') {
            $value = $this->replaceVariables((string) ($element['value'] ?? '{{certificate_number}}'), $variables);
            $showText = (bool) ($element['show_text'] ?? true);
            $bars = '';
            $hash = str_split(preg_replace('/[^0-9a-f]/', '', strtolower(md5($value))) ?: md5($value));
            foreach ($hash as $index => $char) {
                $barWidth = 0.6 + (hexdec($char) % 4) * 0.45;
                $gap = 0.4 + ($index % 3) * 0.25;
                $bars .= '<span style="display:inline-block;width:'.$barWidth.'mm;height:100%;background:#111827;margin-right:'.$gap.'mm"></span>';
            }
            $textHtml = $showText ? '<div style="font-size:8pt;text-align:center;letter-spacing:1px">'.e($value).'</div>' : '';

            return '<div style="'.$base.'display:flex;flex-direction:column;justify-content:center">'
                .'<div style="height:65%;overflow:hidden;white-space:nowrap">'.$bars.'</div>'.$textHtml.'</div>';
        }

        if ($type === 'table') {
            $headers = is_array($element['headers'] ?? null) ? $element['headers'] : [];
            $rows = is_array($element['rows'] ?? null) ? $element['rows'] : [];
            $fieldKeys = is_array($element['field_keys'] ?? null) ? $element['field_keys'] : [];
            $fields = is_array($variables['fields'] ?? null) ? $variables['fields'] : [];
            if (($element['data_source'] ?? 'static') === 'fields' && $rows === [] && $fieldKeys !== []) {
                $row = [];
                foreach ($fieldKeys as $key) {
                    $row[] = $fields[$key] ?? '';
                }
                $rows = [$row];
            }
            $html = '<div style="'.$base.'overflow:hidden"><table class="cert-table">';
            if (($element['show_header'] ?? true) && $headers !== []) {
                $html .= '<thead><tr>';
                foreach ($headers as $header) {
                    $html .= '<th>'.e($this->replaceVariables((string) $header, $variables)).'</th>';
                }
                $html .= '</tr></thead>';
            }
            $html .= '<tbody>';
            foreach ($rows as $row) {
                $html .= '<tr>';
                foreach ((array) $row as $cell) {
                    $html .= '<td>'.nl2br(e($this->replaceVariables((string) $cell, $variables))).'</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody></table></div>';

            return $html;
        }

        // decoration
        $decorationType = $element['decoration_type'] ?? 'star';
        $color = e((string) ($element['color'] ?? '#b45309'));
        $text = (string) ($element['text'] ?? '');
        if ($decorationType === 'ribbon') {
            return '<div style="'.$base.'display:flex;align-items:center;justify-content:center">'
                .'<div style="background:'.$color.';color:#fff;padding:2mm 6mm;clip-path:polygon(0 0,100% 0,94% 50%,100% 100%,0 100%,6% 50%);font-weight:700">'
                .e($this->replaceVariables($text !== '' ? $text : 'CERTIFICATE', $variables)).'</div></div>';
        }
        if ($decorationType === 'seal') {
            $url = $element['image_url'] ?? ($variables['school_seal'] ?? '');
            if ($url) {
                return '<div style="'.$base.'display:flex;align-items:center;justify-content:center"><img src="'.e((string) $url).'" alt="Seal" style="max-width:100%;max-height:100%;object-fit:contain"></div>';
            }
        }
        if ($decorationType === 'custom' && ! empty($element['image_url'])) {
            return '<div style="'.$base.'display:flex;align-items:center;justify-content:center"><img src="'.e((string) $element['image_url']).'" alt="" style="max-width:100%;max-height:100%;object-fit:contain"></div>';
        }
        $symbol = $text !== '' ? $this->replaceVariables($text, $variables) : ($decorationType === 'star' ? '★' : '✦');

        return '<div style="'.$base.'display:flex;align-items:center;justify-content:center;color:'.$color.';font-size:24pt;line-height:1">'.e($symbol).'</div>';
    }

    protected function backgroundCss(array $design): string
    {
        $type = $design['background_type'] ?? 'solid';
        $color = (string) ($design['background_color'] ?? '#ffffff');
        if ($type === 'gradient') {
            $gradient = is_array($design['background_gradient'] ?? null) ? $design['background_gradient'] : [];
            $colors = array_values(array_filter((array) ($gradient['colors'] ?? ['#ffffff', '#e2e8f0']), fn ($c) => is_string($c) && $c !== ''));
            if (count($colors) < 2) {
                $colors = ['#ffffff', '#e2e8f0'];
            }
            $angle = (int) ($gradient['angle'] ?? 135);
            if (($gradient['type'] ?? 'linear') === 'radial') {
                return 'background:radial-gradient(circle,'.implode(',', array_map('e', $colors)).');';
            }

            return 'background:linear-gradient('.$angle.'deg,'.implode(',', array_map('e', $colors)).');';
        }
        if ($type === 'pattern') {
            $pattern = (string) ($design['background_pattern'] ?? 'dots');
            if ($pattern === 'stripes') {
                return 'background-color:'.e($color).';background-image:repeating-linear-gradient(45deg,rgba(15,23,42,.06) 0 2px,transparent 2px 12px);';
            }
            if ($pattern === 'grid') {
                return 'background-color:'.e($color).';background-image:linear-gradient(rgba(15,23,42,.06) 1px,transparent 1px),linear-gradient(90deg,rgba(15,23,42,.06) 1px,transparent 1px);background-size:8mm 8mm;';
            }

            return 'background-color:'.e($color).';background-image:radial-gradient(rgba(15,23,42,.08) 1px,transparent 1px);background-size:6mm 6mm;';
        }
        if ($type === 'image' && ! empty($design['background_image_url'])) {
            return 'background-color:'.e($color).';background-image:url('.e((string) $design['background_image_url']).');background-size:cover;background-position:center;';
        }

        return 'background:'.e($color).';';
    }

    protected function resolveImageSource(string $sourceType, array $element, array $variables): string
    {
        if (in_array($sourceType, ['logo', 'photo', 'signature', 'seal', 'background', 'decorative'], true)) {
            $map = [
                'logo' => 'school_logo',
                'photo' => 'recipient_photo',
                'signature' => 'authority_signature',
                'seal' => 'school_seal',
            ];
            if (isset($map[$sourceType]) && ! empty($variables[$map[$sourceType]])) {
                return (string) $variables[$map[$sourceType]];
            }
        }
        if ($sourceType === 'qr_code') {
            $qrValue = (string) ($variables['qr_data'] ?? '');
            if ($qrValue !== '') {
                return $qrValue;
            }

            return (string) ($element['image_url'] ?? $variables['verify_url'] ?? '');
        }

        return (string) ($element['image_url'] ?? '');
    }

    protected function localizedContent(array $element, string $language): string
    {
        $translations = is_array($element['content_translations'] ?? null) ? $element['content_translations'] : [];
        if (! empty($translations[$language])) {
            return (string) $translations[$language];
        }

        return (string) ($element['content'] ?? '');
    }

    protected function replaceVariables(string $text, array $variables): string
    {
        if ($text === '' || ! str_contains($text, '{{')) {
            return $text;
        }
        $flat = $variables;
        if (is_array($variables['fields'] ?? null)) {
            foreach ($variables['fields'] as $key => $value) {
                if (is_scalar($value) || $value === null) {
                    $flat[(string) $key] = (string) $value;
                }
            }
        }

        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/', function ($matches) use ($flat) {
            $key = $matches[1];
            if (array_key_exists($key, $flat) && (is_scalar($flat[$key]) || $flat[$key] === null)) {
                return (string) $flat[$key];
            }
            $segments = explode('.', $key);
            $value = $flat;
            foreach ($segments as $segment) {
                if (is_array($value) && array_key_exists($segment, $value)) {
                    $value = $value[$segment];
                } else {
                    return '';
                }
            }

            return is_scalar($value) || $value === null ? (string) $value : '';
        }, $text) ?? $text;
    }

    protected function pseudoQrSvg(string $value, int $size = 120): string
    {
        $hash = hash('sha256', $value !== '' ? $value : 'certificate');
        $matrix = 11;
        $cells = '';
        $cell = $size / $matrix;
        for ($row = 0; $row < $matrix; $row++) {
            for ($col = 0; $col < $matrix; $col++) {
                $index = ($row * $matrix + $col) % strlen($hash);
                $bit = hexdec($hash[$index]) % 2;
                $isFinder = ($row < 3 && $col < 3) || ($row < 3 && $col >= $matrix - 3) || ($row >= $matrix - 3 && $col < 3);
                if ($isFinder) {
                    $inner = ($row === 1 || $row === $matrix - 2 || $col === 1 || $col === $matrix - 2);
                    if (! $inner) {
                        $bit = 1;
                    }
                }
                if ($bit === 1) {
                    $cells .= '<rect x="'.round($col * $cell, 2).'" y="'.round($row * $cell, 2).'" width="'.round($cell, 2).'" height="'.round($cell, 2).'" fill="#111827"/>';
                }
            }
        }
        $title = e($value);

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$size.'" height="'.$size.'" viewBox="0 0 '.$size.' '.$size.'" role="img" aria-label="QR Code">'
            .'<title>'.$title.'</title><rect width="100%" height="100%" fill="#fff"/>'.$cells.'</svg>';
    }

    // ===== Payloads / normalization =====

    public function templatePayload(CertificateTemplate $template): array
    {
        $template->loadMissing('certificateType:id,name,code');
        $data = $template->toArray();
        $data['canvas_label'] = CertificateTemplate::CANVAS_SIZES[$template->canvas_size]['label'] ?? $template->canvas_size;
        $data['status_label'] = CertificateTemplate::STATUSES[$template->status] ?? $template->status;
        $data['certificate_type_name'] = $template->certificateType?->name;
        $data['languages'] = array_values((array) ($template->languages ?? []));
        $data['language_labels'] = array_map(
            fn ($lang) => CertificateTemplate::LANGUAGES[$lang] ?? $lang,
            $data['languages']
        );
        $data['elements'] = array_values((array) ($template->elements ?? []));
        $data['elements_count'] = count($data['elements']);
        $data['settings'] = array_merge($this->defaultTemplateSettings(), (array) ($template->settings ?? []));
        $data['width_mm'] = (float) $template->width_mm;
        $data['height_mm'] = (float) $template->height_mm;

        return $data;
    }

    public function versionPayload(CertificateTemplateVersion $version, bool $withSnapshot = false, ?int $currentVersion = null): array
    {
        $version->loadMissing('creator:id,name_en,name_bn,email');
        $data = [
            'id' => $version->id,
            'template_id' => $version->template_id,
            'version' => (int) $version->version,
            'change_notes' => $version->change_notes,
            'created_by' => $version->created_by,
            'created_by_name' => $version->creator?->name_en ?: ($version->creator?->name_bn ?: $version->creator?->email),
            'created_at' => $version->created_at?->toIso8601String(),
            'is_current' => $currentVersion !== null ? (int) $version->version === $currentVersion : null,
        ];
        if ($withSnapshot) {
            $data['snapshot'] = $version->snapshot;
        }

        return $data;
    }

    protected function designFromTemplate(CertificateTemplate $template): array
    {
        return [
            'name' => $template->name,
            'description' => $template->description,
            'certificate_type_id' => $template->certificate_type_id,
            'canvas_size' => $template->canvas_size,
            'width_mm' => (float) $template->width_mm,
            'height_mm' => (float) $template->height_mm,
            'background_type' => $template->background_type,
            'background_color' => $template->background_color,
            'background_gradient' => $template->background_gradient,
            'background_pattern' => $template->background_pattern,
            'background_image_url' => $template->background_image_url,
            'background_opacity' => $template->background_opacity !== null ? (float) $template->background_opacity : 100,
            'default_language' => $template->default_language,
            'languages' => array_values((array) ($template->languages ?? [$template->default_language])),
            'is_bilingual' => (bool) $template->is_bilingual,
            'bilingual_layout' => $template->bilingual_layout,
            'settings' => $template->settings ?? $this->defaultTemplateSettings(),
            'elements' => array_values((array) ($template->elements ?? [])),
        ];
    }

    protected function storeVersionSnapshot(CertificateTemplate $template, ?string $changeNotes, ?string $userId): CertificateTemplateVersion
    {
        $snapshot = array_merge($this->designFromTemplate($template), [
            'status' => $template->status,
        ]);

        return CertificateTemplateVersion::updateOrCreate(
            [
                'template_id' => $template->id,
                'version' => (int) $template->version,
            ],
            [
                'tenant_id' => $template->tenant_id,
                'snapshot' => $snapshot,
                'change_notes' => $changeNotes,
                'created_by' => $userId,
            ]
        );
    }

    protected function defaultTemplateSettings(): array
    {
        return [
            'zoom_guides' => true,
            'show_grid' => false,
            'show_rulers' => true,
            'snap_to_grid' => true,
            'grid_size_mm' => 5,
            'color_palette' => ['#1d4ed8', '#b45309', '#047857', '#b91c1c', '#111827'],
        ];
    }

    protected function resolveCertificateTypeId(string $tenantId, mixed $typeId): ?string
    {
        if ($typeId === null || $typeId === '') {
            return null;
        }
        $type = CertificateType::where('tenant_id', $tenantId)->find($typeId);
        if (! $type) {
            $this->fail('certificate_type_id', 'Certificate type not found in this school.');
        }

        return $type->id;
    }

    protected function resolveCanvasDimensions(string $canvasSize, array $data, ?CertificateTemplate $existing = null): array
    {
        $definition = CertificateTemplate::CANVAS_SIZES[$canvasSize];
        if ($canvasSize !== 'custom') {
            return [(float) $definition['width_mm'], (float) $definition['height_mm']];
        }
        $width = $data['width_mm'] ?? $existing?->width_mm ?? $definition['width_mm'] ?? 210;
        $height = $data['height_mm'] ?? $existing?->height_mm ?? $definition['height_mm'] ?? 297;
        $width = (float) $width;
        $height = (float) $height;
        if ($width < 20 || $width > 2000) {
            $this->fail('width_mm', 'Custom width must be between 20 and 2000 mm.');
        }
        if ($height < 20 || $height > 2000) {
            $this->fail('height_mm', 'Custom height must be between 20 and 2000 mm.');
        }

        return [$width, $height];
    }

    protected function resolveBackground(array $data): array
    {
        $type = $data['background_type'] ?? 'solid';
        if (! array_key_exists($type, CertificateTemplate::BACKGROUND_TYPES)) {
            $this->fail('background_type', 'Invalid background type selected.');
        }
        $opacity = $data['background_opacity'] ?? 100;
        $opacity = $opacity === null || $opacity === '' ? 100 : (float) $opacity;
        if ($opacity < 0 || $opacity > 100) {
            $this->fail('background_opacity', 'Background opacity must be between 0 and 100.');
        }
        $gradient = $this->normalizeGradient($data['background_gradient'] ?? null);
        if ($type === 'gradient' && $gradient === null) {
            $gradient = ['type' => 'linear', 'angle' => 135, 'colors' => ['#ffffff', '#e2e8f0']];
        }

        return [
            'background_type' => $type,
            'background_color' => $data['background_color'] ?? '#ffffff',
            'background_gradient' => $gradient,
            'background_pattern' => $type === 'pattern' ? ($data['background_pattern'] ?? 'dots') : ($data['background_pattern'] ?? null),
            'background_image_url' => $type === 'image' ? ($data['background_image_url'] ?? null) : ($data['background_image_url'] ?? null),
            'background_opacity' => $opacity,
        ];
    }

    protected function normalizeGradient(mixed $gradient): ?array
    {
        if ($gradient === null || $gradient === '') {
            return null;
        }
        if (! is_array($gradient)) {
            $this->fail('background_gradient', 'Gradient background must be a valid object.');
        }
        $colors = [];
        foreach ((array) ($gradient['colors'] ?? []) as $color) {
            $color = trim((string) $color);
            if ($color !== '') {
                $colors[] = $color;
            }
        }
        if (count($colors) < 2) {
            $this->fail('background_gradient', 'Gradient background requires at least two colors.');
        }

        return [
            'type' => in_array($gradient['type'] ?? 'linear', ['linear', 'radial'], true) ? ($gradient['type'] ?? 'linear') : 'linear',
            'angle' => (int) ($gradient['angle'] ?? 135),
            'colors' => array_values($colors),
        ];
    }

    protected function normalizeLanguages(mixed $languages, string $defaultLanguage, bool $isBilingual): array
    {
        $list = [];
        foreach ((array) $languages as $lang) {
            $code = strtolower(trim((string) $lang));
            if (array_key_exists($code, CertificateTemplate::LANGUAGES) && ! in_array($code, $list, true)) {
                $list[] = $code;
            }
        }
        if (! in_array($defaultLanguage, $list, true)) {
            array_unshift($list, $defaultLanguage);
        }
        if ($isBilingual && ! in_array($defaultLanguage === 'bn' ? 'en' : 'bn', $list, true)) {
            $list[] = $defaultLanguage === 'bn' ? 'en' : 'bn';
        }

        return array_values($list);
    }

    protected function normalizeBilingualLayout(mixed $layout, string $defaultLanguage, bool $isBilingual): array
    {
        $layout = is_array($layout) ? $layout : [];
        $secondary = $defaultLanguage === 'bn' ? 'en' : 'bn';

        return [
            'mode' => 'two_column',
            'left_language' => in_array($layout['left_language'] ?? $defaultLanguage, array_keys(CertificateTemplate::LANGUAGES), true)
                ? ($layout['left_language'] ?? $defaultLanguage)
                : $defaultLanguage,
            'right_language' => in_array($layout['right_language'] ?? $secondary, array_keys(CertificateTemplate::LANGUAGES), true)
                ? ($layout['right_language'] ?? $secondary)
                : $secondary,
            'divider' => (bool) ($layout['divider'] ?? true),
            'column_gap_mm' => (float) ($layout['column_gap_mm'] ?? 6),
            'enabled' => $isBilingual,
        ];
    }

    public function normalizeElements(mixed $elements): array
    {
        if (! is_array($elements)) {
            return [];
        }
        $normalized = [];
        $index = 0;
        foreach (array_values($elements) as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $type = (string) ($raw['type'] ?? 'text');
            if (! array_key_exists($type, CertificateTemplate::ELEMENT_TYPES)) {
                $this->fail('elements.'.$index.'.type', 'Invalid design element type.');
            }
            $elementKey = trim((string) ($raw['element_key'] ?? ($raw['id'] ?? '')));
            if ($elementKey === '') {
                $elementKey = 'el_'.($index + 1);
            }
            $layer = (string) ($raw['layer'] ?? 'content');
            if (! array_key_exists($layer, CertificateTemplate::LAYERS)) {
                $layer = 'content';
            }
            $common = [
                'element_key' => $elementKey,
                'type' => $type,
                'name' => isset($raw['name']) ? (string) $raw['name'] : (CertificateTemplate::ELEMENT_TYPES[$type] ?? $type),
                'layer' => $layer,
                'x' => (float) ($raw['x'] ?? 0),
                'y' => (float) ($raw['y'] ?? 0),
                'width' => (float) max(1, (float) ($raw['width'] ?? 40)),
                'height' => (float) max(1, (float) ($raw['height'] ?? 12)),
                'rotation' => (float) ($raw['rotation'] ?? 0),
                'opacity' => (float) min(100, max(0, (float) ($raw['opacity'] ?? 100))),
                'z_index' => (int) ($raw['z_index'] ?? $index),
                'locked' => (bool) ($raw['locked'] ?? false),
                'visible' => array_key_exists('visible', $raw) ? (bool) $raw['visible'] : true,
            ];

            $specific = match ($type) {
                'text' => [
                    'content' => (string) ($raw['content'] ?? ''),
                    'content_translations' => $this->normalizeTranslations($raw['content_translations'] ?? []),
                    'font_family' => isset($raw['font_family']) ? (string) $raw['font_family'] : null,
                    'font_size' => (float) ($raw['font_size'] ?? 14),
                    'font_weight' => in_array($raw['font_weight'] ?? 'normal', ['normal', 'bold'], true) ? ($raw['font_weight'] ?? 'normal') : 'normal',
                    'font_style' => in_array($raw['font_style'] ?? 'normal', ['normal', 'italic'], true) ? ($raw['font_style'] ?? 'normal') : 'normal',
                    'text_align' => in_array($raw['text_align'] ?? 'left', ['left', 'center', 'right', 'justify'], true) ? ($raw['text_align'] ?? 'left') : 'left',
                    'letter_spacing' => (float) ($raw['letter_spacing'] ?? 0),
                    'line_height' => (float) ($raw['line_height'] ?? 1.4),
                    'color' => (string) ($raw['color'] ?? '#111827'),
                    'text_shadow' => isset($raw['text_shadow']) ? (string) $raw['text_shadow'] : null,
                ],
                'image' => [
                    'source_type' => in_array($raw['source_type'] ?? 'custom', ['custom', 'logo', 'background', 'decorative', 'photo', 'seal', 'signature', 'qr_code'], true)
                        ? ($raw['source_type'] ?? 'custom')
                        : 'custom',
                    'image_url' => isset($raw['image_url']) ? (string) $raw['image_url'] : null,
                    'alt' => isset($raw['alt']) ? (string) $raw['alt'] : null,
                    'object_fit' => in_array($raw['object_fit'] ?? 'contain', ['contain', 'cover', 'fill'], true) ? ($raw['object_fit'] ?? 'contain') : 'contain',
                ],
                'shape' => [
                    'shape_type' => in_array($raw['shape_type'] ?? 'rectangle', ['rectangle', 'circle', 'line', 'border_frame', 'decorative_border'], true)
                        ? ($raw['shape_type'] ?? 'rectangle')
                        : 'rectangle',
                    'fill' => isset($raw['fill']) ? (string) $raw['fill'] : null,
                    'border_color' => (string) ($raw['border_color'] ?? '#000000'),
                    'border_width' => (float) ($raw['border_width'] ?? 0),
                    'border_radius' => (float) ($raw['border_radius'] ?? 0),
                ],
                'signature' => [
                    'signatory_name' => isset($raw['signatory_name']) ? (string) $raw['signatory_name'] : null,
                    'designation' => isset($raw['designation']) ? (string) $raw['designation'] : null,
                    'signature_type' => in_array($raw['signature_type'] ?? 'scanned', array_keys(CertificateSignature::SIGNATURE_TYPES), true)
                        ? ($raw['signature_type'] ?? 'scanned')
                        : 'scanned',
                    'image_url' => isset($raw['image_url']) ? (string) $raw['image_url'] : null,
                    'signature_id' => isset($raw['signature_id']) ? (string) $raw['signature_id'] : null,
                    'date_mode' => in_array($raw['date_mode'] ?? 'auto', ['auto', 'manual', 'fixed'], true) ? ($raw['date_mode'] ?? 'auto') : 'auto',
                    'date_value' => isset($raw['date_value']) ? (string) $raw['date_value'] : null,
                    'show_date' => array_key_exists('show_date', $raw) ? (bool) $raw['show_date'] : true,
                    'show_name' => array_key_exists('show_name', $raw) ? (bool) $raw['show_name'] : true,
                    'show_designation' => array_key_exists('show_designation', $raw) ? (bool) $raw['show_designation'] : true,
                ],
                'qr_code' => [
                    'value' => (string) ($raw['value'] ?? '{{verify_url}}'),
                    'label' => isset($raw['label']) ? (string) $raw['label'] : null,
                    'foreground' => (string) ($raw['foreground'] ?? '#111827'),
                    'background' => (string) ($raw['background'] ?? '#ffffff'),
                ],
                'barcode' => [
                    'value' => (string) ($raw['value'] ?? '{{certificate_number}}'),
                    'format' => in_array($raw['format'] ?? 'CODE128', ['CODE128', 'CODE39', 'EAN13'], true) ? ($raw['format'] ?? 'CODE128') : 'CODE128',
                    'show_text' => array_key_exists('show_text', $raw) ? (bool) $raw['show_text'] : true,
                ],
                'table' => [
                    'data_source' => in_array($raw['data_source'] ?? 'static', ['static', 'fields'], true) ? ($raw['data_source'] ?? 'static') : 'static',
                    'headers' => $this->stringList($raw['headers'] ?? []),
                    'rows' => $this->tableRows($raw['rows'] ?? []),
                    'field_keys' => $this->stringList($raw['field_keys'] ?? []),
                    'show_header' => array_key_exists('show_header', $raw) ? (bool) $raw['show_header'] : true,
                ],
                'decoration' => [
                    'decoration_type' => in_array($raw['decoration_type'] ?? 'star', ['star', 'ribbon', 'seal', 'custom'], true) ? ($raw['decoration_type'] ?? 'star') : 'star',
                    'image_url' => isset($raw['image_url']) ? (string) $raw['image_url'] : null,
                    'color' => (string) ($raw['color'] ?? '#b45309'),
                    'text' => isset($raw['text']) ? (string) $raw['text'] : null,
                ],
                default => [],
            };

            $normalized[] = array_merge($common, $specific);
            $index++;
        }

        return $normalized;
    }

    protected function normalizeTranslations(mixed $translations): array
    {
        if (! is_array($translations)) {
            return [];
        }
        $clean = [];
        foreach ($translations as $language => $text) {
            $code = strtolower(trim((string) $language));
            if (array_key_exists($code, CertificateTemplate::LANGUAGES)) {
                $clean[$code] = (string) $text;
            }
        }

        return $clean;
    }

    protected function stringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_map(fn ($value) => trim((string) $value), $values));
    }

    protected function tableRows(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }
        $clean = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $clean[] = array_values(array_map(fn ($cell) => trim((string) $cell), $row));
            } elseif (is_string($row) && trim($row) !== '') {
                $clean[] = array_map('trim', explode(',', $row));
            }
        }

        return $clean;
    }

    protected function compareElements(array $oldElements, array $newElements): array
    {
        $oldMap = [];
        foreach ($oldElements as $element) {
            if (is_array($element)) {
                $oldMap[(string) ($element['element_key'] ?? ($element['id'] ?? uniqid('old_', true)))] = $element;
            }
        }
        $newMap = [];
        foreach ($newElements as $element) {
            if (is_array($element)) {
                $newMap[(string) ($element['element_key'] ?? ($element['id'] ?? uniqid('new_', true)))] = $element;
            }
        }
        $added = array_values(array_diff(array_keys($newMap), array_keys($oldMap)));
        $removed = array_values(array_diff(array_keys($oldMap), array_keys($newMap)));
        $changed = [];
        foreach (array_intersect(array_keys($oldMap), array_keys($newMap)) as $key) {
            if (json_encode($oldMap[$key]) !== json_encode($newMap[$key])) {
                $changed[] = [
                    'element_key' => $key,
                    'old_type' => $oldMap[$key]['type'] ?? null,
                    'new_type' => $newMap[$key]['type'] ?? null,
                ];
            }
        }

        return [
            'added' => $added,
            'removed' => $removed,
            'changed' => $changed,
            'old_count' => count($oldElements),
            'new_count' => count($newElements),
        ];
    }
}
