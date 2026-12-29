<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniAnalyticsService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 5: Alumni Analytics & Reporting - read-only admin dashboard with overview and engagement metrics, plus alumni directory, donation, engagement and impact reports.', weight: 165)]
class AlumniAnalyticsController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniAnalyticsService $analytics
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->analytics->meta($request->user()->tenant_id));
    }

    public function dashboard(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->analytics->dashboard($request->user()->tenant_id));
    }

    public function directoryReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->analytics->directoryReport($request->user()->tenant_id));
    }

    public function donationReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $options = [
            'include_anonymous' => filter_var($request->input('include_anonymous', false), FILTER_VALIDATE_BOOLEAN),
        ];

        return $this->attempt(fn () => $this->analytics->donationReport($request->user()->tenant_id, $options));
    }

    public function engagementReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->analytics->engagementReport($request->user()->tenant_id));
    }

    public function impactReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->analytics->impactReport($request->user()->tenant_id));
    }
}
