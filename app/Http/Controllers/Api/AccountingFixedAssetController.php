<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingAssetAudit;
use App\Models\AccountingAssetAuditItem;
use App\Models\AccountingAssetCategory;
use App\Models\AccountingAssetCheckout;
use App\Models\AccountingAssetDepreciation;
use App\Models\AccountingAssetDisposal;
use App\Models\AccountingAssetTransfer;
use App\Models\AccountingFixedAsset;
use App\Services\Accounting\AccountingFixedAssetService;
use Carbon\Carbon;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Fixed asset management: asset register with auto Asset ID and label, categories with SLM/WDV depreciation setup, monthly depreciation auto posting (Dr. Depreciation Expense / Cr. Accumulated Depreciation), asset schedule, disposals with gain/loss entries, location/person transfers, check-in/out, lost asset report and physical/annual audit with scan.', weight: 109)]
class AccountingFixedAssetController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingFixedAssetService $assets
    ) {
    }

    private function assetRules(bool $creating): array
    {
        return [
            'asset_category_id' => [$creating ? 'required' : 'sometimes', 'uuid'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'],
            'asset_code' => ['nullable', 'string', 'max:40'],
            'asset_tag' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'purchase_date' => ['nullable', 'date'],
            'purchase_price' => [$creating ? 'required' : 'sometimes', 'numeric', 'min:0.01'],
            'salvage_value' => ['nullable', 'numeric', 'min:0'],
            'vendor_id' => ['nullable', 'uuid'],
            'vendor_name' => ['nullable', 'string', 'max:200'],
            'vendor_contact' => ['nullable', 'string', 'max:150'],
            'invoice_number' => ['nullable', 'string', 'max:100'],
            'invoice_path' => ['nullable', 'string', 'max:500'],
            'warranty_period_months' => ['nullable', 'integer', 'min:0', 'max:600'],
            'warranty_expiry_date' => ['nullable', 'date'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'chassis_number' => ['nullable', 'string', 'max:120'],
            'model_number' => ['nullable', 'string', 'max:120'],
            'department' => ['nullable', 'string', 'max:150'],
            'location_building' => ['nullable', 'string', 'max:150'],
            'location_floor' => ['nullable', 'string', 'max:80'],
            'location_room' => ['nullable', 'string', 'max:100'],
            'responsible_person_id' => ['nullable', 'uuid'],
            'responsible_person_name' => ['nullable', 'string', 'max:150'],
            'asset_account_id' => ['nullable', 'uuid'],
            'depreciation_method' => ['nullable', Rule::in(AccountingAssetCategory::METHODS)],
            'rate_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'useful_life_years' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'depreciation_start_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in([
                AccountingFixedAsset::STATUS_ACTIVE,
                AccountingFixedAsset::STATUS_IDLE,
                AccountingFixedAsset::STATUS_UNDER_REPAIR,
            ])],
            'photo_path' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_demo' => ['nullable', 'boolean'],
        ];
    }

    // �� Categories ����������������������������������������������������

    public function indexCategories(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset categories.', 403);
        }
        $tenantId = $request->user()->tenant_id;
        $this->assets->ensureCategories($tenantId, $request->user()->id);

        $validated = $request->validate([
            'is_active' => ['nullable', 'boolean'],
        ]);

        $query = AccountingAssetCategory::where('tenant_id', $tenantId)
            ->with(['assetAccount:id,code,name_en', 'accumulatedDepreciationAccount:id,code,name_en'])
            ->withCount('assets');

        if (isset($validated['is_active'])) {
            $query->where('is_active', (bool) $validated['is_active']);
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('is_system')->orderBy('name')->get(),
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create asset categories.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['nullable', 'string', 'max:60'],
            'asset_account_id' => ['nullable', 'uuid'],
            'accumulated_depreciation_account_id' => ['nullable', 'uuid'],
            'depreciation_method' => ['nullable', Rule::in(AccountingAssetCategory::METHODS)],
            'rate_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'useful_life_years' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $category = $this->assets->createCategory($request->user()->tenant_id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset category created successfully.',
            'data' => $category,
        ], 201);
    }

    public function showCategory(Request $request, AccountingAssetCategory $category): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset categories.', 403);
        }
        $this->ensureAccountingTenant($request, $category->tenant_id);

        $category->load([
            'assetAccount:id,code,name_en',
            'accumulatedDepreciationAccount:id,code,name_en',
        ])->loadCount('assets');

        return response()->json(['status' => 'success', 'data' => $category]);
    }

    public function updateCategory(Request $request, AccountingAssetCategory $category): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update asset categories.', 403);
        }
        $this->ensureAccountingTenant($request, $category->tenant_id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'slug' => ['sometimes', 'required', 'string', 'max:60'],
            'asset_account_id' => ['nullable', 'uuid'],
            'accumulated_depreciation_account_id' => ['nullable', 'uuid'],
            'depreciation_method' => ['sometimes', Rule::in(AccountingAssetCategory::METHODS)],
            'rate_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'useful_life_years' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $updated = $this->assets->updateCategory($category, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset category updated successfully.',
            'data' => $updated,
        ]);
    }

    public function destroyCategory(Request $request, AccountingAssetCategory $category): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to delete asset categories.', 403);
        }
        $this->ensureAccountingTenant($request, $category->tenant_id);

        try {
            $this->assets->deleteCategory($category);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset category deleted successfully.',
        ]);
    }

    // �� Assets �������������������������������������������������������

    public function indexAssets(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view fixed assets.', 403);
        }

        $validated = $request->validate([
            'asset_category_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(AccountingFixedAsset::STATUSES)],
            'is_fully_depreciated' => ['nullable', 'boolean'],
            'department' => ['nullable', 'string', 'max:150'],
            'location_building' => ['nullable', 'string', 'max:150'],
            'purchase_date_from' => ['nullable', 'date'],
            'purchase_date_to' => ['nullable', 'date', 'after_or_equal:purchase_date_from'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingFixedAsset::where('tenant_id', $request->user()->tenant_id)
            ->with(['category:id,name,slug,depreciation_method,rate_percent', 'assetAccount:id,code,name_en', 'vendor:id,code,name']);

        if (! empty($validated['asset_category_id'])) {
            $query->where('asset_category_id', $validated['asset_category_id']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (isset($validated['is_fully_depreciated'])) {
            $query->where('is_fully_depreciated', (bool) $validated['is_fully_depreciated']);
        }
        if (! empty($validated['department'])) {
            $query->where('department', $validated['department']);
        }
        if (! empty($validated['location_building'])) {
            $query->where('location_building', $validated['location_building']);
        }
        if (! empty($validated['purchase_date_from'])) {
            $query->whereDate('purchase_date', '>=', $validated['purchase_date_from']);
        }
        if (! empty($validated['purchase_date_to'])) {
            $query->whereDate('purchase_date', '<=', $validated['purchase_date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('asset_code', 'like', '%'.$search.'%')
                    ->orWhere('asset_tag', 'like', '%'.$search.'%')
                    ->orWhere('name', 'like', '%'.$search.'%')
                    ->orWhere('serial_number', 'like', '%'.$search.'%')
                    ->orWhere('model_number', 'like', '%'.$search.'%')
                    ->orWhere('responsible_person_name', 'like', '%'.$search.'%');
            });
        }

        $assets = $query->orderBy('asset_code')->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $assets]);
    }

    public function storeAsset(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create fixed assets.', 403);
        }

        $validated = $request->validate($this->assetRules(true));

        try {
            $asset = $this->assets->createAsset($request->user()->tenant_id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Fixed asset registered successfully.',
            'data' => $asset,
        ], 201);
    }

    public function nextCode(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to preview asset codes.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);

        return response()->json([
            'status' => 'success',
            'data' => [
                'year' => $year,
                'asset_code' => $this->assets->nextAssetCode($request->user()->tenant_id, $year),
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the asset summary.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->assets->assetSummary($request->user()->tenant_id),
        ]);
    }

    public function schedule(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the asset schedule.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->assets->assetSchedule(
                $request->user()->tenant_id,
                isset($validated['year']) ? (int) $validated['year'] : null
            ),
        ]);
    }

    public function fullyDepreciated(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view fully depreciated assets.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->assets->fullyDepreciatedAssets($request->user()->tenant_id),
        ]);
    }

    public function lostReport(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the lost asset report.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->assets->lostAssetsReport($request->user()->tenant_id),
        ]);
    }

    public function showAsset(Request $request, AccountingFixedAsset $asset): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view fixed assets.', 403);
        }
        $this->ensureAccountingTenant($request, $asset->tenant_id);

        $asset->load([
            'category.assetAccount:id,code,name_en',
            'category.accumulatedDepreciationAccount:id,code,name_en',
            'assetAccount:id,code,name_en',
            'vendor:id,code,name',
            'depreciations' => fn ($q) => $q->orderByDesc('period_month')->limit(24),
            'disposals',
            'transfers',
            'checkouts',
        ]);

        return response()->json(['status' => 'success', 'data' => $asset]);
    }

    public function updateAsset(Request $request, AccountingFixedAsset $asset): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update fixed assets.', 403);
        }
        $this->ensureAccountingTenant($request, $asset->tenant_id);

        $validated = $request->validate($this->assetRules(false));

        try {
            $updated = $this->assets->updateAsset($asset, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Fixed asset updated successfully.',
            'data' => $updated,
        ]);
    }

    public function destroyAsset(Request $request, AccountingFixedAsset $asset): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to delete fixed assets.', 403);
        }
        $this->ensureAccountingTenant($request, $asset->tenant_id);

        try {
            $this->assets->deleteAsset($asset);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Fixed asset deleted successfully.',
        ]);
    }

    public function label(Request $request, AccountingFixedAsset $asset): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to print asset labels.', 403);
        }
        $this->ensureAccountingTenant($request, $asset->tenant_id);

        return response()->json(['status' => 'success', 'data' => $this->assets->assetLabel($asset)]);
    }

    public function depreciationPreview(Request $request, AccountingFixedAsset $asset): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to preview asset depreciation.', 403);
        }
        $this->ensureAccountingTenant($request, $asset->tenant_id);

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        try {
            $preview = $this->assets->calculateMonthlyDepreciation($asset, Carbon::create($year, $month, 1));
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => array_merge($preview, [
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'period_month' => sprintf('%04d-%02d', $year, $month),
            ]),
        ]);
    }

    public function depreciationHistory(Request $request, AccountingFixedAsset $asset): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset depreciation history.', 403);
        }
        $this->ensureAccountingTenant($request, $asset->tenant_id);

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->assets->assetDepreciationHistory(
                $asset,
                isset($validated['year']) ? (int) $validated['year'] : null
            ),
        ]);
    }

    public function postDepreciation(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to post depreciation.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'asset_id' => ['nullable', 'uuid'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        try {
            $result = $this->assets->postDepreciation(
                $request->user()->tenant_id,
                $year,
                $month,
                $request->user()->id,
                $validated['asset_id'] ?? null
            );
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Depreciation posting completed.',
            'data' => $result,
        ]);
    }

    public function indexDepreciation(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view depreciation records.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'asset_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingAssetDepreciation::where('tenant_id', $request->user()->tenant_id)
            ->with([
                'asset:id,asset_code,name,asset_category_id',
                'asset.category:id,name',
                'voucher:id,voucher_number,voucher_type,voucher_date,status',
            ]);

        if (isset($validated['year'], $validated['month'])) {
            $query->where('period_month', sprintf('%04d-%02d', $validated['year'], $validated['month']));
        } elseif (isset($validated['year'])) {
            $query->where('period_month', 'like', $validated['year'].'-%');
        }
        if (! empty($validated['asset_id'])) {
            $query->where('asset_id', $validated['asset_id']);
        }

        $records = $query->orderByDesc('period_month')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $records]);
    }

    // �� Disposals �����������������������������������������������������

    public function indexDisposals(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset disposals.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in([
                AccountingAssetDisposal::STATUS_PENDING,
                AccountingAssetDisposal::STATUS_APPROVED,
                AccountingAssetDisposal::STATUS_REJECTED,
            ])],
            'disposal_type' => ['nullable', Rule::in(AccountingAssetDisposal::TYPES)],
            'asset_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingAssetDisposal::where('tenant_id', $request->user()->tenant_id)
            ->with([
                'asset:id,asset_code,name,asset_category_id,status',
                'asset.category:id,name',
                'voucher:id,voucher_number,voucher_type,voucher_date,status',
            ]);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['disposal_type'])) {
            $query->where('disposal_type', $validated['disposal_type']);
        }
        if (! empty($validated['asset_id'])) {
            $query->where('asset_id', $validated['asset_id']);
        }

        $disposals = $query->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $disposals]);
    }

    public function storeDisposal(Request $request, AccountingFixedAsset $asset): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to request asset disposals.', 403);
        }
        $this->ensureAccountingTenant($request, $asset->tenant_id);

        $validated = $request->validate([
            'disposal_type' => ['nullable', Rule::in(AccountingAssetDisposal::TYPES)],
            'disposal_date' => ['nullable', 'date'],
            'sale_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'buyer_name' => ['nullable', 'string', 'max:200'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'document_path' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $disposal = $this->assets->requestDisposal($asset, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset disposal requested successfully.',
            'data' => $disposal,
        ], 201);
    }

    public function showDisposal(Request $request, AccountingAssetDisposal $disposal): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset disposals.', 403);
        }
        $this->ensureAccountingTenant($request, $disposal->tenant_id);

        $disposal->load([
            'asset.category:id,name',
            'voucher.entries.account:id,code,name_en',
        ]);

        return response()->json(['status' => 'success', 'data' => $disposal]);
    }

    public function approveDisposal(Request $request, AccountingAssetDisposal $disposal): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can approve asset disposals.', 403);
        }
        $this->ensureAccountingTenant($request, $disposal->tenant_id);

        try {
            $approved = $this->assets->approveDisposal($disposal, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset disposal approved and posted successfully.',
            'data' => $approved,
        ]);
    }

    public function rejectDisposal(Request $request, AccountingAssetDisposal $disposal): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can reject asset disposals.', 403);
        }
        $this->ensureAccountingTenant($request, $disposal->tenant_id);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $rejected = $this->assets->rejectDisposal($disposal, $request->user()->id, $validated['reason'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset disposal rejected.',
            'data' => $rejected,
        ]);
    }

    // �� Transfers �����������������������������������������������������

    public function indexTransfers(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset transfers.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in([
                AccountingAssetTransfer::STATUS_PENDING,
                AccountingAssetTransfer::STATUS_APPROVED,
                AccountingAssetTransfer::STATUS_REJECTED,
            ])],
            'transfer_type' => ['nullable', Rule::in([
                AccountingAssetTransfer::TYPE_LOCATION,
                AccountingAssetTransfer::TYPE_PERSON,
            ])],
            'asset_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingAssetTransfer::where('tenant_id', $request->user()->tenant_id)
            ->with(['asset:id,asset_code,name,asset_category_id']);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['transfer_type'])) {
            $query->where('transfer_type', $validated['transfer_type']);
        }
        if (! empty($validated['asset_id'])) {
            $query->where('asset_id', $validated['asset_id']);
        }

        $transfers = $query->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $transfers]);
    }

    public function storeTransfer(Request $request, AccountingFixedAsset $asset): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to request asset transfers.', 403);
        }
        $this->ensureAccountingTenant($request, $asset->tenant_id);

        $validated = $request->validate([
            'transfer_type' => ['nullable', Rule::in([
                AccountingAssetTransfer::TYPE_LOCATION,
                AccountingAssetTransfer::TYPE_PERSON,
            ])],
            'to_building' => ['nullable', 'string', 'max:150'],
            'to_floor' => ['nullable', 'string', 'max:80'],
            'to_room' => ['nullable', 'string', 'max:100'],
            'to_person_id' => ['nullable', 'uuid'],
            'to_person_name' => ['nullable', 'string', 'max:150'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $transfer = $this->assets->requestTransfer($asset, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset transfer requested successfully.',
            'data' => $transfer,
        ], 201);
    }

    public function showTransfer(Request $request, AccountingAssetTransfer $transfer): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset transfers.', 403);
        }
        $this->ensureAccountingTenant($request, $transfer->tenant_id);

        $transfer->load(['asset.category:id,name']);

        return response()->json(['status' => 'success', 'data' => $transfer]);
    }

    public function approveTransfer(Request $request, AccountingAssetTransfer $transfer): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can approve asset transfers.', 403);
        }
        $this->ensureAccountingTenant($request, $transfer->tenant_id);

        try {
            $approved = $this->assets->approveTransfer($transfer, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset transfer approved successfully.',
            'data' => $approved,
        ]);
    }

    public function rejectTransfer(Request $request, AccountingAssetTransfer $transfer): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can reject asset transfers.', 403);
        }
        $this->ensureAccountingTenant($request, $transfer->tenant_id);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $rejected = $this->assets->rejectTransfer($transfer, $request->user()->id, $validated['reason'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset transfer rejected.',
            'data' => $rejected,
        ]);
    }

    // �� Check-in / Check-out �����������������������������������������

    public function indexCheckouts(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset checkouts.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in([
                AccountingAssetCheckout::STATUS_CHECKED_OUT,
                AccountingAssetCheckout::STATUS_RETURNED,
            ])],
            'asset_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingAssetCheckout::where('tenant_id', $request->user()->tenant_id)
            ->with(['asset:id,asset_code,name,asset_category_id']);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['asset_id'])) {
            $query->where('asset_id', $validated['asset_id']);
        }

        $checkouts = $query->orderByDesc('checked_out_at')->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $checkouts]);
    }

    public function storeCheckout(Request $request, AccountingFixedAsset $asset): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to check out assets.', 403);
        }
        $this->ensureAccountingTenant($request, $asset->tenant_id);

        $validated = $request->validate([
            'checked_out_by_user_id' => ['nullable', 'uuid'],
            'checked_out_by_name' => ['required', 'string', 'max:150'],
            'checked_out_at' => ['nullable', 'date'],
            'expected_return_at' => ['nullable', 'date', 'after_or_equal:checked_out_at'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $checkout = $this->assets->checkoutAsset($asset, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset checked out successfully.',
            'data' => $checkout,
        ], 201);
    }

    public function checkin(Request $request, AccountingAssetCheckout $checkout): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to check in assets.', 403);
        }
        $this->ensureAccountingTenant($request, $checkout->tenant_id);

        $validated = $request->validate([
            'received_by_user_id' => ['nullable', 'uuid'],
            'received_by_name' => ['nullable', 'string', 'max:150'],
            'checked_in_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $returned = $this->assets->checkinAsset($checkout, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset checked in successfully.',
            'data' => $returned,
        ]);
    }

    // �� Physical Audit �����������������������������������������������

    public function indexAudits(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset audits.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in([
                AccountingAssetAudit::STATUS_IN_PROGRESS,
                AccountingAssetAudit::STATUS_COMPLETED,
            ])],
            'audit_type' => ['nullable', Rule::in(AccountingAssetAudit::TYPES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingAssetAudit::where('tenant_id', $request->user()->tenant_id)
            ->withCount('items');

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['audit_type'])) {
            $query->where('audit_type', $validated['audit_type']);
        }

        $audits = $query->orderByDesc('audit_date')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $audits]);
    }

    public function storeAudit(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to start asset audits.', 403);
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'audit_type' => ['nullable', Rule::in(AccountingAssetAudit::TYPES)],
            'audit_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $audit = $this->assets->createAudit($request->user()->tenant_id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset audit started successfully.',
            'data' => $audit,
        ], 201);
    }

    public function showAudit(Request $request, AccountingAssetAudit $audit): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset audits.', 403);
        }
        $this->ensureAccountingTenant($request, $audit->tenant_id);

        $audit->load([
            'items' => fn ($q) => $q->orderBy('asset_code'),
            'items.asset:id,asset_code,name,asset_category_id',
            'items.asset.category:id,name',
        ]);

        return response()->json(['status' => 'success', 'data' => $audit]);
    }

    public function scanAuditItem(Request $request, AccountingAssetAudit $audit): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to scan assets for audits.', 403);
        }
        $this->ensureAccountingTenant($request, $audit->tenant_id);

        $validated = $request->validate([
            'audit_item_id' => ['nullable', 'uuid'],
            'asset_code' => ['nullable', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'asset_tag' => ['nullable', 'string', 'max:100'],
            'scan_status' => ['nullable', Rule::in([
                AccountingAssetAuditItem::SCAN_VERIFIED,
                AccountingAssetAuditItem::SCAN_MISPLACED,
                AccountingAssetAuditItem::SCAN_MISSING,
            ])],
            'scanned_location' => ['nullable', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $item = $this->assets->scanAuditItem($audit, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset audit item scanned successfully.',
            'data' => $item,
        ]);
    }

    public function auditReport(Request $request, AccountingAssetAudit $audit): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view asset audit reports.', 403);
        }
        $this->ensureAccountingTenant($request, $audit->tenant_id);

        return response()->json(['status' => 'success', 'data' => $this->assets->buildAuditReport($audit)]);
    }

    public function completeAudit(Request $request, AccountingAssetAudit $audit): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to complete asset audits.', 403);
        }
        $this->ensureAccountingTenant($request, $audit->tenant_id);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $completed = $this->assets->completeAudit($audit, $request->user()->id, $validated['notes'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset audit completed successfully.',
            'data' => $completed,
        ]);
    }
}
