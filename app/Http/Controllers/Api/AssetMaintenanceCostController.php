<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\AssetMaintenanceCostRecord;
use App\Services\Asset\AssetMaintenanceCostService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 3: Maintenance Cost, Authorization & Accounting - cost estimate with threshold approval (0-5000 Maintenance Head, 5001-25000 Admin, 25001+ Principal), re-approval for exceeded cost, emergency post-approval, internal time x rate or external vendor invoice, parts/transport/other costs, auto accounting entry (Dr Maintenance Expense / Cr Cash/Bank/Accounts Payable), cost center allocation, analytics (lifetime, category, monthly/annual trend, high-maintenance flag >30% asset value, cost vs age, budget vs actual) and category expense report.', weight: 179)]
class AssetMaintenanceCostController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetMaintenanceCostService $costs
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->costs->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceCostRecord::STATUSES))],
            'payment_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceCostRecord::PAYMENT_METHODS))],
            'labor_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceCostRecord::LABOR_TYPES))],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'request_id' => ['sometimes', 'nullable', 'uuid'],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->costs->index(
            $request->user()->tenant_id,
            $request->only([
                'search', 'status', 'payment_method', 'labor_type', 'asset_id', 'request_id',
                'department_id', 'category_id', 'date_from', 'date_to',
            ]),
            $this->perPage($request)
        ));
    }

    public function show(Request $request, string $cost): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->costs->show($request->user()->tenant_id, $cost));
    }

    public function submitEstimate(Request $request, string $maintenanceRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'labor_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'parts_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'transportation_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'other_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'post_approval' => ['sometimes', 'boolean'],
        ]);

        return $this->attempt(fn () => $this->costs->submitEstimate(
            $request->user()->tenant_id,
            $maintenanceRequest,
            $validated,
            $request->user()
        ), 'Maintenance cost estimate submitted successfully.', 201);
    }

    public function approveEstimate(Request $request, string $estimate): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'decision' => ['sometimes', 'nullable', Rule::in(['approve', 'reject'])],
            'comments' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $decision = $validated['decision'] ?? 'approve';

        return $this->attempt(fn () => $this->costs->approveEstimate(
            $request->user()->tenant_id,
            $estimate,
            $validated,
            $request->user()
        ), $decision === 'reject' ? 'Maintenance cost estimate rejected.' : 'Maintenance cost estimate approved.');
    }

    public function recordCost(Request $request, string $maintenanceRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'labor_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceCostRecord::LABOR_TYPES))],
            'internal_staff_user_id' => ['sometimes', 'nullable', 'uuid'],
            'internal_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'internal_hourly_rate' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'external_vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'vendor_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'vendor_invoice_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'vendor_invoice_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'parts' => ['sometimes', 'nullable', 'array', 'max:100'],
            'parts.*.part_name' => ['required_with:parts', 'string', 'max:200'],
            'parts.*.description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'parts.*.part_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'parts.*.quantity' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'parts.*.unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'parts.*.supplier_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'parts.*.supplier_vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'parts_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'transportation_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'other_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'invoice_file_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'payment_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceCostRecord::PAYMENT_METHODS))],
            'payment_date' => ['sometimes', 'nullable', 'date'],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'cost_center' => ['sometimes', 'nullable', 'string', 'max:150'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->attempt(fn () => $this->costs->recordCost(
            $request->user()->tenant_id,
            $maintenanceRequest,
            $validated,
            $request->user()
        ), 'Maintenance cost recorded successfully.', 201);
    }

    public function post(Request $request, string $cost): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'payment_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceCostRecord::PAYMENT_METHODS))],
            'payment_date' => ['sometimes', 'nullable', 'date'],
            'voucher_date' => ['sometimes', 'nullable', 'date'],
            'narration' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return $this->attempt(fn () => $this->costs->postAccounting(
            $request->user()->tenant_id,
            $cost,
            $validated,
            $request->user()
        ), 'Maintenance cost posted to accounts successfully.');
    }

    public function analytics(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->costs->analytics(
            $request->user()->tenant_id,
            $request->only(['year', 'date_from', 'date_to'])
        ));
    }

    public function expenseReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'payment_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceCostRecord::PAYMENT_METHODS))],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceCostRecord::STATUSES))],
        ]);

        return $this->attempt(fn () => $this->costs->expenseReport(
            $request->user()->tenant_id,
            $request->only(['date_from', 'date_to', 'category_id', 'asset_id', 'payment_method', 'status'])
        ));
    }
}
