<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\AssetCategory;
use App\Services\Asset\AssetCategoryService;
use App\Services\Asset\AssetRegisterService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 1: Asset Categories - default/custom category hierarchy, depreciation configuration defaults (SLM/WDV, rate, useful life, capitalization threshold), category assets and statistics.', weight: 170)]
class AssetCategoryController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetCategoryService $categories,
        protected AssetRegisterService $register
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->categories->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->categories->index(
            $request->user()->tenant_id,
            $request->only(['search', 'status', 'parent_id'])
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate($this->categoryRules(true));

        return $this->attempt(fn () => $this->categories->create(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Asset category created successfully.', 201);
    }

    public function show(Request $request, string $category): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->categories->show($request->user()->tenant_id, $category));
    }

    public function update(Request $request, string $category): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate($this->categoryRules(false));

        return $this->attempt(fn () => $this->categories->update(
            $request->user()->tenant_id,
            $category,
            $validated,
            $request->user()
        ), 'Asset category updated successfully.');
    }

    public function destroy(Request $request, string $category): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->categories->delete(
            $request->user()->tenant_id,
            $category,
            $request->user()
        ), 'Asset category deleted successfully.');
    }

    public function stats(Request $request, string $category): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->categories->stats($request->user()->tenant_id, $category));
    }

    public function assets(Request $request, string $category): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $tenantId = $request->user()->tenant_id;
        $filters = $request->only([
            'search', 'status', 'condition_at_purchase', 'department_id', 'supplier_vendor_id',
            'purchase_currency', 'payment_method', 'purchase_year', 'date_from', 'date_to',
            'warranty_expiring', 'amc_expiring', 'warranty_days', 'amc_days', 'sort_by', 'sort_dir',
        ]);

        return $this->attempt(function () use ($tenantId, $category, $filters, $request) {
            $this->categories->show($tenantId, $category);
            $filters['category_id'] = $category;

            return $this->register->index($tenantId, $filters, $this->perPage($request));
        });
    }

    private function categoryRules(bool $creating): array
    {
        return [
            'name_en' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:150'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:150'],
            'code' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'regex:/^[A-Za-z]{3,4}$/'],
            'parent_id' => ['sometimes', 'nullable', 'uuid'],
            'depreciation_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'depreciation_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetCategory::METHODS))],
            'useful_life_years' => ['sometimes', 'nullable', 'numeric', 'min:0.01', 'max:1000'],
            'min_asset_value' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:80'],
            'color' => ['sometimes', 'nullable', 'string', 'max:30'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetCategory::STATUSES))],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ];
    }
}
