<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateNumberFormat;
use App\Services\Certificate\CertificateNumberService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 2: Certificate Issue - Unique Certificate Number Management, numbering formats, sequence reset (annual/manual/global/per-type), reserved serial ranges, used serial log, last-used number and lookup by certificate number.')]
class CertificateNumberController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateNumberService $numbers
    ) {
    }

    protected function formatRules(bool $creating): array
    {
        $nameRule = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$nameRule, 'string', 'max:120'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'format_type' => [$creating ? 'required' : 'sometimes', Rule::in(array_keys(CertificateNumberFormat::FORMAT_TYPES))],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:40'],
            'separator' => ['sometimes', 'nullable', 'string', 'max:5'],
            'include_year' => ['sometimes', 'boolean'],
            'include_type_code' => ['sometimes', 'boolean'],
            'custom_pattern' => ['sometimes', 'nullable', 'string', 'max:180'],
            'sequence_scope' => ['sometimes', Rule::in(array_keys(CertificateNumberFormat::SEQUENCE_SCOPES))],
            'padding' => ['sometimes', 'integer', Rule::in(CertificateNumberFormat::PADDING_OPTIONS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can access certificate number management.')) {
            return $denied;
        }

        return $this->success($this->numbers->meta($request->user()->tenant_id));
    }

    public function formatsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can view certificate number formats.')) {
            return $denied;
        }

        $validated = $request->validate([
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->numbers->listFormats(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function formatStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can create certificate number formats.')) {
            return $denied;
        }

        $validated = $request->validate($this->formatRules(true));

        return $this->attempt(
            fn () => $this->numbers->createFormat($request->user()->tenant_id, $validated, $request->user()),
            'Certificate number format created.',
            201
        );
    }

    public function formatShow(Request $request, string $format): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can view certificate number formats.')) {
            return $denied;
        }

        return $this->success($this->numbers->showFormat($request->user()->tenant_id, $format));
    }

    public function formatUpdate(Request $request, string $format): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can update certificate number formats.')) {
            return $denied;
        }

        $validated = $request->validate($this->formatRules(false));

        return $this->attempt(
            fn () => $this->numbers->updateFormat($request->user()->tenant_id, $format, $validated, $request->user()),
            'Certificate number format updated.'
        );
    }

    public function formatDestroy(Request $request, string $format): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can delete certificate number formats.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->numbers->deleteFormat($request->user()->tenant_id, $format),
            'Certificate number format deleted.'
        );
    }

    public function setDefault(Request $request, string $format): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can set the default certificate number format.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->numbers->setDefaultFormat($request->user()->tenant_id, $format, $request->user()),
            'Default certificate number format updated.'
        );
    }

    public function preview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can preview certificate number formats.')) {
            return $denied;
        }

        $validated = $request->validate([
            'format_type' => ['sometimes', Rule::in(array_keys(CertificateNumberFormat::FORMAT_TYPES))],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:40'],
            'separator' => ['sometimes', 'nullable', 'string', 'max:5'],
            'include_year' => ['sometimes', 'boolean'],
            'include_type_code' => ['sometimes', 'boolean'],
            'custom_pattern' => ['sometimes', 'nullable', 'string', 'max:180'],
            'sequence_scope' => ['sometimes', Rule::in(array_keys(CertificateNumberFormat::SEQUENCE_SCOPES))],
            'padding' => ['sometimes', 'integer', Rule::in(CertificateNumberFormat::PADDING_OPTIONS)],
            'sequence' => ['sometimes', 'integer', 'min:1', 'max:999999999'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
        ]);

        return $this->attempt(
            fn () => $this->numbers->previewFormat($request->user()->tenant_id, $validated)
        );
    }

    public function sequences(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can view certificate number sequences.')) {
            return $denied;
        }

        $validated = $request->validate([
            'format_id' => ['sometimes', 'nullable', 'uuid'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->numbers->listSequences(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function reset(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can reset certificate number sequences.')) {
            return $denied;
        }

        $validated = $request->validate([
            'format_id' => ['required', 'uuid'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return $this->attempt(
            fn () => $this->numbers->resetSequence(
                $request->user()->tenant_id,
                $validated['format_id'],
                $validated,
                $request->user()
            ),
            'Certificate number sequence reset.'
        );
    }

    public function resetHistory(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can view certificate number reset history.')) {
            return $denied;
        }

        $validated = $request->validate([
            'format_id' => ['sometimes', 'nullable', 'uuid'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'reset_type' => ['sometimes', 'nullable', 'string', 'max:30'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->numbers->resetHistory(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function reservedIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can view reserved certificate number ranges.')) {
            return $denied;
        }

        $validated = $request->validate([
            'format_id' => ['sometimes', 'nullable', 'uuid'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->numbers->listReservedRanges(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    protected function reservedRules(bool $creating): array
    {
        return [
            'format_id' => ['sometimes', 'nullable', 'uuid'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:40'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'range_start' => [$creating ? 'required' : 'sometimes', 'integer', 'min:1'],
            'range_end' => [$creating ? 'required' : 'sometimes', 'integer', 'min:1'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function reservedStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can create reserved certificate number ranges.')) {
            return $denied;
        }

        $validated = $request->validate($this->reservedRules(true));

        return $this->attempt(
            fn () => $this->numbers->createReservedRange($request->user()->tenant_id, $validated, $request->user()),
            'Reserved certificate number range created.',
            201
        );
    }

    public function reservedUpdate(Request $request, string $range): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can update reserved certificate number ranges.')) {
            return $denied;
        }

        $validated = $request->validate($this->reservedRules(false));

        return $this->attempt(
            fn () => $this->numbers->updateReservedRange($request->user()->tenant_id, $range, $validated, $request->user()),
            'Reserved certificate number range updated.'
        );
    }

    public function reservedDestroy(Request $request, string $range): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can delete reserved certificate number ranges.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->numbers->deleteReservedRange($request->user()->tenant_id, $range),
            'Reserved certificate number range deleted.'
        );
    }

    public function serials(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can view used certificate serial numbers.')) {
            return $denied;
        }

        $validated = $request->validate([
            'format_id' => ['sometimes', 'nullable', 'uuid'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', 'string', 'max:30'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->numbers->listSerials(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function lastUsed(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can view last used certificate numbers.')) {
            return $denied;
        }

        $validated = $request->validate([
            'format_id' => ['sometimes', 'nullable', 'uuid'],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        return $this->success($this->numbers->lastUsed($request->user()->tenant_id, $validated));
    }

    public function lookup(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can look up certificate numbers.')) {
            return $denied;
        }

        $validated = $request->validate([
            'number' => ['required', 'string', 'max:120'],
        ]);

        return $this->success($this->numbers->lookupNumber($request->user()->tenant_id, $validated['number']));
    }
}
