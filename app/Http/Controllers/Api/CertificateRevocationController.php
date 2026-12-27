<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateRevocation;
use App\Services\Certificate\CertificateRevocationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 3: Certificate Revocation - revoke issued certificate with reason category, official revocation record, revocation history, reinstatement with reason and immutable audit trail.', weight: 126)]
class CertificateRevocationController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateRevocationService $revocations
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateRevocation::STATUSES))],
            'reason_category' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateRevocation::REASON_CATEGORIES))],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->attempt(fn () => $this->revocations->revocationsIndex(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function show(Request $request, string $revocation): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->revocations->revocationShow($request->user()->tenant_id, $revocation));
    }

    public function revoke(Request $request, string $issuance): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'You are not allowed to revoke certificates.')) {
            return $denied;
        }
        $validated = $request->validate([
            'reason_category' => ['required', Rule::in(array_keys(CertificateRevocation::REASON_CATEGORIES))],
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000', 'required_if:reason_category,other'],
            'effective_date' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(
            fn () => $this->revocations->revoke($request->user()->tenant_id, $issuance, $validated, $request->user()),
            'Certificate revoked.'
        );
    }

    public function reinstate(Request $request, string $issuance): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'You are not allowed to reinstate certificates.')) {
            return $denied;
        }
        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'reinstate_reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(
            fn () => $this->revocations->reinstate($request->user()->tenant_id, $issuance, $validated, $request->user()),
            'Certificate reinstated.'
        );
    }

    public function issuanceHistory(Request $request, string $issuance): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->revocations->issuanceHistory($request->user()->tenant_id, $issuance));
    }

    public function certificate(Request $request, string $revocation): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->revocations->certificate($request->user()->tenant_id, $revocation));
    }

    public function printRevocationCertificate(Request $request, string $revocation): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->revocations->printRevocationCertificate($request->user()->tenant_id, $revocation),
            'Revocation record ready for print.'
        );
    }
}
