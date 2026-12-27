<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Services\Certificate\CertificateQrService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 3: Digital Verification - QR code generation, styled QR properties (error correction, size, colors, quiet zone, border, optional logo), tamper-proof payload and high-resolution download.', weight: 125)]
class CertificateQrController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateQrService $qr
    ) {
    }

    protected function qrRules(bool $partial = false): array
    {
        return [
            'size' => ['sometimes', 'integer', 'min:64', 'max:2048'],
            'error_correction' => ['sometimes', Rule::in(array_keys(\App\Models\CertificateVerificationSetting::ERROR_CORRECTION_LEVELS))],
            'foreground_color' => ['sometimes', 'string', 'max:20', 'regex:/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,20})$/'],
            'background_color' => ['sometimes', 'string', 'max:20', 'regex:/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,20})$/'],
            'quiet_zone' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'border_width' => ['sometimes', 'integer', 'min:0', 'max:10'],
            'logo_enabled' => ['sometimes', 'boolean'],
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->qr->meta($request->user()->tenant_id));
    }

    public function showForIssuance(Request $request, string $issuance): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->qr->showForIssuance($request->user()->tenant_id, $issuance, $request->user()));
    }

    public function generateForIssuance(Request $request, string $issuance): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->qrRules(true));

        return $this->attempt(
            fn () => $this->qr->regenerateForIssuance($request->user()->tenant_id, $issuance, $validated, $request->user()),
            'QR code generated.'
        );
    }

    public function downloadForIssuance(Request $request, string $issuance): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->qr->downloadPayload($request->user()->tenant_id, $issuance, $request->user()),
            'QR code ready for download.'
        );
    }
}
