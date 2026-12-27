<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Services\Certificate\CertificateAnalyticsService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Certificate Management', description: 'Module 18 Phase 4: Certificate Analytics - overview metrics, recently issued certificates, type distribution, monthly issue trend, top issued types and most requested types.', weight: 130)]
class CertificateAnalyticsController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateAnalyticsService $analytics
    ) {
    }

    public function dashboard(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->analytics->dashboard($request->user()->tenant_id));
    }
}
