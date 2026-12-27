<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Services\Certificate\CertificateVerificationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Certificate Management', description: 'Module 18 Phase 3: Third-party Certificate Verification API (X-Api-Key authenticated) - flat JSON response with certificate_number, is_valid, recipient_name, certificate_type, issue_date, issuing_school and status.', weight: 129)]
class ExternalCertificateVerificationController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateVerificationService $verifications
    ) {
    }

    protected function apiKey(Request $request): ?ApiKey
    {
        $key = $request->attributes->get('apiKey');

        return $key instanceof ApiKey ? $key : null;
    }

    public function verify(Request $request): JsonResponse
    {
        $request->validate([
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'qr_data' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'qr_payload' => ['sometimes', 'nullable', 'string', 'max:4000'],
        ]);
        try {
            $data = $this->verifications->verifyViaApi($request->all(), $request, $this->apiKey($request));
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json($data);
    }

    public function verifyNumber(Request $request, string $number): JsonResponse
    {
        $input = array_merge($request->query(), ['certificate_number' => $number]);
        try {
            $data = $this->verifications->verifyViaApi($input, $request, $this->apiKey($request));
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json($data);
    }
}
