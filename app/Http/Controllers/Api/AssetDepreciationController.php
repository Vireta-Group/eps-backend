<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Services\Asset\AssetDepreciationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 1: Asset Depreciation & Valuation - monthly auto calculation, auto accounting posting (Dr. Depreciation Expense / Cr. Accumulated Depreciation), asset schedule, annual depreciation report, year-end summary, asset valuation report and annual asset register report.', weight: 173)]
class AssetDepreciationController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetDepreciationService $depreciation
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->depreciation->meta($request->user()->tenant_id));
    }

    public function preview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:12'],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        [$year, $month] = $this->period($validated);
        $assetId = ! empty($validated['asset_id']) ? (string) $validated['asset_id'] : null;

        return $this->attempt(fn () => $this->depreciation->previewMonthly(
            $request->user()->tenant_id,
            $year,
            $month,
            $assetId
        ));
    }

    public function postMonthly(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:12'],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        [$year, $month] = $this->period($validated);
        $assetId = ! empty($validated['asset_id']) ? (string) $validated['asset_id'] : null;

        return $this->attempt(fn () => $this->depreciation->postMonthly(
            $request->user()->tenant_id,
            $year,
            $month,
            $request->user(),
            $assetId
        ), 'Monthly asset depreciation processed.');
    }

    public function schedule(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'from_year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'to_year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
        ]);
        $fromYear = ! empty($validated['from_year']) ? (int) $validated['from_year'] : null;
        $toYear = ! empty($validated['to_year']) ? (int) $validated['to_year'] : null;

        return $this->attempt(fn () => $this->depreciation->assetSchedule(
            $request->user()->tenant_id,
            $asset,
            $fromYear,
            $toYear
        ));
    }

    public function annualReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $year = ! empty($validated['year']) ? (int) $validated['year'] : (int) now()->year;
        $categoryId = ! empty($validated['category_id']) ? (string) $validated['category_id'] : null;

        return $this->attempt(fn () => $this->depreciation->annualDepreciationReport(
            $request->user()->tenant_id,
            $year,
            $categoryId
        ));
    }

    public function yearEndSummary(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $year = ! empty($validated['year']) ? (int) $validated['year'] : (int) now()->year;
        $categoryId = ! empty($validated['category_id']) ? (string) $validated['category_id'] : null;

        return $this->attempt(fn () => $this->depreciation->yearEndSummary(
            $request->user()->tenant_id,
            $year,
            $categoryId
        ));
    }

    public function valuationReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::STATUSES))],
        ]);

        return $this->attempt(fn () => $this->depreciation->valuationReport(
            $request->user()->tenant_id,
            $validated
        ));
    }

    public function annualRegisterReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::STATUSES))],
        ]);
        $year = ! empty($validated['year']) ? (int) $validated['year'] : (int) now()->year;
        $filters = array_intersect_key($validated, array_flip(['category_id', 'department_id', 'status']));

        return $this->attempt(fn () => $this->depreciation->annualRegisterReport(
            $request->user()->tenant_id,
            $year,
            $filters
        ));
    }

    /**
     * Default period is the previous calendar month (same as the monthly scheduled command).
     *
     * @return array{0:int,1:int}
     */
    private function period(array $validated): array
    {
        $target = now()->startOfMonth()->subMonth();
        $year = ! empty($validated['year']) ? (int) $validated['year'] : (int) $target->year;
        $month = ! empty($validated['month']) ? (int) $validated['month'] : (int) $target->month;

        return [$year, $month];
    }
}
