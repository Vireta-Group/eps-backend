<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\AssetWarranty;
use App\Models\AssetWarrantyClaim;
use App\Services\Asset\AssetRegisterService;
use App\Services\Asset\AssetWarrantyClaimService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 1: Asset Warranty & AMC - warranty/AMC records with documents, expiry alerts (warranty 30 days / AMC 60 days), warranty claims with status tracking, repair-under-warranty marking and claim history.', weight: 172)]
class AssetWarrantyController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetRegisterService $assets,
        protected AssetWarrantyClaimService $claims
    ) {
    }

    public function warrantyShow(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->assets->warrantyShow($request->user()->tenant_id, $asset));
    }

    public function warrantySave(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'warranty_period_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1200'],
            'warranty_start_date' => ['sometimes', 'nullable', 'date'],
            'warranty_expiry_date' => ['sometimes', 'nullable', 'date'],
            'warranty_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetWarranty::TYPES))],
            'warranty_provider' => ['sometimes', 'nullable', Rule::in(array_keys(AssetWarranty::PROVIDERS))],
            'warranty_provider_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'warranty_card_file_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'warranty_terms' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'amc_provider' => ['sometimes', 'nullable', 'string', 'max:200'],
            'amc_start_date' => ['sometimes', 'nullable', 'date'],
            'amc_expiry_date' => ['sometimes', 'nullable', 'date'],
            'amc_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'amc_document_file_path' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return $this->attempt(fn () => $this->assets->warrantySave(
            $request->user()->tenant_id,
            $asset,
            $validated,
            $request->user()
        ), 'Asset warranty/AMC information saved successfully.');
    }

    public function alerts(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'warranty_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'amc_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
        ]);
        $warrantyDays = isset($validated['warranty_days']) && $validated['warranty_days'] !== null
            ? (int) $validated['warranty_days']
            : 30;
        $amcDays = isset($validated['amc_days']) && $validated['amc_days'] !== null
            ? (int) $validated['amc_days']
            : 60;

        return $this->attempt(fn () => $this->assets->alerts(
            $request->user()->tenant_id,
            $warrantyDays,
            $amcDays
        ));
    }

    public function claimMeta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->claims->meta($request->user()->tenant_id));
    }

    public function claimsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $filters = $request->only([
            'search', 'claim_status', 'asset_id', 'repair_under_warranty', 'date_from', 'date_to',
        ]);

        return $this->attempt(fn () => $this->claims->index(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function assetClaims(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->claims->assetClaims($request->user()->tenant_id, $asset));
    }

    public function claimStore(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'claim_date' => ['sometimes', 'nullable', 'date'],
            'issue_description' => ['required', 'string', 'max:5000'],
            'claim_status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetWarrantyClaim::STATUSES))],
            'repair_under_warranty' => ['sometimes', 'nullable', 'boolean'],
            'resolution' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'resolved_at' => ['sometimes', 'nullable', 'date'],
            'documents' => ['sometimes', 'nullable'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->attempt(fn () => $this->claims->create(
            $request->user()->tenant_id,
            $asset,
            $validated,
            $request->user()
        ), 'Warranty claim created successfully.', 201);
    }

    public function claimShow(Request $request, string $claim): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->claims->show($request->user()->tenant_id, $claim));
    }

    public function claimUpdate(Request $request, string $claim): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'claim_date' => ['sometimes', 'nullable', 'date'],
            'issue_description' => ['sometimes', 'required', 'string', 'max:5000'],
            'claim_status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetWarrantyClaim::STATUSES))],
            'repair_under_warranty' => ['sometimes', 'nullable', 'boolean'],
            'resolution' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'resolved_at' => ['sometimes', 'nullable', 'date'],
            'documents' => ['sometimes', 'nullable'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->attempt(fn () => $this->claims->update(
            $request->user()->tenant_id,
            $claim,
            $validated,
            $request->user()
        ), 'Warranty claim updated successfully.');
    }
}
