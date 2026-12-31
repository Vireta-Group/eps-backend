<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Services\Asset\AssetAnalyticsService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Asset Management', description: 'Module 20 Phase 4: Asset Analytics & Reporting - asset dashboard overview metrics (active count, current book value, under repair, maintenance due this month, warranty expiring in 30 days, recently added assets, recent disposals), financial overview (all-time purchase value, accumulated depreciation, net book value, yearly depreciation/maintenance/disposal gain-loss).', weight: 182)]
class AssetAnalyticsController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetAnalyticsService $analytics
    ) {
    }

    public function overview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->analytics->overview($request->user()->tenant_id));
    }

    public function financialOverview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->analytics->financialOverview($request->user()->tenant_id));
    }

    public function dashboard(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->analytics->dashboard($request->user()->tenant_id));
    }
}
