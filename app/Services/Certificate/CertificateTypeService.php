<?php

namespace App\Services\Certificate;

use App\Models\CertificateTemplate;
use App\Models\CertificateType;
use App\Models\CertificateTypeField;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateHelpers;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class CertificateTypeService
{
    use CertificateHelpers;

    public function meta(string $tenantId): array
    {
        $this->ensureDefaultTypes($tenantId);

        return [
            'issuer_modes' => CertificateType::ISSUER_MODES,
            'field_types' => CertificateTypeField::FIELD_TYPES,
            'default_types' => array_map(fn ($key, $def) => [
                'system_key' => $key,
                'name' => $def['name'],
                'code' => $def['code'],
            ], array_keys(CertificateType::DEFAULT_TYPES), array_values(CertificateType::DEFAULT_TYPES)),
            'roles' => [
                'super_admin', 'tenant_admin', 'school_admin', 'principal', 'vice_principal',
                'admin', 'teacher', 'class_teacher', 'exam_controller', 'hr_manager',
                'event_coordinator', 'staff',
            ],
            'counts' => [
                'types' => CertificateType::where('tenant_id', $tenantId)->count(),
                'custom_types' => CertificateType::where('tenant_id', $tenantId)->where('is_system', false)->count(),
                'templates' => CertificateTemplate::where('tenant_id', $tenantId)->count(),
            ],
        ];
    }

    public function ensureDefaultTypes(string $tenantId): void
    {
        foreach (CertificateType::DEFAULT_TYPES as $systemKey => $definition) {
            $exists = CertificateType::where('tenant_id', $tenantId)
                ->where('system_key', $systemKey)
                ->exists();
            if ($exists) {
                continue;
            }

            $code = $this->certificateUniqueCode($tenantId, $definition['code']);
            $type = CertificateType::create([
                'tenant_id' => $tenantId,
                'name' => $definition['name'],
                'code' => $code,
                'system_key' => $systemKey,
                'description' => $definition['description'],
                'purpose' => $definition['purpose'],
                'issuer_mode' => $definition['issuer_mode'],
                'allowed_issuer_roles' => $definition['allowed_issuer_roles'],
                'approval_required' => $definition['approval_required'],
                'approver_roles' => $definition['approver_roles'],
                'fee_required' => $definition['fee_required'],
                'fee_amount' => $definition['fee_amount'],
                'validity_period_days' => $definition['validity_period_days'],
                'metadata' => null,
                'is_system' => true,
                'is_active' => true,
                'sort_order' => array_search($systemKey, array_keys(CertificateType::DEFAULT_TYPES), true) + 1,
            ]);

            $order = 1;
            foreach ($definition['fields'] as $field) {
                CertificateTypeField::create([
                    'tenant_id' => $tenantId,
                    'certificate_type_id' => $type->id,
                    'field_key' => $field['field_key'],
                    'label' => $field['label'],
                    'field_type' => $field['field_type'],
                    'options' => $field['options'] ?? null,
                    'default_value' => $field['default_value'] ?? null,
                    'placeholder' => $field['placeholder'] ?? null,
                    'help_text' => $field['help_text'] ?? null,
                    'is_required' => $field['is_required'] ?? false,
                    'sort_order' => $field['sort_order'] ?? $order,
                    'is_active' => true,
                ]);
                $order++;
            }
        }
    }

    public function listTypes(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->ensureDefaultTypes($tenantId);

        $query = CertificateType::where('tenant_id', $tenantId)
            ->withCount(['fields', 'templates'])
            ->with(['defaultTemplate:id,name']);

        if (isset($filters['is_active']) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['issuer_mode'])) {
            $query->where('issuer_mode', $filters['issuer_mode']);
        }
        if (isset($filters['is_system']) && $filters['is_system'] !== null && $filters['is_system'] !== '') {
            $query->where('is_system', filter_var($filters['is_system'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('name', 'ilike', '%'.$search.'%')
                    ->orWhere('code', 'ilike', '%'.$search.'%')
                    ->orWhere('description', 'ilike', '%'.$search.'%')
                    ->orWhere('purpose', 'ilike', '%'.$search.'%');
            });
        }

        $paginator = $query->orderBy('sort_order')->orderBy('name')->paginate($perPage);
        $paginator->getCollection()->transform(function (CertificateType $type) {
            $payload = $this->typePayload($type);
            $payload['fields_count'] = (int) ($type->fields_count ?? 0);
            $payload['templates_count'] = (int) ($type->templates_count ?? 0);

            return $payload;
        });

        return $paginator;
    }

    public function createType(string $tenantId, array $data, User $actor): array
    {
        $this->ensureDefaultTypes($tenantId);

        $issuerMode = $data['issuer_mode'] ?? 'admin_only';
        if (! array_key_exists($issuerMode, CertificateType::ISSUER_MODES)) {
            $this->fail('issuer_mode', 'Invalid issuer mode selected.');
        }

        $feeRequired = (bool) ($data['fee_required'] ?? false);
        $feeAmount = $data['fee_amount'] ?? null;
        if ($feeRequired && ($feeAmount === null || $feeAmount === '')) {
            $this->fail('fee_amount', 'Fee amount is required when fee is enabled.');
        }
        if (! $feeRequired) {
            $feeAmount = null;
        }

        $approvalRequired = (bool) ($data['approval_required'] ?? false);
        $defaultTemplateId = $this->resolveDefaultTemplateId($tenantId, $data['default_template_id'] ?? null);

        $codeSeed = ! empty($data['code']) ? $data['code'] : $data['name'];
        $code = $this->certificateUniqueCode($tenantId, $this->certificateCodeSeed($codeSeed));

        $type = CertificateType::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'code' => $code,
            'system_key' => null,
            'description' => $data['description'] ?? null,
            'purpose' => $data['purpose'] ?? null,
            'issuer_mode' => $issuerMode,
            'allowed_issuer_roles' => $this->certificateNormalizeRoles($data['allowed_issuer_roles'] ?? []),
            'approval_required' => $approvalRequired,
            'approver_roles' => $this->certificateNormalizeRoles($data['approver_roles'] ?? []),
            'fee_required' => $feeRequired,
            'fee_amount' => $feeAmount,
            'validity_period_days' => isset($data['validity_period_days']) && $data['validity_period_days'] !== null
                ? (int) $data['validity_period_days']
                : null,
            'default_template_id' => $defaultTemplateId,
            'metadata' => $data['metadata'] ?? null,
            'is_system' => false,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'sort_order' => isset($data['sort_order'])
                ? (int) $data['sort_order']
                : ((int) CertificateType::where('tenant_id', $tenantId)->max('sort_order') + 1),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        if (! empty($data['fields']) && is_array($data['fields'])) {
            foreach (array_values($data['fields']) as $index => $fieldData) {
                $this->createField($tenantId, $type->id, array_merge(
                    ['sort_order' => $index + 1],
                    $fieldData
                ));
            }
        }

        return $this->showType($tenantId, $type->id);
    }

    public function showType(string $tenantId, string $id): array
    {
        $this->ensureDefaultTypes($tenantId);
        $type = $this->findCertificateType($tenantId, $id);
        $type->load(['fields', 'defaultTemplate:id,name,status,canvas_size']);
        $type->loadCount(['templates']);

        $payload = $this->typePayload($type);
        $payload['default_template'] = $type->defaultTemplate ? [
            'id' => $type->defaultTemplate->id,
            'name' => $type->defaultTemplate->name,
            'status' => $type->defaultTemplate->status,
            'canvas_size' => $type->defaultTemplate->canvas_size,
        ] : null;
        $payload['fields'] = $type->fields->map(fn (CertificateTypeField $field) => $this->fieldPayload($field))->values()->all();
        $payload['fields_count'] = $type->fields->count();
        $payload['templates_count'] = (int) ($type->templates_count ?? 0);

        return $payload;
    }

    public function updateType(string $tenantId, string $id, array $data, User $actor): array
    {
        $this->ensureDefaultTypes($tenantId);
        $type = $this->findCertificateType($tenantId, $id);

        $issuerMode = $data['issuer_mode'] ?? $type->issuer_mode;
        if (! array_key_exists($issuerMode, CertificateType::ISSUER_MODES)) {
            $this->fail('issuer_mode', 'Invalid issuer mode selected.');
        }

        $feeRequired = array_key_exists('fee_required', $data) ? (bool) $data['fee_required'] : (bool) $type->fee_required;
        $feeAmount = array_key_exists('fee_amount', $data) ? $data['fee_amount'] : $type->fee_amount;
        if ($feeRequired && ($feeAmount === null || $feeAmount === '')) {
            $this->fail('fee_amount', 'Fee amount is required when fee is enabled.');
        }
        if (! $feeRequired) {
            $feeAmount = null;
        }

        $updates = [
            'name' => $data['name'] ?? $type->name,
            'description' => array_key_exists('description', $data) ? $data['description'] : $type->description,
            'purpose' => array_key_exists('purpose', $data) ? $data['purpose'] : $type->purpose,
            'issuer_mode' => $issuerMode,
            'approval_required' => array_key_exists('approval_required', $data) ? (bool) $data['approval_required'] : (bool) $type->approval_required,
            'fee_required' => $feeRequired,
            'fee_amount' => $feeAmount,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $type->is_active,
            'updated_by' => $actor->id,
        ];

        if (array_key_exists('allowed_issuer_roles', $data)) {
            $updates['allowed_issuer_roles'] = $this->certificateNormalizeRoles($data['allowed_issuer_roles']);
        }
        if (array_key_exists('approver_roles', $data)) {
            $updates['approver_roles'] = $this->certificateNormalizeRoles($data['approver_roles']);
        }
        if (array_key_exists('validity_period_days', $data)) {
            $updates['validity_period_days'] = $data['validity_period_days'] !== null ? (int) $data['validity_period_days'] : null;
        }
        if (array_key_exists('default_template_id', $data)) {
            $updates['default_template_id'] = $this->resolveDefaultTemplateId($tenantId, $data['default_template_id']);
        }
        if (array_key_exists('metadata', $data)) {
            $updates['metadata'] = $data['metadata'];
        }
        if (array_key_exists('sort_order', $data)) {
            $updates['sort_order'] = (int) $data['sort_order'];
        }
        if (! empty($data['code'])) {
            $seed = $this->certificateCodeSeed($data['code']);
            $updates['code'] = $this->certificateUniqueCode($tenantId, $seed, $type->id);
        }

        $type->update($updates);

        return $this->showType($tenantId, $type->id);
    }

    public function deleteType(string $tenantId, string $id): array
    {
        $this->ensureDefaultTypes($tenantId);
        $type = $this->findCertificateType($tenantId, $id);
        if ($type->is_system) {
            $this->fail('type', 'Built-in certificate types cannot be deleted.');
        }

        $type->delete();

        return [
            'deleted' => true,
            'id' => $id,
        ];
    }

    // ===== Custom Fields =====

    public function listFields(string $tenantId, string $typeId): array
    {
        $this->ensureDefaultTypes($tenantId);
        $type = $this->findCertificateType($tenantId, $typeId);
        $type->load('fields');

        return $type->fields->map(fn (CertificateTypeField $field) => $this->fieldPayload($field))->values()->all();
    }

    public function createField(string $tenantId, string $typeId, array $data): array
    {
        $this->ensureDefaultTypes($tenantId);
        $type = $this->findCertificateType($tenantId, $typeId);

        $fieldType = $data['field_type'] ?? 'text';
        if (! array_key_exists($fieldType, CertificateTypeField::FIELD_TYPES)) {
            $this->fail('field_type', 'Invalid field type selected.');
        }

        $explicitKey = ! empty($data['field_key']);
        $key = $this->normalizeFieldKey($explicitKey ? $data['field_key'] : $data['label']);
        if ($explicitKey) {
            $exists = CertificateTypeField::where('tenant_id', $tenantId)
                ->where('certificate_type_id', $type->id)
                ->where('field_key', $key)
                ->exists();
            if ($exists) {
                $this->fail('field_key', 'This field key already exists for the certificate type.');
            }
        } else {
            $key = $this->uniqueFieldKey($tenantId, $type->id, $key);
        }

        $options = $this->normalizeFieldOptions($fieldType, $data['options'] ?? null);

        $field = CertificateTypeField::create([
            'tenant_id' => $tenantId,
            'certificate_type_id' => $type->id,
            'field_key' => $key,
            'label' => $data['label'],
            'field_type' => $fieldType,
            'options' => $options,
            'default_value' => isset($data['default_value']) ? (string) $data['default_value'] : null,
            'placeholder' => $data['placeholder'] ?? null,
            'help_text' => $data['help_text'] ?? null,
            'is_required' => (bool) ($data['is_required'] ?? false),
            'sort_order' => isset($data['sort_order'])
                ? (int) $data['sort_order']
                : ((int) CertificateTypeField::where('certificate_type_id', $type->id)->max('sort_order') + 1),
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ]);

        return $this->fieldPayload($field);
    }

    public function updateField(string $tenantId, string $typeId, string $fieldId, array $data): array
    {
        $this->ensureDefaultTypes($tenantId);
        $this->findCertificateType($tenantId, $typeId);
        $field = $this->findCertificateTypeField($tenantId, $typeId, $fieldId);

        $fieldType = $data['field_type'] ?? $field->field_type;
        if (! array_key_exists($fieldType, CertificateTypeField::FIELD_TYPES)) {
            $this->fail('field_type', 'Invalid field type selected.');
        }

        $key = $field->field_key;
        if (! empty($data['field_key'])) {
            $key = $this->normalizeFieldKey($data['field_key']);
            $exists = CertificateTypeField::where('tenant_id', $tenantId)
                ->where('certificate_type_id', $typeId)
                ->where('field_key', $key)
                ->where('id', '!=', $field->id)
                ->exists();
            if ($exists) {
                $this->fail('field_key', 'This field key already exists for the certificate type.');
            }
        }

        $optionsInput = array_key_exists('options', $data) ? $data['options'] : $field->options;
        $options = $this->normalizeFieldOptions($fieldType, $optionsInput);

        $field->update([
            'field_key' => $key,
            'label' => $data['label'] ?? $field->label,
            'field_type' => $fieldType,
            'options' => $options,
            'default_value' => array_key_exists('default_value', $data)
                ? ($data['default_value'] !== null ? (string) $data['default_value'] : null)
                : $field->default_value,
            'placeholder' => array_key_exists('placeholder', $data) ? $data['placeholder'] : $field->placeholder,
            'help_text' => array_key_exists('help_text', $data) ? $data['help_text'] : $field->help_text,
            'is_required' => array_key_exists('is_required', $data) ? (bool) $data['is_required'] : (bool) $field->is_required,
            'sort_order' => array_key_exists('sort_order', $data) ? (int) $data['sort_order'] : (int) $field->sort_order,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $field->is_active,
        ]);

        return $this->fieldPayload($field->fresh());
    }

    public function deleteField(string $tenantId, string $typeId, string $fieldId): array
    {
        $this->ensureDefaultTypes($tenantId);
        $this->findCertificateType($tenantId, $typeId);
        $field = $this->findCertificateTypeField($tenantId, $typeId, $fieldId);
        $field->delete();

        return [
            'deleted' => true,
            'id' => $fieldId,
        ];
    }

    // ===== Payloads =====

    public function typePayload(CertificateType $type): array
    {
        $type->loadMissing(['defaultTemplate:id,name']);

        $data = $type->toArray();
        $data['issuer_mode_label'] = CertificateType::ISSUER_MODES[$type->issuer_mode] ?? $type->issuer_mode;
        $data['allowed_issuer_roles'] = array_values((array) ($type->allowed_issuer_roles ?? []));
        $data['approver_roles'] = array_values((array) ($type->approver_roles ?? []));
        $data['is_custom'] = ! $type->is_system;
        $data['fee_amount'] = $type->fee_amount !== null ? (float) $type->fee_amount : null;
        $data['default_template_name'] = $type->defaultTemplate?->name;

        return $data;
    }

    public function fieldPayload(CertificateTypeField $field): array
    {
        $data = $field->toArray();
        $data['field_type_label'] = CertificateTypeField::FIELD_TYPES[$field->field_type] ?? $field->field_type;
        $data['options'] = array_values((array) ($field->options ?? []));

        return $data;
    }

    // ===== Internal helpers =====

    protected function resolveDefaultTemplateId(string $tenantId, mixed $templateId): ?string
    {
        if ($templateId === null || $templateId === '') {
            return null;
        }
        $template = CertificateTemplate::where('tenant_id', $tenantId)->find($templateId);
        if (! $template) {
            $this->fail('default_template_id', 'Default template not found in this school.');
        }

        return $template->id;
    }

    protected function normalizeFieldKey(string $value): string
    {
        $key = Str::lower(Str::slug(trim($value), '_'));
        $key = preg_replace('/[^a-z0-9_]/', '', $key);

        return $key !== '' ? $key : 'field';
    }

    protected function uniqueFieldKey(string $tenantId, string $typeId, string $base): string
    {
        $candidate = $base;
        $suffix = 2;
        while (CertificateTypeField::where('tenant_id', $tenantId)
            ->where('certificate_type_id', $typeId)
            ->where('field_key', $candidate)
            ->exists()) {
            $candidate = $base.'_'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    protected function normalizeFieldOptions(string $fieldType, mixed $options): ?array
    {
        if ($fieldType !== 'dropdown') {
            return null;
        }
        $list = is_array($options) ? $options : (is_string($options) ? explode(',', $options) : []);
        $clean = [];
        foreach ($list as $option) {
            $label = trim((string) $option);
            if ($label !== '' && ! in_array($label, $clean, true)) {
                $clean[] = $label;
            }
        }
        if ($clean === []) {
            $this->fail('options', 'Options are required for dropdown fields.');
        }

        return array_values($clean);
    }
}
