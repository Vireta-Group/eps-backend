<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateLogo;
use App\Models\CertificateSeal;
use App\Models\CertificateSignature;
use App\Services\Certificate\CertificateAssetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 1: Certificate Logo, Signature & Seal Library - logo types (main, mono, emblem, seal, co-branded, custom) with position/size/transparency/default handling, encrypted scanned/digital-drawn signatures with integrity hash, tamper verification and authorized user control, and digital seal/stamp with rotation, transparency, embossed effect and integrity verification.')]
class CertificateAssetController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateAssetService $assets
    ) {
    }

    protected function logoRules(bool $creating): array
    {
        return [
            'name' => $creating ? ['required', 'string', 'max:150'] : ['sometimes', 'required', 'string', 'max:150'],
            'logo_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateLogo::LOGO_TYPES))],
            'image_url' => $creating ? ['required', 'string', 'max:2048'] : ['sometimes', 'required', 'string', 'max:2048'],
            'alt_text' => ['sometimes', 'nullable', 'string', 'max:255'],
            'width_mm' => ['sometimes', 'nullable', 'numeric', 'min:0.1', 'max:1000'],
            'height_mm' => ['sometimes', 'nullable', 'numeric', 'min:0.1', 'max:1000'],
            'position' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateLogo::POSITIONS))],
            'custom_position' => ['sometimes', 'nullable', 'array'],
            'transparency' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'is_default' => ['sometimes', 'nullable', 'boolean'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    protected function signatureRules(bool $creating): array
    {
        return [
            'signatory_name' => $creating ? ['required', 'string', 'max:150'] : ['sometimes', 'required', 'string', 'max:150'],
            'designation' => $creating ? ['required', 'string', 'max:150'] : ['sometimes', 'required', 'string', 'max:150'],
            'signature_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateSignature::SIGNATURE_TYPES))],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'signature_data' => ['sometimes', 'nullable', 'string', 'max:2000000'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'is_default' => ['sometimes', 'nullable', 'boolean'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
            'authorized_user_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    protected function sealRules(bool $creating): array
    {
        return [
            'name' => $creating ? ['required', 'string', 'max:150'] : ['sometimes', 'required', 'string', 'max:150'],
            'seal_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateSeal::SEAL_TYPES))],
            'image_url' => $creating ? ['required', 'string', 'max:2048'] : ['sometimes', 'required', 'string', 'max:2048'],
            'default_position' => ['sometimes', 'nullable', 'array'],
            'rotation' => ['sometimes', 'nullable', 'numeric', 'min:-360', 'max:360'],
            'transparency' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'embossed' => ['sometimes', 'nullable', 'boolean'],
            'is_default' => ['sometimes', 'nullable', 'boolean'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->assets->meta($request->user()->tenant_id));
    }

    // ===== Logos =====

    public function logosIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'logo_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateLogo::LOGO_TYPES))],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
            'is_default' => ['sometimes', 'nullable', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->assets->listLogos(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function logoStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can upload certificate logos.')) {
            return $denied;
        }

        $validated = $request->validate($this->logoRules(true));

        return $this->attempt(
            fn () => $this->assets->createLogo($request->user()->tenant_id, $validated, $request->user()),
            'Certificate logo uploaded.',
            201
        );
    }

    public function logoShow(Request $request, string $logo): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->assets->showLogo($request->user()->tenant_id, $logo));
    }

    public function logoUpdate(Request $request, string $logo): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can update certificate logos.')) {
            return $denied;
        }

        $validated = $request->validate($this->logoRules(false));

        return $this->attempt(
            fn () => $this->assets->updateLogo($request->user()->tenant_id, $logo, $validated, $request->user()),
            'Certificate logo updated.'
        );
    }

    public function logoDestroy(Request $request, string $logo): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can delete certificate logos.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->assets->deleteLogo($request->user()->tenant_id, $logo),
            'Certificate logo deleted.'
        );
    }

    public function logoSetDefault(Request $request, string $logo): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can set default certificate logo.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->assets->setDefaultLogo($request->user()->tenant_id, $logo),
            'Default certificate logo updated.'
        );
    }

    // ===== Signatures =====

    public function signaturesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'signature_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateSignature::SIGNATURE_TYPES))],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
            'is_default' => ['sometimes', 'nullable', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->assets->listSignatures(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function signatureStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can create certificate signatures.')) {
            return $denied;
        }

        $validated = $request->validate($this->signatureRules(true));

        return $this->attempt(
            fn () => $this->assets->createSignature($request->user()->tenant_id, $validated, $request->user()),
            'Certificate signature saved.',
            201
        );
    }

    public function signatureShow(Request $request, string $signature): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->assets->showSignature($request->user()->tenant_id, $signature));
    }

    public function signatureUpdate(Request $request, string $signature): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can update certificate signatures.')) {
            return $denied;
        }

        $validated = $request->validate($this->signatureRules(false));

        return $this->attempt(
            fn () => $this->assets->updateSignature($request->user()->tenant_id, $signature, $validated, $request->user()),
            'Certificate signature updated.'
        );
    }

    public function signatureDestroy(Request $request, string $signature): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can delete certificate signatures.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->assets->deleteSignature($request->user()->tenant_id, $signature, $request->user()),
            'Certificate signature deleted.'
        );
    }

    public function signatureSetDefault(Request $request, string $signature): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can set default certificate signature.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->assets->setDefaultSignature($request->user()->tenant_id, $signature, $request->user()),
            'Default certificate signature updated.'
        );
    }

    public function signatureVerify(Request $request, string $signature): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->assets->verifySignature($request->user()->tenant_id, $signature),
            'Signature verification completed.'
        );
    }

    // ===== Seals =====

    public function sealsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'seal_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateSeal::SEAL_TYPES))],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
            'is_default' => ['sometimes', 'nullable', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->assets->listSeals(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function sealStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can upload certificate seals.')) {
            return $denied;
        }

        $validated = $request->validate($this->sealRules(true));

        return $this->attempt(
            fn () => $this->assets->createSeal($request->user()->tenant_id, $validated, $request->user()),
            'Certificate seal saved.',
            201
        );
    }

    public function sealShow(Request $request, string $seal): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->assets->showSeal($request->user()->tenant_id, $seal));
    }

    public function sealUpdate(Request $request, string $seal): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can update certificate seals.')) {
            return $denied;
        }

        $validated = $request->validate($this->sealRules(false));

        return $this->attempt(
            fn () => $this->assets->updateSeal($request->user()->tenant_id, $seal, $validated),
            'Certificate seal updated.'
        );
    }

    public function sealDestroy(Request $request, string $seal): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can delete certificate seals.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->assets->deleteSeal($request->user()->tenant_id, $seal),
            'Certificate seal deleted.'
        );
    }

    public function sealSetDefault(Request $request, string $seal): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can set default certificate seal.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->assets->setDefaultSeal($request->user()->tenant_id, $seal),
            'Default certificate seal updated.'
        );
    }

    public function sealVerify(Request $request, string $seal): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->assets->verifySeal($request->user()->tenant_id, $seal),
            'Seal verification completed.'
        );
    }
}
