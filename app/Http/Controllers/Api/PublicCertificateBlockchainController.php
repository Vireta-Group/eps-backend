<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Services\Certificate\CertificateBlockchainService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

#[Group('Certificate Management', description: 'Module 18 Phase 4: Public Blockchain Verification - verify an anchored certificate hash against the stored blockchain anchor record (no login required).', weight: 136)]
class PublicCertificateBlockchainController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateBlockchainService $blockchain
    ) {
    }

    public function verify(string $number): JsonResponse
    {
        return $this->success($this->blockchain->publicVerify($number));
    }
}
