<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\AssetReturnRequest;
use App\Services\Asset\AssetReturnService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 2: Asset Return - return request with condition comparison, damage assessment (normal wear vs actual damage), responsibility, damage charge with staff salary deduction/student fine processing, post-return asset status and automatic maintenance request creation.', weight: 175)]
class AssetReturnController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetReturnService $returns
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->returns->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'condition_at_return' => ['sometimes', 'nullable', Rule::in(array_keys(AssetReturnRequest::RETURN_CONDITIONS))],
            'damage_assessment' => ['sometimes', 'nullable', Rule::in(array_keys(AssetReturnRequest::DAMAGE_ASSESSMENTS))],
            'charge_process_status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetReturnRequest::CHARGE_PROCESS_STATUSES))],
            'charge_process_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetReturnRequest::CHARGE_PROCESS_TYPES))],
            'post_return_status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetReturnRequest::POST_RETURN_STATUSES))],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->returns->index(
            $request->user()->tenant_id,
            $request->only([
                'search', 'condition_at_return', 'damage_assessment', 'charge_process_status',
                'charge_process_type', 'post_return_status', 'asset_id', 'date_from', 'date_to',
            ]),
            $this->perPage($request)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'asset_id' => ['required', 'uuid'],
            'allocation_id' => ['sometimes', 'nullable', 'uuid'],
            'return_date' => ['sometimes', 'nullable', 'date'],
            'returned_by' => ['sometimes', 'nullable', 'uuid'],
            'returned_by_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'received_by' => ['sometimes', 'nullable', 'uuid'],
            'received_by_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'condition_at_return' => ['required', Rule::in(array_keys(AssetReturnRequest::RETURN_CONDITIONS))],
            'damage_assessment' => ['sometimes', 'nullable', Rule::in(array_keys(AssetReturnRequest::DAMAGE_ASSESSMENTS))],
            'damage_description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'damage_photos' => ['sometimes', 'nullable'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'responsible_person_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetReturnRequest::RESPONSIBLE_TYPES))],
            'responsible_person_id' => ['sometimes', 'nullable', 'uuid'],
            'responsible_person_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'repair_cost_estimate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'damage_charge' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'charge_process_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetReturnRequest::CHARGE_PROCESS_TYPES))],
            'charge_reference' => ['sometimes', 'nullable', 'string', 'max:200'],
            'charge_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->attempt(fn () => $this->returns->create(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Asset return processed successfully.', 201);
    }

    public function show(Request $request, string $return): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->returns->show(
            $request->user()->tenant_id,
            $return
        ));
    }

    public function processCharge(Request $request, string $return): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'charge_reference' => ['sometimes', 'nullable', 'string', 'max:200'],
            'charge_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->attempt(fn () => $this->returns->processCharge(
            $request->user()->tenant_id,
            $return,
            $validated,
            $request->user()
        ), 'Damage charge processed successfully.');
    }
}
