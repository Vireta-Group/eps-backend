<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateBlockchainRecord;
use App\Models\CertificateBlockchainSetting;
use App\Services\Certificate\CertificateBlockchainService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 4: Blockchain Certificate Verification (optional premium) - provider settings, certificate hash anchoring (manual/auto), anchored records, local hash verification and downloadable proof.', weight: 135)]
class CertificateBlockchainController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateBlockchainService $blockchain
    ) {
    }

    protected function recordRules(): array
    {
        return [
            'network' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateBlockchainSetting::NETWORKS))],
            'provider' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateBlockchainSetting::PROVIDERS))],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateBlockchainRecord::STATUSES))],
            'certificate_issuance_id' => ['sometimes', 'nullable', 'uuid'],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->blockchain->meta($request->user()->tenant_id));
    }

    public function settingsShow(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->blockchain->settingsShow($request->user()->tenant_id));
    }

    public function settingsUpdate(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only school administrators can update blockchain verification settings.')) {
            return $denied;
        }
        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'premium_enabled' => ['sometimes', 'boolean'],
            'auto_anchor' => ['sometimes', 'boolean'],
            'network' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateBlockchainSetting::NETWORKS))],
            'provider' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateBlockchainSetting::PROVIDERS))],
            'hash_algorithm' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateBlockchainSetting::HASH_ALGORITHMS))],
            'chain_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'contract_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'rpc_endpoint' => ['sometimes', 'nullable', 'string', 'max:500'],
            'explorer_base_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->blockchain->settingsUpdate($request->user()->tenant_id, $validated, $request->user()),
            'Blockchain verification settings updated.'
        );
    }

    public function records(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->recordRules());
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return $this->attempt(fn () => $this->blockchain->recordsIndex(
            $request->user()->tenant_id,
            $validated,
            $perPage
        ));
    }

    public function recordShow(Request $request, string $record): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->blockchain->recordShow($request->user()->tenant_id, $record));
    }

    public function recordVerify(Request $request, string $record): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->blockchain->verifyRecord($request->user()->tenant_id, $record));
    }

    public function recordProof(Request $request, string $record): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->blockchain->proofDownload($request->user()->tenant_id, $record),
            'Blockchain proof ready for download.'
        );
    }

    public function anchor(Request $request, string $issuance): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->blockchain->anchorCertificate(
                $request->user()->tenant_id,
                $issuance,
                $validated,
                $request->user()
            ),
            'Certificate hash anchored on blockchain.'
        );
    }
}
