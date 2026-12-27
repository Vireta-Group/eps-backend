<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Services\Certificate\CertificateVerificationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Certificate Management', description: 'Module 18 Phase 3: Public Certificate Verification Portal (no login) - verify by certificate number or QR payload, show authentic/invalid/revoked/expired badge with limited public info, report suspicious certificates and fetch offline/mobile verification snapshot.', weight: 128)]
class PublicCertificateVerificationController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateVerificationService $verifications
    ) {
    }

    public function verifyNumber(Request $request, string $number): JsonResponse
    {
        $input = array_merge($request->query(), ['certificate_number' => $number]);
        if ($request->filled('name') && ! isset($input['recipient_name'])) {
            $input['recipient_name'] = (string) $request->query('name');
        }
        try {
            $data = $this->verifications->verifyPublic($input, $request);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return $this->success($data);
    }

    public function verify(Request $request): JsonResponse
    {
        $request->validate([
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'qr_data' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'qr_payload' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'recipient_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'method' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);
        try {
            $data = $this->verifications->verifyPublic($request->all(), $request);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return $this->success($data);
    }

    public function report(Request $request): JsonResponse
    {
        $request->validate([
            'certificate_number' => ['required', 'string', 'max:120'],
            'reason' => ['required', 'string', 'max:50'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'reporter_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'reporter_email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'reporter_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
        ]);
        try {
            $data = $this->verifications->reportSuspicious($request->all(), $request);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return $this->success($data, 'Suspicious certificate report submitted.', 201);
    }

    public function offlineSnapshot(Request $request, string $number): JsonResponse
    {
        $input = array_merge($request->query(), ['certificate_number' => $number]);
        try {
            $data = $this->verifications->offlineSnapshot($input, $request);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return $this->success($data);
    }
}
