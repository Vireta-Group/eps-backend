<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetWarranty;
use App\Services\Asset\AssetRegisterService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 1: Asset Register - auto asset codes (AST-YYYY-0001 / category code / school code), purchase details with Vendor link, photos, barcode/QR, printable labels (standard/large/custom, bulk, thermal), warranty & AMC alerts, warranty claims history and category-wise catalog.', weight: 171)]
class AssetRegisterController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetRegisterService $assets
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->assets->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $filters = $request->only([
            'search', 'category_id', 'status', 'condition_at_purchase', 'department_id',
            'purchase_currency', 'payment_method', 'supplier_vendor_id', 'purchase_year',
            'date_from', 'date_to', 'warranty_expiring', 'amc_expiring', 'warranty_days',
            'amc_days', 'sort_by', 'sort_dir',
        ]);

        return $this->attempt(fn () => $this->assets->index(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->assetRules(true));

        return $this->attempt(fn () => $this->assets->create(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Asset registered successfully.', 201);
    }

    public function show(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->assets->show($request->user()->tenant_id, $asset));
    }

    public function update(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->assetRules(false));

        return $this->attempt(fn () => $this->assets->update(
            $request->user()->tenant_id,
            $asset,
            $validated,
            $request->user()
        ), 'Asset updated successfully.');
    }

    public function destroy(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->assets->delete(
            $request->user()->tenant_id,
            $asset,
            $request->user()
        ), 'Asset deleted successfully.');
    }

    public function photos(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->assets->photos($request->user()->tenant_id, $asset));
    }

    public function addPhotos(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'photos' => ['required', 'array', 'min:1'],
            'photos.*.file_path' => ['required', 'string', 'max:500'],
            'photos.*.angle' => ['sometimes', 'nullable', 'string', 'max:50'],
            'photos.*.caption' => ['sometimes', 'nullable', 'string', 'max:200'],
            'photos.*.is_primary' => ['sometimes', 'boolean'],
            'photos.*.sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        return $this->attempt(fn () => $this->assets->addPhotos(
            $request->user()->tenant_id,
            $asset,
            $validated['photos'],
            $request->user()
        ), 'Asset photos added successfully.', 201);
    }

    public function deletePhoto(Request $request, string $asset, string $photo): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->assets->deletePhoto(
            $request->user()->tenant_id,
            $asset,
            $photo,
            $request->user()
        ), 'Asset photo deleted successfully.');
    }

    public function setPrimaryPhoto(Request $request, string $asset, string $photo): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->assets->setPrimaryPhoto(
            $request->user()->tenant_id,
            $asset,
            $photo,
            $request->user()
        ), 'Primary asset photo updated successfully.');
    }

    public function barcodeQr(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->assets->barcodeQr($request->user()->tenant_id, $asset));
    }

    public function label(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->labelRules(false));

        return $this->attempt(fn () => $this->assets->label(
            $request->user()->tenant_id,
            $asset,
            $validated
        ));
    }

    public function bulkLabels(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->labelRules(true));

        return $this->attempt(fn () => $this->assets->bulkLabels(
            $request->user()->tenant_id,
            $validated
        ));
    }

    private function assetRules(bool $creating): array
    {
        return [
            'category_id' => [$creating ? 'required' : 'sometimes', 'required', 'uuid'],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'branch_id' => ['sometimes', 'nullable', 'uuid'],
            'name_en' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:200'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:200'],
            'asset_tag_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'model_number' => ['sometimes', 'nullable', 'string', 'max:150'],
            'specification' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'serial_number' => ['sometimes', 'nullable', 'string', 'max:150'],
            'manufacturer' => ['sometimes', 'nullable', 'string', 'max:150'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:150'],
            'color' => ['sometimes', 'nullable', 'string', 'max:80'],
            'size' => ['sometimes', 'nullable', 'string', 'max:100'],
            'condition_at_purchase' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::CONDITIONS))],
            'purchase_date' => [$creating ? 'required' : 'sometimes', 'required', 'date'],
            'purchase_price' => [$creating ? 'required' : 'sometimes', 'required', 'numeric', 'min:0'],
            'purchase_currency' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::CURRENCIES))],
            'supplier_vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'supplier_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'invoice_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'invoice_date' => ['sometimes', 'nullable', 'date'],
            'invoice_file_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'payment_method' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::PAYMENT_METHODS))],
            'payment_date' => ['sometimes', 'nullable', 'date'],
            'purchase_order_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::STATUSES))],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'code_mode' => ['sometimes', 'nullable', Rule::in(array_keys(AssetRegisterService::CODE_MODES))],
            'school_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'salvage_value' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'depreciation_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetCategory::METHODS))],
            'depreciation_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'useful_life_years' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:1000'],
            'depreciation_start_date' => ['sometimes', 'nullable', 'date'],
            'warranty' => ['sometimes', 'nullable', 'array'],
            'warranty.warranty_period_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1200'],
            'warranty.warranty_start_date' => ['sometimes', 'nullable', 'date'],
            'warranty.warranty_expiry_date' => ['sometimes', 'nullable', 'date'],
            'warranty.warranty_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetWarranty::TYPES))],
            'warranty.warranty_provider' => ['sometimes', 'nullable', Rule::in(array_keys(AssetWarranty::PROVIDERS))],
            'warranty.warranty_provider_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'warranty.warranty_card_file_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'warranty.warranty_terms' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'warranty.amc_provider' => ['sometimes', 'nullable', 'string', 'max:200'],
            'warranty.amc_start_date' => ['sometimes', 'nullable', 'date'],
            'warranty.amc_expiry_date' => ['sometimes', 'nullable', 'date'],
            'warranty.amc_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'warranty.amc_document_file_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'photos' => ['sometimes', 'nullable', 'array'],
            'photos.*.file_path' => ['required', 'string', 'max:500'],
            'photos.*.angle' => ['sometimes', 'nullable', 'string', 'max:50'],
            'photos.*.caption' => ['sometimes', 'nullable', 'string', 'max:200'],
            'photos.*.is_primary' => ['sometimes', 'boolean'],
            'photos.*.sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ];
    }

    private function labelRules(bool $bulk): array
    {
        $rules = [
            'size' => ['sometimes', 'nullable', Rule::in(array_keys(AssetRegisterService::LABEL_SIZES))],
            'custom_width_mm' => ['sometimes', 'nullable', 'numeric', 'min:10', 'max:300'],
            'custom_height_mm' => ['sometimes', 'nullable', 'numeric', 'min:10', 'max:300'],
            'copies' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
            'printer_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetRegisterService::PRINTER_TYPES))],
            'include_barcode' => ['sometimes', 'nullable'],
            'include_qr' => ['sometimes', 'nullable'],
        ];
        if (! $bulk) {
            return $rules;
        }

        return $rules + [
            'asset_ids' => ['sometimes', 'nullable', 'array'],
            'asset_ids.*' => ['uuid'],
            'filters' => ['sometimes', 'nullable', 'array'],
            'filters.search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'filters.category_id' => ['sometimes', 'nullable', 'uuid'],
            'filters.department_id' => ['sometimes', 'nullable', 'uuid'],
            'filters.status' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::STATUSES))],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::STATUSES))],
        ];
    }
}
