<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\AssetMaintenanceAssignmentRule;
use App\Services\Asset\AssetMaintenanceRuleService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 3: Maintenance Auto-Assign Rules - category-wise automatic assignment of repair requests to internal maintenance staff or external vendors with priority ordering.', weight: 178)]
class AssetMaintenanceRuleController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetMaintenanceRuleService $rules
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->rules->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'assignment_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceAssignmentRule::ASSIGNMENT_TYPES))],
            'asset_category_id' => ['sometimes', 'nullable', 'uuid'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
        ]);

        return $this->attempt(fn () => $this->rules->index(
            $request->user()->tenant_id,
            $request->only(['search', 'assignment_type', 'asset_category_id', 'is_active']),
            $this->perPage($request, 50)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->rulesValidation());

        return $this->attempt(fn () => $this->rules->store(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Maintenance assignment rule created successfully.', 201);
    }

    public function show(Request $request, string $rule): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->rules->show($request->user()->tenant_id, $rule));
    }

    public function update(Request $request, string $rule): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->rulesValidation(true));

        return $this->attempt(fn () => $this->rules->update(
            $request->user()->tenant_id,
            $rule,
            $validated,
            $request->user()
        ), 'Maintenance assignment rule updated successfully.');
    }

    public function destroy(Request $request, string $rule): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->rules->destroy(
            $request->user()->tenant_id,
            $rule,
            $request->user()
        ), 'Maintenance assignment rule deleted successfully.');
    }

    protected function rulesValidation(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'rule_name' => [$required, 'string', 'max:150'],
            'asset_category_id' => ['sometimes', 'nullable', 'uuid'],
            'priority' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999'],
            'assignment_type' => [$required, Rule::in(array_keys(AssetMaintenanceAssignmentRule::ASSIGNMENT_TYPES))],
            'assigned_user_id' => ['sometimes', 'nullable', 'uuid'],
            'assigned_vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'assigned_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
