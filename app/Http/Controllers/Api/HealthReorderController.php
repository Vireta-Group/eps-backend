<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthPurchaseRequest;
use App\Services\Health\HealthPurchaseService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 3: Medicine Inventory Reorder Management - low stock purchase suggestions with auto-calculated reorder quantity, preferred supplier and estimated cost, purchase request creation from suggestions, approval workflow that hands approved requests to procurement, and rejection with reason.')]
class HealthReorderController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthPurchaseService $purchase
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access medicine reorder management.', 403);
        }

        return null;
    }

    protected function denyUnlessHealthAdmin(Request $request, string $message): ?JsonResponse
    {
        if (! $this->isHealthAdmin($request->user())) {
            return $this->healthError($message, 403);
        }

        return null;
    }

    public function suggestions(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'category' => ['nullable', Rule::in(array_keys(\App\Models\HealthMedicine::CATEGORIES))],
            'medicine_id' => ['nullable', 'uuid'],
            'is_critical' => ['nullable', 'boolean'],
            'include_out_of_stock' => ['nullable', 'boolean'],
            'priority' => ['nullable', Rule::in(array_keys(HealthPurchaseRequest::PRIORITIES))],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->purchase->suggestions($request->user()->tenant_id, $validated),
        ]);
    }

    public function requestsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(HealthPurchaseRequest::STATUSES))],
            'priority' => ['nullable', Rule::in(array_keys(HealthPurchaseRequest::PRIORITIES))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->purchase->listRequests($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function requestsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'request_date' => ['nullable', 'date'],
            'priority' => ['nullable', Rule::in(array_keys(HealthPurchaseRequest::PRIORITIES))],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.medicine_id' => ['required', 'uuid'],
            'items.*.reorder_quantity' => ['nullable', 'numeric', 'min:0.01', 'max:999999'],
            'items.*.preferred_supplier_id' => ['nullable', 'uuid'],
            'items.*.preferred_supplier_name' => ['nullable', 'string', 'max:150'],
            'items.*.estimated_unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'items.*.estimated_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->purchase->createRequest($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Purchase request created and sent for approval.',
        ], 201);
    }

    public function requestsShow(Request $request, string $purchaseRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->purchase->showRequest($request->user()->tenant_id, $purchaseRequest),
        ]);
    }

    public function requestsApprove(Request $request, string $purchaseRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthAdmin($request, 'Only school administrators can approve purchase requests.')) {
            return $denied;
        }

        $validated = $request->validate([
            'procurement_reference' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $data = $this->purchase->approveRequest($request->user()->tenant_id, $purchaseRequest, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Purchase request approved and sent to procurement.',
        ]);
    }

    public function requestsReject(Request $request, string $purchaseRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthAdmin($request, 'Only school administrators can reject purchase requests.')) {
            return $denied;
        }

        $validated = $request->validate([
            'rejection_reason' => ['required_without:reason', 'nullable', 'string', 'max:500'],
            'reason' => ['required_without:rejection_reason', 'nullable', 'string', 'max:500'],
        ]);

        try {
            $data = $this->purchase->rejectRequest($request->user()->tenant_id, $purchaseRequest, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Purchase request rejected.',
        ]);
    }
}
