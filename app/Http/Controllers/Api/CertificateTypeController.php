<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateType;
use App\Models\CertificateTypeField;
use App\Services\Certificate\CertificateTypeService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 1: Certificate Types & Custom Fields - five built-in certificate types (participation, achievement, merit, character, completion), custom certificate type builder with issuer/approval/fee/validity rules, and custom field management (text, multi-line, date, number, dropdown).')]
class CertificateTypeController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateTypeService $types
    ) {
    }

    protected function typeRules(bool $creating): array
    {
        return [
            'name' => $creating ? ['required', 'string', 'max:150'] : ['sometimes', 'required', 'string', 'max:150'],
            'code' => ['sometimes', 'nullable', 'string', 'max:60'],
            'description' => ['sometimes', 'nullable', 'string'],
            'purpose' => ['sometimes', 'nullable', 'string', 'max:255'],
            'issuer_mode' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateType::ISSUER_MODES))],
            'allowed_issuer_roles' => ['sometimes', 'nullable', 'array'],
            'allowed_issuer_roles.*' => ['string', 'max:60'],
            'approval_required' => ['sometimes', 'nullable', 'boolean'],
            'approver_roles' => ['sometimes', 'nullable', 'array'],
            'approver_roles.*' => ['string', 'max:60'],
            'fee_required' => ['sometimes', 'nullable', 'boolean'],
            'fee_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'validity_period_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:36500'],
            'default_template_id' => ['sometimes', 'nullable', 'uuid'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'fields' => $creating ? ['sometimes', 'nullable', 'array', 'max:100'] : ['prohibited'],
            'fields.*' => $creating ? ['array'] : ['array'],
            'fields.*.label' => $creating ? ['required', 'string', 'max:150'] : ['string', 'max:150'],
            'fields.*.field_key' => ['sometimes', 'nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_\-]+$/'],
            'fields.*.field_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTypeField::FIELD_TYPES))],
            'fields.*.options' => ['sometimes', 'nullable', 'array'],
            'fields.*.options.*' => ['string', 'max:150'],
            'fields.*.default_value' => ['sometimes', 'nullable', 'string', 'max:255'],
            'fields.*.placeholder' => ['sometimes', 'nullable', 'string', 'max:150'],
            'fields.*.help_text' => ['sometimes', 'nullable', 'string'],
            'fields.*.is_required' => ['sometimes', 'nullable', 'boolean'],
            'fields.*.sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'fields.*.is_active' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    protected function fieldRules(bool $creating): array
    {
        return [
            'field_key' => ['sometimes', 'nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_\-]+$/'],
            'label' => $creating ? ['required', 'string', 'max:150'] : ['sometimes', 'required', 'string', 'max:150'],
            'field_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTypeField::FIELD_TYPES))],
            'options' => ['sometimes', 'nullable', 'array'],
            'options.*' => ['string', 'max:150'],
            'default_value' => ['sometimes', 'nullable', 'string', 'max:255'],
            'placeholder' => ['sometimes', 'nullable', 'string', 'max:150'],
            'help_text' => ['sometimes', 'nullable', 'string'],
            'is_required' => ['sometimes', 'nullable', 'boolean'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->types->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'is_active' => ['sometimes', 'nullable', 'boolean'],
            'is_system' => ['sometimes', 'nullable', 'boolean'],
            'issuer_mode' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateType::ISSUER_MODES))],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->types->listTypes(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can create certificate types.')) {
            return $denied;
        }

        $validated = $request->validate($this->typeRules(true));

        return $this->attempt(
            fn () => $this->types->createType($request->user()->tenant_id, $validated, $request->user()),
            'Certificate type created.',
            201
        );
    }

    public function show(Request $request, string $type): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->types->showType($request->user()->tenant_id, $type));
    }

    public function update(Request $request, string $type): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can update certificate types.')) {
            return $denied;
        }

        $validated = $request->validate($this->typeRules(false));

        return $this->attempt(
            fn () => $this->types->updateType($request->user()->tenant_id, $type, $validated, $request->user()),
            'Certificate type updated.'
        );
    }

    public function destroy(Request $request, string $type): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can delete certificate types.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->types->deleteType($request->user()->tenant_id, $type),
            'Certificate type deleted.'
        );
    }

    public function fieldsIndex(Request $request, string $type): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->types->listFields($request->user()->tenant_id, $type));
    }

    public function fieldStore(Request $request, string $type): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can add custom fields.')) {
            return $denied;
        }

        $validated = $request->validate($this->fieldRules(true));

        return $this->attempt(
            fn () => $this->types->createField($request->user()->tenant_id, $type, $validated),
            'Custom field added.',
            201
        );
    }

    public function fieldUpdate(Request $request, string $type, string $field): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can update custom fields.')) {
            return $denied;
        }

        $validated = $request->validate($this->fieldRules(false));

        return $this->attempt(
            fn () => $this->types->updateField($request->user()->tenant_id, $type, $field, $validated),
            'Custom field updated.'
        );
    }

    public function fieldDestroy(Request $request, string $type, string $field): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can delete custom fields.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->types->deleteField($request->user()->tenant_id, $type, $field),
            'Custom field deleted.'
        );
    }
}
