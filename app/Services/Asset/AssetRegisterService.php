<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetAllocation;
use App\Models\AssetCategory;
use App\Models\AssetDepreciationEntry;
use App\Models\AssetPhoto;
use App\Models\AssetWarranty;
use App\Models\AssetWarrantyClaim;
use App\Models\Department;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Asset\Concerns\AssetHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AssetRegisterService
{
    use AssetHelpers;

    public const LABEL_SIZES = [
        'standard' => ['label' => 'Standard Sticker (50x30mm)', 'width_mm' => 50, 'height_mm' => 30],
        'large' => ['label' => 'Large Label (70x50mm)', 'width_mm' => 70, 'height_mm' => 50],
        'custom' => ['label' => 'Custom Size', 'width_mm' => null, 'height_mm' => null],
    ];

    public const PRINTER_TYPES = [
        'thermal' => 'Thermal Printer',
        'standard' => 'Standard Printer',
    ];

    public const CODE_MODES = [
        'standard' => 'AST-YYYY-0001',
        'category' => 'Category Code-YYYY-001 (e.g. FUR-2025-001)',
        'school' => 'School Code + AST-YYYY-0001',
    ];

    public function meta(string $tenantId): array
    {
        app(AssetCategoryService::class)->ensureDefaults($tenantId);
        $warrantyAlerts = $this->alerts($tenantId);

        $statusCounts = Asset::where('tenant_id', $tenantId)
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->map(fn ($count) => (int) $count)
            ->all();

        return [
            'feature' => 'Asset Register',
            'statuses' => $this->keyOptions(Asset::STATUSES),
            'conditions' => $this->keyOptions(Asset::CONDITIONS),
            'payment_methods' => $this->keyOptions(Asset::PAYMENT_METHODS),
            'currencies' => $this->keyOptions(Asset::CURRENCIES),
            'label_sizes' => collect($this->LABEL_SIZES)->map(fn ($row, $value) => [
                'value' => $value,
                'label' => $row['label'],
                'width_mm' => $row['width_mm'],
                'height_mm' => $row['height_mm'],
            ])->values()->all(),
            'printer_types' => $this->keyOptions(self::PRINTER_TYPES),
            'depreciation_methods' => $this->keyOptions(AssetCategory::METHODS),
            'code_modes' => $this->keyOptions(self::CODE_MODES),
            'school_code' => $this->schoolCodeForTenant($tenantId),
            'warranty_types' => $this->keyOptions(AssetWarranty::TYPES),
            'warranty_providers' => $this->keyOptions(AssetWarranty::PROVIDERS),
            'claim_statuses' => $this->keyOptions(AssetWarrantyClaim::STATUSES),
            'departments' => Department::where('tenant_id', $tenantId)
                ->orderBy('name_en')
                ->get(['id', 'name_en', 'code'])
                ->map(fn (Department $d) => ['id' => $d->id, 'name_en' => $d->name_en, 'code' => $d->code])
                ->values()
                ->all(),
            'vendors' => Vendor::where('tenant_id', $tenantId)
                ->where('status', Vendor::STATUS_ACTIVE)
                ->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn (Vendor $v) => ['id' => $v->id, 'code' => $v->code, 'name' => $v->name])
                ->values()
                ->all(),
            'stats' => [
                'total_assets' => Asset::where('tenant_id', $tenantId)->count(),
                'total_purchase_value' => round((float) Asset::where('tenant_id', $tenantId)->sum('purchase_price'), 2),
                'total_accumulated_depreciation' => round((float) Asset::where('tenant_id', $tenantId)->sum('accumulated_depreciation'), 2),
                'total_net_book_value' => round((float) Asset::where('tenant_id', $tenantId)->sum('current_book_value'), 2),
                'active_count' => $statusCounts[Asset::STATUS_ACTIVE] ?? 0,
                'idle_count' => $statusCounts[Asset::STATUS_IDLE] ?? 0,
                'in_use_count' => $statusCounts[Asset::STATUS_IN_USE] ?? 0,
                'under_repair_count' => $statusCounts[Asset::STATUS_UNDER_REPAIR] ?? 0,
                'maintenance_queue_count' => $statusCounts[Asset::STATUS_MAINTENANCE_QUEUE] ?? 0,
                'disposed_count' => $statusCounts[Asset::STATUS_DISPOSED] ?? 0,
                'lost_stolen_count' => $statusCounts[Asset::STATUS_LOST_STOLEN] ?? 0,
                'status_counts' => $statusCounts,
                'total_categories' => AssetCategory::where('tenant_id', $tenantId)->count(),
                'warranty_alert_count' => count($warrantyAlerts['warranty_alerts']),
                'amc_alert_count' => count($warrantyAlerts['amc_alerts']),
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = Asset::where('tenant_id', $tenantId)
            ->with(['category:id,name_en,code', 'department:id,name_en,code', 'warranty', 'photos'])
            ->withCount(['photos as photos_count'])
            ->withCount(['warrantyClaims as open_claims_count' => fn ($q) => $q->whereIn('claim_status', AssetWarrantyClaim::OPEN_STATUSES)]);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name_en', 'ilike', "%{$search}%")
                    ->orWhere('name_bn', 'ilike', "%{$search}%")
                    ->orWhere('asset_code', 'ilike', "%{$search}%")
                    ->orWhere('category_asset_code', 'ilike', "%{$search}%")
                    ->orWhere('asset_tag_number', 'ilike', "%{$search}%")
                    ->orWhere('serial_number', 'ilike', "%{$search}%")
                    ->orWhere('model_number', 'ilike', "%{$search}%")
                    ->orWhere('manufacturer', 'ilike', "%{$search}%")
                    ->orWhere('brand', 'ilike', "%{$search}%")
                    ->orWhere('location', 'ilike', "%{$search}%");
            });
        }
        if (! empty($filters['category_id'])) {
            $categoryIds = $this->categoryIdsWithDescendants($tenantId, (string) $filters['category_id']);
            $query->whereIn('category_id', $categoryIds);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['condition_at_purchase'])) {
            $query->where('condition_at_purchase', $filters['condition_at_purchase']);
        }
        if (! empty($filters['department_id'])) {
            $query->where('department_id', $filters['department_id']);
        }
        if (! empty($filters['purchase_currency'])) {
            $query->where('purchase_currency', $filters['purchase_currency']);
        }
        if (! empty($filters['payment_method'])) {
            $query->where('payment_method', $filters['payment_method']);
        }
        if (! empty($filters['supplier_vendor_id'])) {
            $query->where('supplier_vendor_id', $filters['supplier_vendor_id']);
        }
        if (! empty($filters['purchase_year'])) {
            $year = (int) $filters['purchase_year'];
            $query->whereBetween('purchase_date', ["{$year}-01-01", "{$year}-12-31"]);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('purchase_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('purchase_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['warranty_expiring'])) {
            $days = max(1, (int) ($filters['warranty_days'] ?? 30));
            $today = Carbon::today()->toDateString();
            $cutoff = Carbon::today()->addDays($days)->toDateString();
            $query->whereHas('warranty', fn ($q) => $q->whereNotNull('warranty_expiry_date')
                ->whereBetween('warranty_expiry_date', [$today, $cutoff]));
        }
        if (! empty($filters['amc_expiring'])) {
            $days = max(1, (int) ($filters['amc_days'] ?? 30));
            $today = Carbon::today()->toDateString();
            $cutoff = Carbon::today()->addDays($days)->toDateString();
            $query->whereHas('warranty', fn ($q) => $q->whereNotNull('amc_expiry_date')
                ->whereBetween('amc_expiry_date', [$today, $cutoff]));
        }

        $sortBy = (string) ($filters['sort_by'] ?? 'created_at');
        $allowedSort = ['created_at', 'updated_at', 'asset_code', 'name_en', 'purchase_date', 'purchase_price', 'current_book_value', 'status'];
        if (! in_array($sortBy, $allowedSort, true)) {
            $sortBy = 'created_at';
        }
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        return $query->orderBy($sortBy, $sortDir)
            ->orderBy('id')
            ->paginate($perPage)
            ->through(fn (Asset $asset) => $this->payload($asset, false));
    }

    public function create(string $tenantId, array $data, User $actor): array
    {
        app(AssetCategoryService::class)->ensureDefaults($tenantId, $actor);
        $category = $this->findAssetCategory($tenantId, (string) ($data['category_id'] ?? ''));
        if ($category->status !== AssetCategory::STATUS_ACTIVE) {
            $this->fail('category_id', 'Selected asset category is inactive.');
        }
        if (! empty($data['department_id'])) {
            $department = Department::where('tenant_id', $tenantId)->find($data['department_id']);
            if (! $department) {
                $this->fail('department_id', 'Department not found.');
            }
        }
        $vendor = null;
        if (! empty($data['supplier_vendor_id'])) {
            $vendor = Vendor::where('tenant_id', $tenantId)->find($data['supplier_vendor_id']);
            if (! $vendor) {
                $this->fail('supplier_vendor_id', 'Supplier/Vendor not found.');
            }
        }
        $name = trim((string) ($data['name_en'] ?? ''));
        if ($name === '') {
            $this->fail('name_en', 'Asset name is required.');
        }
        if (empty($data['purchase_date'])) {
            $this->fail('purchase_date', 'Purchase date is required.');
        }
        $purchaseDate = Carbon::parse($data['purchase_date'])->startOfDay();
        $price = round((float) ($data['purchase_price'] ?? 0), 2);
        if ($price < 0) {
            $this->fail('purchase_price', 'Purchase price cannot be negative.');
        }
        $salvage = round((float) ($data['salvage_value'] ?? 0), 2);
        if ($salvage < 0 || ($price > 0 && $salvage >= $price) || ($price <= 0 && $salvage > 0)) {
            $this->fail('salvage_value', 'Salvage value must be >= 0 and less than the purchase price.');
        }
        $condition = $data['condition_at_purchase'] ?? Asset::CONDITION_NEW;
        if (! array_key_exists($condition, Asset::CONDITIONS)) {
            $this->fail('condition_at_purchase', 'Invalid condition at purchase.');
        }
        $currency = strtoupper((string) ($data['purchase_currency'] ?? 'BDT'));
        if (! array_key_exists($currency, Asset::CURRENCIES)) {
            $this->fail('purchase_currency', 'Purchase currency must be BDT or USD.');
        }
        $paymentMethod = $data['payment_method'] ?? null;
        if ($paymentMethod !== null && ! array_key_exists($paymentMethod, Asset::PAYMENT_METHODS)) {
            $this->fail('payment_method', 'Invalid payment method.');
        }
        $status = $data['status'] ?? Asset::STATUS_ACTIVE;
        if (! array_key_exists($status, Asset::STATUSES)) {
            $this->fail('status', 'Invalid asset status.');
        }
        $method = $data['depreciation_method'] ?? null;
        if ($method !== null && ! array_key_exists($method, AssetCategory::METHODS)) {
            $this->fail('depreciation_method', 'Depreciation method must be SLM or WDV.');
        }
        $rate = isset($data['depreciation_rate']) && $data['depreciation_rate'] !== null ? round((float) $data['depreciation_rate'], 2) : null;
        if ($rate !== null && ($rate < 0 || $rate > 100)) {
            $this->fail('depreciation_rate', 'Depreciation rate must be between 0 and 100.');
        }
        $life = isset($data['useful_life_years']) && $data['useful_life_years'] !== null ? round((float) $data['useful_life_years'], 2) : null;
        if ($life !== null && $life <= 0) {
            $this->fail('useful_life_years', 'Useful life must be greater than zero.');
        }
        $codeMode = $data['code_mode'] ?? 'standard';
        if (! array_key_exists($codeMode, self::CODE_MODES)) {
            $this->fail('code_mode', 'Invalid asset code mode.');
        }
        $schoolCode = $this->schoolCodeForTenant($tenantId);
        if (! empty($data['school_code'])) {
            $customSchoolCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $data['school_code']));
            if ($customSchoolCode !== '') {
                $schoolCode = substr($customSchoolCode, 0, 20);
            }
        }
        $depStart = ! empty($data['depreciation_start_date'])
            ? Carbon::parse($data['depreciation_start_date'])->toDateString()
            : $purchaseDate->toDateString();

        $asset = DB::transaction(function () use (
            $tenantId, $data, $actor, $category, $vendor, $name, $purchaseDate, $price, $salvage,
            $condition, $currency, $paymentMethod, $status, $method, $rate, $life, $codeMode, $schoolCode, $depStart
        ) {
            $this->lockTenant($tenantId);
            $year = (int) $purchaseDate->year;
            $categoryAssetCode = $this->nextCategoryAssetCode($tenantId, $category, $year);
            if ($codeMode === 'category') {
                $assetCode = $categoryAssetCode;
            } elseif ($codeMode === 'school') {
                $assetCode = $this->nextAssetSequence($tenantId, (string) $year, $schoolCode.'-AST-');
            } else {
                $assetCode = $this->nextAssetSequence($tenantId, (string) $year, 'AST-');
            }
            if (Asset::where('tenant_id', $tenantId)->where('asset_code', $assetCode)->exists()) {
                $this->fail('asset_code', 'Generated asset code already exists.');
            }

            $supplierName = $this->cleanString($data['supplier_name'] ?? null) ?? $vendor?->name;
            $asset = Asset::create([
                'tenant_id' => $tenantId,
                'branch_id' => $data['branch_id'] ?? null,
                'category_id' => $category->id,
                'department_id' => $data['department_id'] ?? null,
                'name_en' => $name,
                'name_bn' => $this->cleanString($data['name_bn'] ?? null),
                'asset_code' => $assetCode,
                'category_asset_code' => $categoryAssetCode,
                'school_code' => $schoolCode,
                'asset_tag_number' => $this->cleanString($data['asset_tag_number'] ?? null),
                'description' => $this->cleanString($data['description'] ?? null),
                'model_number' => $this->cleanString($data['model_number'] ?? null),
                'specification' => $this->cleanString($data['specification'] ?? null),
                'serial_number' => $this->cleanString($data['serial_number'] ?? null),
                'manufacturer' => $this->cleanString($data['manufacturer'] ?? null),
                'brand' => $this->cleanString($data['brand'] ?? null),
                'color' => $this->cleanString($data['color'] ?? null),
                'size' => $this->cleanString($data['size'] ?? null),
                'condition_at_purchase' => $condition,
                'purchase_date' => $purchaseDate->toDateString(),
                'purchase_price' => $price,
                'purchase_currency' => $currency,
                'supplier_vendor_id' => $vendor?->id,
                'supplier_name' => $supplierName,
                'invoice_number' => $this->cleanString($data['invoice_number'] ?? null),
                'invoice_date' => ! empty($data['invoice_date']) ? Carbon::parse($data['invoice_date'])->toDateString() : null,
                'invoice_file_path' => $this->cleanString($data['invoice_file_path'] ?? null),
                'payment_method' => $paymentMethod,
                'payment_date' => ! empty($data['payment_date']) ? Carbon::parse($data['payment_date'])->toDateString() : null,
                'purchase_order_reference' => $this->cleanString($data['purchase_order_reference'] ?? null),
                'status' => $status,
                'location' => $this->cleanString($data['location'] ?? null),
                'notes' => $this->cleanString($data['notes'] ?? null),
                'barcode_value' => $assetCode,
                'salvage_value' => $salvage,
                'depreciation_method' => $method,
                'depreciation_rate' => $rate,
                'useful_life_years' => $life,
                'depreciation_start_date' => $depStart,
                'accumulated_depreciation' => 0,
                'current_book_value' => $price,
                'is_fully_depreciated' => false,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $asset->update(['qr_code_value' => 'ASSET|'.$asset->asset_code.'|'.$asset->id]);

            if (! empty($data['warranty']) && is_array($data['warranty'])) {
                $this->saveWarrantyRecord($asset, $data['warranty'], $actor);
            }
            if (! empty($data['photos']) && is_array($data['photos'])) {
                $this->createPhotos($asset, $data['photos']);
            }

            return $asset;
        });

        $this->assetLogAudit($tenantId, $actor, 'asset_created', 'asset', $asset->id, null, [
            'asset_code' => $asset->asset_code,
            'name_en' => $asset->name_en,
            'category_id' => $asset->category_id,
            'purchase_price' => $price,
            'status' => $status,
        ]);

        return $this->show($tenantId, $asset->id);
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $asset = $this->findAsset($tenantId, $id);
        $old = $asset->only([
            'category_id', 'department_id', 'name_en', 'name_bn', 'asset_tag_number', 'description',
            'model_number', 'specification', 'serial_number', 'manufacturer', 'brand', 'color', 'size',
            'condition_at_purchase', 'purchase_date', 'purchase_price', 'purchase_currency', 'supplier_name',
            'invoice_number', 'invoice_date', 'invoice_file_path', 'payment_method', 'payment_date',
            'purchase_order_reference', 'status', 'location', 'notes', 'salvage_value', 'depreciation_method',
            'depreciation_rate', 'useful_life_years', 'depreciation_start_date',
        ]);
        $hasEntries = AssetDepreciationEntry::where('tenant_id', $tenantId)->where('asset_id', $asset->id)->exists();
        if ($hasEntries) {
            $priceChanged = array_key_exists('purchase_price', $data)
                && round((float) $data['purchase_price'], 2) !== round((float) $asset->purchase_price, 2);
            $dateChanged = array_key_exists('purchase_date', $data)
                && ! empty($data['purchase_date'])
                && Carbon::parse($data['purchase_date'])->toDateString() !== $asset->purchase_date?->toDateString();
            if ($priceChanged || $dateChanged) {
                $this->fail('purchase_price', 'Purchase price/date cannot be changed after depreciation entries exist.');
            }
        }
        $updates = [];
        if (array_key_exists('category_id', $data)) {
            $category = $this->findAssetCategory($tenantId, (string) $data['category_id']);
            if ($category->status !== AssetCategory::STATUS_ACTIVE) {
                $this->fail('category_id', 'Selected asset category is inactive.');
            }
            $updates['category_id'] = $category->id;
        }
        if (array_key_exists('department_id', $data)) {
            if ($data['department_id'] !== null) {
                if (! Department::where('tenant_id', $tenantId)->where('id', $data['department_id'])->exists()) {
                    $this->fail('department_id', 'Department not found.');
                }
            }
            $updates['department_id'] = $data['department_id'];
        }
        if (array_key_exists('supplier_vendor_id', $data)) {
            if ($data['supplier_vendor_id'] !== null) {
                $vendor = Vendor::where('tenant_id', $tenantId)->find($data['supplier_vendor_id']);
                if (! $vendor) {
                    $this->fail('supplier_vendor_id', 'Supplier/Vendor not found.');
                }
                if (! array_key_exists('supplier_name', $data) || blank($data['supplier_name'])) {
                    $updates['supplier_name'] = $vendor->name;
                }
            }
            $updates['supplier_vendor_id'] = $data['supplier_vendor_id'];
        }
        if (array_key_exists('name_en', $data)) {
            $name = trim((string) $data['name_en']);
            if ($name === '') {
                $this->fail('name_en', 'Asset name is required.');
            }
            $updates['name_en'] = $name;
        }
        foreach ([
            'name_bn', 'asset_tag_number', 'description', 'model_number', 'specification', 'serial_number',
            'manufacturer', 'brand', 'color', 'size', 'supplier_name', 'invoice_number', 'invoice_file_path',
            'purchase_order_reference', 'location', 'notes',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $this->cleanString($data[$field]);
            }
        }
        foreach (['invoice_date', 'payment_date', 'depreciation_start_date'] as $dateField) {
            if (array_key_exists($dateField, $data)) {
                $updates[$dateField] = ! empty($data[$dateField]) ? Carbon::parse($data[$dateField])->toDateString() : null;
            }
        }
        if (array_key_exists('condition_at_purchase', $data)) {
            if (! array_key_exists($data['condition_at_purchase'], Asset::CONDITIONS)) {
                $this->fail('condition_at_purchase', 'Invalid condition at purchase.');
            }
            $updates['condition_at_purchase'] = $data['condition_at_purchase'];
        }
        if (array_key_exists('purchase_date', $data)) {
            $updates['purchase_date'] = Carbon::parse($data['purchase_date'])->toDateString();
        }
        $newPrice = (float) $asset->purchase_price;
        if (array_key_exists('purchase_price', $data)) {
            $newPrice = round((float) $data['purchase_price'], 2);
            if ($newPrice < 0) {
                $this->fail('purchase_price', 'Purchase price cannot be negative.');
            }
            $updates['purchase_price'] = $newPrice;
        }
        if (array_key_exists('purchase_currency', $data)) {
            $currency = strtoupper((string) $data['purchase_currency']);
            if (! array_key_exists($currency, Asset::CURRENCIES)) {
                $this->fail('purchase_currency', 'Purchase currency must be BDT or USD.');
            }
            $updates['purchase_currency'] = $currency;
        }
        if (array_key_exists('payment_method', $data)) {
            $pm = $data['payment_method'];
            if ($pm !== null && ! array_key_exists($pm, Asset::PAYMENT_METHODS)) {
                $this->fail('payment_method', 'Invalid payment method.');
            }
            $updates['payment_method'] = $pm;
        }
        if (array_key_exists('status', $data)) {
            if (! array_key_exists($data['status'], Asset::STATUSES)) {
                $this->fail('status', 'Invalid asset status.');
            }
            $updates['status'] = $data['status'];
        }
        if (array_key_exists('depreciation_method', $data)) {
            $method = $data['depreciation_method'];
            if ($method !== null && ! array_key_exists($method, AssetCategory::METHODS)) {
                $this->fail('depreciation_method', 'Depreciation method must be SLM or WDV.');
            }
            $updates['depreciation_method'] = $method;
        }
        if (array_key_exists('depreciation_rate', $data)) {
            $rate = $data['depreciation_rate'] !== null ? round((float) $data['depreciation_rate'], 2) : null;
            if ($rate !== null && ($rate < 0 || $rate > 100)) {
                $this->fail('depreciation_rate', 'Depreciation rate must be between 0 and 100.');
            }
            $updates['depreciation_rate'] = $rate;
        }
        if (array_key_exists('useful_life_years', $data)) {
            $life = $data['useful_life_years'] !== null ? round((float) $data['useful_life_years'], 2) : null;
            if ($life !== null && $life <= 0) {
                $this->fail('useful_life_years', 'Useful life must be greater than zero.');
            }
            $updates['useful_life_years'] = $life;
        }
        $newSalvage = (float) $asset->salvage_value;
        if (array_key_exists('salvage_value', $data)) {
            $newSalvage = round((float) $data['salvage_value'], 2);
            if ($newSalvage < 0 || ($newPrice > 0 && $newSalvage >= $newPrice) || ($newPrice <= 0 && $newSalvage > 0)) {
                $this->fail('salvage_value', 'Salvage value must be >= 0 and less than the purchase price.');
            }
            $updates['salvage_value'] = $newSalvage;
        }
        if ($newSalvage !== (float) $asset->salvage_value && ! array_key_exists('salvage_value', $updates)) {
            if ($newSalvage < 0 || ($newPrice > 0 && $newSalvage >= $newPrice)) {
                $this->fail('salvage_value', 'Salvage value must be >= 0 and less than the purchase price.');
            }
        }
        if (array_key_exists('purchase_price', $data) || array_key_exists('salvage_value', $data)) {
            $accumulated = round((float) $asset->accumulated_depreciation, 2);
            $book = round(max(0.0, $newPrice - $accumulated), 2);
            $updates['current_book_value'] = $book;
            $updates['is_fully_depreciated'] = $newPrice > 0 && $accumulated >= round($newPrice - $newSalvage, 2) - 0.004;
        }
        $updates['updated_by'] = $actor->id;

        DB::transaction(function () use ($tenantId, $asset, $updates, $data, $actor) {
            if (isset($updates['category_id']) && $updates['category_id'] !== $asset->category_id) {
                $this->lockTenant($tenantId);
                $category = $this->findAssetCategory($tenantId, (string) $updates['category_id']);
                $year = (int) Carbon::parse($asset->purchase_date ?? now())->year;
                $updates['category_asset_code'] = $this->nextCategoryAssetCode($tenantId, $category, $year);
            }
            $asset->update($updates);
            if (! empty($data['warranty']) && is_array($data['warranty'])) {
                $this->saveWarrantyRecord($asset->fresh(), $data['warranty'], $actor);
            }
            if (! empty($data['photos']) && is_array($data['photos'])) {
                $this->createPhotos($asset->fresh(), $data['photos']);
            }
        });

        $asset = $asset->fresh();
        $this->assetLogAudit($tenantId, $actor, 'asset_updated', 'asset', $asset->id, $old, $asset->only(array_keys($old)));

        return $this->show($tenantId, $asset->id);
    }

    public function delete(string $tenantId, string $id, User $actor): array
    {
        $asset = $this->findAsset($tenantId, $id);
        if (AssetDepreciationEntry::where('tenant_id', $tenantId)->where('asset_id', $asset->id)
            ->where(function ($q) {
                $q->where('status', AssetDepreciationEntry::STATUS_POSTED)->orWhereNotNull('voucher_id');
            })->exists()) {
            $this->fail('asset', 'Asset has posted depreciation entries and cannot be deleted.');
        }
        if (AssetAllocation::where('tenant_id', $tenantId)->where('asset_id', $asset->id)->exists()) {
            $this->fail('asset', 'Asset has allocation history and cannot be deleted.');
        }
        $snapshot = $asset->only(['asset_code', 'name_en', 'category_id', 'purchase_price', 'status']);
        $asset->delete();
        $this->assetLogAudit($tenantId, $actor, 'asset_deleted', 'asset', $id, $snapshot, null);

        return ['deleted' => true, 'id' => $id];
    }

    public function show(string $tenantId, string $id): array
    {
        $asset = $this->findAsset($tenantId, $id);
        $asset->load([
            'category:id,name_en,name_bn,code,depreciation_rate,depreciation_method,useful_life_years,min_asset_value',
            'department:id,name_en,name_bn,code',
            'supplierVendor:id,code,name',
            'photos',
            'warranty',
            'warrantyClaims' => fn ($q) => $q->orderByDesc('claim_date')->orderByDesc('created_at'),
        ]);

        return $this->payload($asset, true);
    }

    public function photos(string $tenantId, string $assetId): array
    {
        $asset = $this->findAsset($tenantId, $assetId);

        return [
            'asset_id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'photos' => AssetPhoto::where('tenant_id', $tenantId)
                ->where('asset_id', $asset->id)
                ->orderBy('sort_order')
                ->orderBy('created_at')
                ->get()
                ->map(fn (AssetPhoto $p) => $this->photoPayload($p))
                ->values()
                ->all(),
        ];
    }

    public function addPhotos(string $tenantId, string $assetId, array $photos, User $actor): array
    {
        $asset = $this->findAsset($tenantId, $assetId);
        $created = DB::transaction(function () use ($asset, $photos) {
            $existingPrimary = AssetPhoto::where('tenant_id', $asset->tenant_id)
                ->where('asset_id', $asset->id)
                ->where('is_primary', true)
                ->exists();
            return $this->createPhotos($asset, $photos, $existingPrimary);
        });
        if ($created !== []) {
            $this->assetLogAudit($tenantId, $actor, 'asset_photo_added', 'asset', $asset->id, null, [
                'photo_ids' => array_column($created, 'id'),
                'count' => count($created),
            ]);
        }

        return [
            'asset_id' => $asset->id,
            'photos' => AssetPhoto::where('tenant_id', $tenantId)->where('asset_id', $asset->id)->orderBy('sort_order')->get()->map(fn (AssetPhoto $p) => $this->photoPayload($p))->values()->all(),
        ];
    }

    public function deletePhoto(string $tenantId, string $assetId, string $photoId, User $actor): array
    {
        $asset = $this->findAsset($tenantId, $assetId);
        $photo = $this->findAssetPhoto($tenantId, $asset->id, $photoId);
        $wasPrimary = (bool) $photo->is_primary;
        $snapshot = $this->photoPayload($photo);
        DB::transaction(function () use ($photo, $asset, $wasPrimary) {
            $photo->delete();
            if ($wasPrimary) {
                $next = AssetPhoto::where('tenant_id', $asset->tenant_id)
                    ->where('asset_id', $asset->id)
                    ->orderBy('sort_order')
                    ->orderBy('created_at')
                    ->first();
                if ($next) {
                    $next->update(['is_primary' => true]);
                }
            }
        });
        $this->assetLogAudit($tenantId, $actor, 'asset_photo_deleted', 'asset', $asset->id, $snapshot, null);

        return [
            'asset_id' => $asset->id,
            'photos' => AssetPhoto::where('tenant_id', $tenantId)->where('asset_id', $asset->id)->orderBy('sort_order')->get()->map(fn (AssetPhoto $p) => $this->photoPayload($p))->values()->all(),
        ];
    }

    public function setPrimaryPhoto(string $tenantId, string $assetId, string $photoId, User $actor): array
    {
        $asset = $this->findAsset($tenantId, $assetId);
        $photo = $this->findAssetPhoto($tenantId, $asset->id, $photoId);
        DB::transaction(function () use ($asset, $photo) {
            AssetPhoto::where('tenant_id', $asset->tenant_id)
                ->where('asset_id', $asset->id)
                ->update(['is_primary' => false]);
            $photo->update(['is_primary' => true]);
        });
        $this->assetLogAudit($tenantId, $actor, 'asset_photo_primary_set', 'asset', $asset->id, null, ['photo_id' => $photo->id]);

        return [
            'asset_id' => $asset->id,
            'photos' => AssetPhoto::where('tenant_id', $tenantId)->where('asset_id', $asset->id)->orderBy('sort_order')->get()->map(fn (AssetPhoto $p) => $this->photoPayload($p))->values()->all(),
        ];
    }

    public function barcodeQr(string $tenantId, string $id): array
    {
        $asset = $this->findAsset($tenantId, $id);
        if (! $asset->barcode_value) {
            $asset->update(['barcode_value' => $asset->asset_code]);
        }
        if (! $asset->qr_code_value) {
            $asset->update(['qr_code_value' => 'ASSET|'.$asset->asset_code.'|'.$asset->id]);
        }
        $asset->refresh();

        return [
            'asset_id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'asset_tag_number' => $asset->asset_tag_number,
            'barcode_value' => $asset->barcode_value,
            'qr_code_value' => $asset->qr_code_value,
            'barcode_svg' => $this->barcodeSvg((string) $asset->barcode_value),
            'qr_svg' => $this->qrSvg((string) $asset->qr_code_value),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function label(string $tenantId, string $id, array $options = []): array
    {
        $asset = $this->findAsset($tenantId, $id);
        $options = $this->normalizeLabelOptions($options);
        $tenant = Tenant::whereKey($tenantId)->first();
        $labels = [$this->labelRow($asset, $options, $tenant)];

        return [
            'count' => 1,
            'total_labels' => $options['copies'],
            'size' => $options['size'],
            'width_mm' => $options['width_mm'],
            'height_mm' => $options['height_mm'],
            'printer_type' => $options['printer_type'],
            'thermal_supported' => true,
            'labels' => $labels,
            'print_html' => $this->labelHtml($labels, $options, $tenant),
        ];
    }

    public function bulkLabels(string $tenantId, array $data): array
    {
        $options = $this->normalizeLabelOptions($data);
        $tenant = Tenant::whereKey($tenantId)->first();
        $query = Asset::where('tenant_id', $tenantId)
            ->with(['category:id,name_en,code', 'department:id,name_en,code']);
        if (! empty($data['asset_ids']) && is_array($data['asset_ids'])) {
            $query->whereIn('id', $data['asset_ids']);
        } else {
            $filters = is_array($data['filters'] ?? null) ? $data['filters'] : $data;
            if (! empty($filters['search'])) {
                $search = trim((string) $filters['search']);
                $query->where(function ($q) use ($search) {
                    $q->where('name_en', 'ilike', "%{$search}%")
                        ->orWhere('name_bn', 'ilike', "%{$search}%")
                        ->orWhere('asset_code', 'ilike', "%{$search}%")
                        ->orWhere('asset_tag_number', 'ilike', "%{$search}%");
                });
            }
            if (! empty($filters['category_id'])) {
                $query->whereIn('category_id', $this->categoryIdsWithDescendants($tenantId, (string) $filters['category_id']));
            }
            if (! empty($filters['status'])) {
                $query->where('status', $filters['status']);
            }
            if (! empty($filters['department_id'])) {
                $query->where('department_id', $filters['department_id']);
            }
        }

        $labels = [];
        $query->orderBy('asset_code')->chunk(200, function ($assets) use (&$labels, $options, $tenant) {
            foreach ($assets as $asset) {
                $labels[] = $this->labelRow($asset, $options, $tenant);
            }
        });

        return [
            'count' => count($labels),
            'total_labels' => count($labels) * $options['copies'],
            'size' => $options['size'],
            'width_mm' => $options['width_mm'],
            'height_mm' => $options['height_mm'],
            'printer_type' => $options['printer_type'],
            'thermal_supported' => true,
            'labels' => $labels,
            'print_html' => $this->labelHtml($labels, $options, $tenant),
        ];
    }

    public function warrantyShow(string $tenantId, string $id): array
    {
        $asset = $this->findAsset($tenantId, $id);
        $warranty = AssetWarranty::where('tenant_id', $tenantId)->where('asset_id', $asset->id)->first();

        return [
            'asset_id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'asset_name' => $asset->name_en,
            'purchase_date' => $asset->purchase_date?->toDateString(),
            'warranty' => $this->warrantyPayload($warranty),
            'warranty_expiry' => $this->expiryInfo($warranty?->warranty_expiry_date),
            'amc_expiry' => $this->expiryInfo($warranty?->amc_expiry_date),
        ];
    }

    public function warrantySave(string $tenantId, string $id, array $data, User $actor): array
    {
        $asset = $this->findAsset($tenantId, $id);
        DB::transaction(function () use ($asset, $data, $actor) {
            $this->saveWarrantyRecord($asset, $data, $actor);
        });
        $warranty = AssetWarranty::where('tenant_id', $tenantId)->where('asset_id', $asset->id)->first();
        $this->assetLogAudit($tenantId, $actor, 'asset_warranty_updated', 'asset', $asset->id, null, [
            'warranty_expiry_date' => $warranty?->warranty_expiry_date?->toDateString(),
            'amc_expiry_date' => $warranty?->amc_expiry_date?->toDateString(),
            'amc_amount' => $warranty?->amc_amount !== null ? (float) $warranty->amc_amount : null,
        ]);

        return $this->warrantyShow($tenantId, $asset->id);
    }

    public function alerts(string $tenantId, int $warrantyDays = 30, int $amcDays = 60): array
    {
        $warrantyDays = max(1, min(365, $warrantyDays));
        $amcDays = max(1, min(365, $amcDays));
        $today = Carbon::today();
        $warrantyCutoff = $today->copy()->addDays($warrantyDays)->toDateString();
        $amcCutoff = $today->copy()->addDays($amcDays)->toDateString();
        $todayDate = $today->toDateString();

        $warrantyRows = AssetWarranty::where('tenant_id', $tenantId)
            ->whereNotNull('warranty_expiry_date')
            ->whereDate('warranty_expiry_date', '<=', $warrantyCutoff)
            ->with(['asset:id,asset_code,name_en,status,location'])
            ->orderBy('warranty_expiry_date')
            ->get()
            ->map(function (AssetWarranty $w) use ($todayDate) {
                $expiry = $w->warranty_expiry_date->toDateString();
                $remaining = (int) Carbon::parse($expiry)->diffInDays(Carbon::parse($todayDate), false);

                return [
                    'alert_type' => 'warranty',
                    'asset_id' => $w->asset_id,
                    'asset_code' => $w->asset?->asset_code,
                    'asset_name' => $w->asset?->name_en,
                    'asset_status' => $w->asset?->status,
                    'provider' => $w->warranty_provider_name ?: $w->warranty_provider,
                    'expiry_date' => $expiry,
                    'days_remaining' => $remaining,
                    'alert_status' => $remaining < 0 ? 'expired' : 'expiring',
                ];
            })->values()->all();

        $amcRows = AssetWarranty::where('tenant_id', $tenantId)
            ->whereNotNull('amc_expiry_date')
            ->whereDate('amc_expiry_date', '<=', $amcCutoff)
            ->with(['asset:id,asset_code,name_en,status,location'])
            ->orderBy('amc_expiry_date')
            ->get()
            ->map(function (AssetWarranty $w) use ($todayDate) {
                $expiry = $w->amc_expiry_date->toDateString();
                $remaining = (int) Carbon::parse($expiry)->diffInDays(Carbon::parse($todayDate), false);

                return [
                    'alert_type' => 'amc',
                    'asset_id' => $w->asset_id,
                    'asset_code' => $w->asset?->asset_code,
                    'asset_name' => $w->asset?->name_en,
                    'asset_status' => $w->asset?->status,
                    'provider' => $w->amc_provider,
                    'amc_amount' => $w->amc_amount !== null ? (float) $w->amc_amount : null,
                    'expiry_date' => $expiry,
                    'days_remaining' => $remaining,
                    'alert_status' => $remaining < 0 ? 'expired' : 'expiring',
                ];
            })->values()->all();

        return [
            'warranty_window_days' => $warrantyDays,
            'amc_window_days' => $amcDays,
            'window_days' => $warrantyDays,
            'as_of_date' => $todayDate,
            'summary' => [
                'warranty_alert_count' => count($warrantyRows),
                'warranty_expired_count' => count(array_filter($warrantyRows, fn ($r) => $r['alert_status'] === 'expired')),
                'warranty_expiring_count' => count(array_filter($warrantyRows, fn ($r) => $r['alert_status'] === 'expiring')),
                'amc_alert_count' => count($amcRows),
                'amc_expired_count' => count(array_filter($amcRows, fn ($r) => $r['alert_status'] === 'expired')),
                'amc_expiring_count' => count(array_filter($amcRows, fn ($r) => $r['alert_status'] === 'expiring')),
            ],
            'warranty_alerts' => $warrantyRows,
            'amc_alerts' => $amcRows,
        ];
    }

    protected function payload(Asset $asset, bool $detail): array
    {
        $warranty = $asset->relationLoaded('warranty') ? $asset->warranty : null;
        $photos = $asset->relationLoaded('photos') ? $asset->photos : collect();
        $primaryPhoto = $photos->firstWhere('is_primary', true) ?? $photos->first();
        $purchasePrice = round((float) $asset->purchase_price, 2);
        $accumulated = round((float) $asset->accumulated_depreciation, 2);
        $bookValue = round((float) $asset->current_book_value, 2);
        if ($bookValue == 0.0 && $purchasePrice > 0 && $accumulated == 0.0) {
            $bookValue = $purchasePrice;
        }

        $data = [
            'id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'category_asset_code' => $asset->category_asset_code,
            'school_code' => $asset->school_code,
            'name_en' => $asset->name_en,
            'name_bn' => $asset->name_bn,
            'asset_tag_number' => $asset->asset_tag_number,
            'category_id' => $asset->category_id,
            'category' => $asset->relationLoaded('category') && $asset->category ? [
                'id' => $asset->category->id,
                'name_en' => $asset->category->name_en,
                'code' => $asset->category->code,
            ] : null,
            'department_id' => $asset->department_id,
            'department' => $asset->relationLoaded('department') && $asset->department ? [
                'id' => $asset->department->id,
                'name_en' => $asset->department->name_en,
                'code' => $asset->department->code,
            ] : null,
            'status' => $asset->status,
            'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
            'is_disposed' => $asset->status === Asset::STATUS_DISPOSED,
            'display_name' => $asset->name_en.($asset->status === Asset::STATUS_DISPOSED ? ' (Disposed)' : ''),
            'disposal_date' => $asset->disposal_date?->toDateString(),
            'disposal_method' => $asset->disposal_method,
            'disposal_reference' => $asset->disposal_reference,
            'disposed_at' => $asset->disposed_at?->toIso8601String(),
            'condition_at_purchase' => $asset->condition_at_purchase,
            'condition_label' => Asset::CONDITIONS[$asset->condition_at_purchase] ?? $asset->condition_at_purchase,
            'purchase_date' => $asset->purchase_date?->toDateString(),
            'purchase_price' => $purchasePrice,
            'purchase_currency' => $asset->purchase_currency,
            'payment_method' => $asset->payment_method,
            'supplier_name' => $asset->supplier_name,
            'serial_number' => $asset->serial_number,
            'model_number' => $asset->model_number,
            'location' => $asset->location,
            'accumulated_depreciation' => $accumulated,
            'current_book_value' => $bookValue,
            'salvage_value' => round((float) $asset->salvage_value, 2),
            'photos_count' => $asset->photos_count ?? $photos->count(),
            'primary_photo_url' => $primaryPhoto?->file_path,
            'warranty_expiry_date' => $warranty?->warranty_expiry_date?->toDateString(),
            'amc_expiry_date' => $warranty?->amc_expiry_date?->toDateString(),
            'warranty_status' => $this->expiryInfo($warranty?->warranty_expiry_date)['status'],
            'amc_status' => $this->expiryInfo($warranty?->amc_expiry_date)['status'],
            'open_claims_count' => (int) ($asset->open_claims_count ?? 0),
            'created_at' => $asset->created_at?->toIso8601String(),
        ];

        if (! $detail) {
            return $data;
        }

        $method = $asset->depreciation_method ?: ($asset->category?->depreciation_method ?? AssetCategory::METHOD_SLM);
        $rate = $asset->depreciation_rate !== null
            ? (float) $asset->depreciation_rate
            : (float) ($asset->category?->depreciation_rate ?? 0);
        $life = $asset->useful_life_years !== null
            ? (float) $asset->useful_life_years
            : ($asset->category?->useful_life_years !== null ? (float) $asset->category->useful_life_years : null);
        $start = $asset->depreciation_start_date ?: $asset->purchase_date;
        $remainingLife = null;
        if ($life !== null && $start) {
            $elapsed = Carbon::parse($start)->diffInMonths(Carbon::now()) / 12;
            $remainingLife = round(max(0.0, $life - $elapsed), 2);
        }

        return $data + [
            'description' => $asset->description,
            'specification' => $asset->specification,
            'manufacturer' => $asset->manufacturer,
            'brand' => $asset->brand,
            'color' => $asset->color,
            'size' => $asset->size,
            'branch_id' => $asset->branch_id,
            'supplier_vendor_id' => $asset->supplier_vendor_id,
            'supplier_vendor' => $asset->relationLoaded('supplierVendor') && $asset->supplierVendor ? [
                'id' => $asset->supplierVendor->id,
                'code' => $asset->supplierVendor->code,
                'name' => $asset->supplierVendor->name,
            ] : null,
            'invoice_number' => $asset->invoice_number,
            'invoice_date' => $asset->invoice_date?->toDateString(),
            'invoice_file_path' => $asset->invoice_file_path,
            'payment_date' => $asset->payment_date?->toDateString(),
            'purchase_order_reference' => $asset->purchase_order_reference,
            'notes' => $asset->notes,
            'barcode_value' => $asset->barcode_value,
            'qr_code_value' => $asset->qr_code_value,
            'depreciation_method' => $asset->depreciation_method,
            'depreciation_rate' => $asset->depreciation_rate !== null ? (float) $asset->depreciation_rate : null,
            'useful_life_years' => $asset->useful_life_years !== null ? (float) $asset->useful_life_years : null,
            'depreciation_start_date' => $asset->depreciation_start_date?->toDateString(),
            'is_fully_depreciated' => (bool) $asset->is_fully_depreciated,
            'depreciation_setup' => [
                'method' => $method,
                'method_label' => AssetCategory::METHODS[$method] ?? $method,
                'rate' => $rate,
                'useful_life_years' => $life,
                'salvage_value' => round((float) $asset->salvage_value, 2),
                'start_date' => $start?->toDateString(),
                'purchase_cost' => $purchasePrice,
                'total_depreciation_to_date' => $accumulated,
                'net_book_value' => $bookValue,
                'remaining_useful_life_years' => $remainingLife,
                'source' => $asset->depreciation_method !== null || $asset->depreciation_rate !== null || $asset->useful_life_years !== null ? 'asset_override' : 'category_default',
            ],
            'photos' => $photos->map(fn (AssetPhoto $p) => $this->photoPayload($p))->values()->all(),
            'warranty' => $this->warrantyPayload($warranty),
            'warranty_expiry' => $this->expiryInfo($warranty?->warranty_expiry_date),
            'amc_expiry' => $this->expiryInfo($warranty?->amc_expiry_date),
            'warranty_claims' => $asset->relationLoaded('warrantyClaims')
                ? $asset->warrantyClaims->map(fn (AssetWarrantyClaim $c) => $this->claimPayload($c))->values()->all()
                : [],
        ];
    }

    protected function photoPayload(AssetPhoto $photo): array
    {
        return [
            'id' => $photo->id,
            'asset_id' => $photo->asset_id,
            'file_path' => $photo->file_path,
            'angle' => $photo->angle,
            'caption' => $photo->caption,
            'is_primary' => (bool) $photo->is_primary,
            'sort_order' => (int) $photo->sort_order,
        ];
    }

    protected function warrantyPayload(?AssetWarranty $warranty): ?array
    {
        if (! $warranty) {
            return null;
        }

        return [
            'id' => $warranty->id,
            'asset_id' => $warranty->asset_id,
            'warranty_period_months' => $warranty->warranty_period_months,
            'warranty_start_date' => $warranty->warranty_start_date?->toDateString(),
            'warranty_expiry_date' => $warranty->warranty_expiry_date?->toDateString(),
            'warranty_type' => $warranty->warranty_type,
            'warranty_type_label' => $warranty->warranty_type ? (AssetWarranty::TYPES[$warranty->warranty_type] ?? $warranty->warranty_type) : null,
            'warranty_provider' => $warranty->warranty_provider,
            'warranty_provider_label' => $warranty->warranty_provider ? (AssetWarranty::PROVIDERS[$warranty->warranty_provider] ?? $warranty->warranty_provider) : null,
            'warranty_provider_name' => $warranty->warranty_provider_name,
            'warranty_card_file_path' => $warranty->warranty_card_file_path,
            'warranty_terms' => $warranty->warranty_terms,
            'amc_provider' => $warranty->amc_provider,
            'amc_start_date' => $warranty->amc_start_date?->toDateString(),
            'amc_expiry_date' => $warranty->amc_expiry_date?->toDateString(),
            'amc_amount' => $warranty->amc_amount !== null ? (float) $warranty->amc_amount : null,
            'amc_document_file_path' => $warranty->amc_document_file_path,
        ];
    }

    protected function claimPayload(AssetWarrantyClaim $claim): array
    {
        return [
            'id' => $claim->id,
            'asset_id' => $claim->asset_id,
            'claim_number' => $claim->claim_number,
            'claim_date' => $claim->claim_date?->toDateString(),
            'issue_description' => $claim->issue_description,
            'claim_status' => $claim->claim_status,
            'claim_status_label' => AssetWarrantyClaim::STATUSES[$claim->claim_status] ?? $claim->claim_status,
            'repair_under_warranty' => (bool) $claim->repair_under_warranty,
            'resolution' => $claim->resolution,
            'resolved_at' => $claim->resolved_at?->toIso8601String(),
            'documents' => $claim->documents ?? [],
            'notes' => $claim->notes,
        ];
    }

    protected function expiryInfo(?Carbon $date): array
    {
        if (! $date) {
            return ['status' => 'none', 'days_remaining' => null];
        }
        $today = Carbon::today();
        $expiry = $date->copy()->startOfDay();
        $days = (int) $today->diffInDays($expiry, false);
        if ($days < 0) {
            $status = 'expired';
        } elseif ($days <= 30) {
            $status = 'expiring';
        } else {
            $status = 'active';
        }

        return ['status' => $status, 'days_remaining' => $days];
    }

    protected function createPhotos(Asset $asset, array $photos, ?bool $hasPrimary = null): array
    {
        $hasPrimary = $hasPrimary ?? AssetPhoto::where('tenant_id', $asset->tenant_id)
            ->where('asset_id', $asset->id)
            ->where('is_primary', true)
            ->exists();
        $existingCount = AssetPhoto::where('tenant_id', $asset->tenant_id)->where('asset_id', $asset->id)->count();
        $created = [];
        $index = 0;
        foreach ($photos as $photo) {
            if (! is_array($photo) || empty($photo['file_path'])) {
                continue;
            }
            $isPrimary = filter_var($photo['is_primary'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($isPrimary && $hasPrimary) {
                $isPrimary = false;
            }
            if (! $hasPrimary && ! $isPrimary && $index === 0) {
                $isPrimary = true;
            }
            if ($isPrimary) {
                $hasPrimary = true;
                AssetPhoto::where('tenant_id', $asset->tenant_id)->where('asset_id', $asset->id)->update(['is_primary' => false]);
            }
            $row = AssetPhoto::create([
                'tenant_id' => $asset->tenant_id,
                'asset_id' => $asset->id,
                'file_path' => trim((string) $photo['file_path']),
                'angle' => $this->cleanString($photo['angle'] ?? null),
                'caption' => $this->cleanString($photo['caption'] ?? null),
                'is_primary' => $isPrimary,
                'sort_order' => (int) ($photo['sort_order'] ?? ($existingCount + $index)),
            ]);
            $created[] = $this->photoPayload($row);
            $index++;
        }

        return $created;
    }

    protected function saveWarrantyRecord(Asset $asset, array $data, User $actor): AssetWarranty
    {
        $period = isset($data['warranty_period_months']) && $data['warranty_period_months'] !== null
            ? (int) $data['warranty_period_months']
            : null;
        $type = $data['warranty_type'] ?? null;
        if ($type !== null && ! array_key_exists($type, AssetWarranty::TYPES)) {
            $this->fail('warranty_type', 'Invalid warranty type.');
        }
        $provider = $data['warranty_provider'] ?? null;
        if ($provider !== null && ! array_key_exists($provider, AssetWarranty::PROVIDERS)) {
            $this->fail('warranty_provider', 'Invalid warranty provider.');
        }
        if (array_key_exists('amc_amount', $data) && $data['amc_amount'] !== null && (float) $data['amc_amount'] < 0) {
            $this->fail('amc_amount', 'AMC amount cannot be negative.');
        }
        $start = ! empty($data['warranty_start_date'])
            ? Carbon::parse($data['warranty_start_date'])
            : ($asset->purchase_date ? Carbon::parse($asset->purchase_date) : null);
        $expiry = ! empty($data['warranty_expiry_date'])
            ? Carbon::parse($data['warranty_expiry_date'])
            : ($period && $start ? $start->copy()->addMonths($period) : null);

        $payload = [
            'warranty_period_months' => $period,
            'warranty_start_date' => $start?->toDateString(),
            'warranty_expiry_date' => $expiry?->toDateString(),
            'warranty_type' => $type,
            'warranty_provider' => $provider,
            'warranty_provider_name' => $this->cleanString($data['warranty_provider_name'] ?? null),
            'warranty_card_file_path' => $this->cleanString($data['warranty_card_file_path'] ?? null),
            'warranty_terms' => $this->cleanString($data['warranty_terms'] ?? null),
            'amc_provider' => $this->cleanString($data['amc_provider'] ?? null),
            'amc_start_date' => ! empty($data['amc_start_date']) ? Carbon::parse($data['amc_start_date'])->toDateString() : null,
            'amc_expiry_date' => ! empty($data['amc_expiry_date']) ? Carbon::parse($data['amc_expiry_date'])->toDateString() : null,
            'amc_amount' => array_key_exists('amc_amount', $data) && $data['amc_amount'] !== null ? round((float) $data['amc_amount'], 2) : null,
            'amc_document_file_path' => $this->cleanString($data['amc_document_file_path'] ?? null),
            'updated_by' => $actor->id,
        ];

        $warranty = AssetWarranty::where('tenant_id', $asset->tenant_id)->where('asset_id', $asset->id)->first();
        if ($warranty) {
            $warranty->update($payload);

            return $warranty->fresh();
        }

        return AssetWarranty::create($payload + [
            'tenant_id' => $asset->tenant_id,
            'asset_id' => $asset->id,
            'created_by' => $actor->id,
        ]);
    }

    protected function normalizeLabelOptions(array $options): array
    {
        $size = (string) ($options['size'] ?? 'standard');
        if (! array_key_exists($size, self::LABEL_SIZES)) {
            $this->fail('size', 'Invalid label size.');
        }
        if ($size === 'custom') {
            $width = round((float) ($options['custom_width_mm'] ?? 0), 2);
            $height = round((float) ($options['custom_height_mm'] ?? 0), 2);
            if ($width < 10 || $width > 300 || $height < 10 || $height > 300) {
                $this->fail('custom_width_mm', 'Custom label width and height must be between 10mm and 300mm.');
            }
        } else {
            $width = (float) self::LABEL_SIZES[$size]['width_mm'];
            $height = (float) self::LABEL_SIZES[$size]['height_mm'];
        }
        $copies = (int) ($options['copies'] ?? 1);
        if ($copies < 1 || $copies > 500) {
            $this->fail('copies', 'Copies must be between 1 and 500.');
        }
        $printerType = (string) ($options['printer_type'] ?? 'standard');
        if (! array_key_exists($printerType, self::PRINTER_TYPES)) {
            $this->fail('printer_type', 'Printer type must be thermal or standard.');
        }

        return [
            'size' => $size,
            'width_mm' => $width,
            'height_mm' => $height,
            'copies' => $copies,
            'printer_type' => $printerType,
            'include_barcode' => $this->boolOption($options, 'include_barcode', true),
            'include_qr' => $this->boolOption($options, 'include_qr', true),
        ];
    }

    protected function boolOption(array $options, string $key, bool $default): bool
    {
        if (! array_key_exists($key, $options) || $options[$key] === null || $options[$key] === '') {
            return $default;
        }
        $parsed = filter_var($options[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $default;
    }

    protected function labelRow(Asset $asset, array $options, ?Tenant $tenant): array
    {
        $asset->loadMissing(['category:id,name_en,code', 'department:id,name_en,code']);
        $departmentOrLocation = $asset->location
            ?: ($asset->department?->name_en ?: null)
            ?: $asset->department_id;
        $barcodeValue = $asset->barcode_value ?: $asset->asset_code;
        $qrValue = $asset->qr_code_value ?: 'ASSET|'.$asset->asset_code.'|'.$asset->id;

        return [
            'asset_id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'category_asset_code' => $asset->category_asset_code,
            'asset_name' => $asset->name_en,
            'asset_name_bn' => $asset->name_bn,
            'category' => $asset->category?->name_en,
            'department_or_location' => $departmentOrLocation,
            'asset_tag_number' => $asset->asset_tag_number,
            'school_name' => $tenant?->name_en,
            'school_name_bn' => $tenant?->name_bn,
            'school_logo_url' => $tenant?->logo_url,
            'barcode_value' => $barcodeValue,
            'qr_code_value' => $qrValue,
            'barcode_svg' => $options['include_barcode'] ? $this->barcodeSvg($barcodeValue) : null,
            'qr_svg' => $options['include_qr'] ? $this->qrSvg($qrValue) : null,
            'label_fields' => [
                'school_name' => $tenant?->name_en,
                'asset_code' => $asset->asset_code,
                'asset_name' => $asset->name_en,
                'department_or_location' => $departmentOrLocation,
            ],
            'size' => $options['size'],
            'width_mm' => $options['width_mm'],
            'height_mm' => $options['height_mm'],
            'copies' => $options['copies'],
        ];
    }

    protected function labelHtml(array $labels, array $options, ?Tenant $tenant): string
    {
        $width = $options['width_mm'];
        $height = $options['height_mm'];
        $isThermal = $options['printer_type'] === 'thermal';
        $cards = '';
        foreach ($labels as $label) {
            $school = htmlspecialchars((string) ($label['school_name'] ?: 'School'), ENT_QUOTES);
            $code = htmlspecialchars((string) $label['asset_code'], ENT_QUOTES);
            $name = htmlspecialchars((string) $label['asset_name'], ENT_QUOTES);
            $dept = htmlspecialchars((string) ($label['department_or_location'] ?: '-'), ENT_QUOTES);
            $logo = $label['school_logo_url'] ? '<img class="logo" src="'.htmlspecialchars((string) $label['school_logo_url'], ENT_QUOTES).'" alt="logo">' : '';
            $barcode = $label['barcode_svg'] ?: '';
            $qr = $label['qr_svg'] ?: '';
            for ($i = 0; $i < (int) $label['copies']; $i++) {
                $cards .= '<div class="label">'
                    .'<div class="head">'.$logo.'<span class="school">'.$school.'</span></div>'
                    .'<div class="code">'.$code.'</div>'
                    .'<div class="name">'.$name.'</div>'
                    .'<div class="dept">'.$dept.'</div>'
                    .'<div class="codes">'.($barcode ? '<div class="barcode">'.$barcode.'</div>' : '').($qr ? '<div class="qr">'.$qr.'</div>' : '').'</div>'
                    .'</div>';
            }
        }
        $thermalClass = $isThermal ? ' thermal' : '';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Asset Labels</title><style>'
            .'@page{size:'.$width.'mm '.$height.'mm;margin:0}'
            .'body{margin:0;font-family:Arial,sans-serif;background:#fff}'
            .'.label{width:'.$width.'mm;height:'.$height.'mm;box-sizing:border-box;padding:1.5mm;overflow:hidden;page-break-after:always;display:flex;flex-direction:column;justify-content:space-between}'
            .'.label:last-child{page-break-after:auto}'
            .'.head{display:flex;align-items:center;gap:1mm;font-size:7px;font-weight:700}'
            .'.logo{max-height:5mm;max-width:5mm}'
            .'.code{font-size:10px;font-weight:700;letter-spacing:0.3px}'
            .'.name{font-size:8px;line-height:1.1}'
            .'.dept{font-size:7px;color:#333}'
            .'.codes{display:flex;align-items:flex-end;justify-content:space-between;gap:1mm}'
            .'.barcode svg{height:8mm;max-width:70%}.qr svg{height:9mm;width:9mm}'
            .'.thermal .label{padding:1mm}.thermal .school{font-size:6px}'
            .'</style></head><body class="'.$thermalClass.'">'.$cards.'</body></html>';
    }

    protected function barcodeSvg(string $value, int $height = 48, int $moduleWidth = 2): string
    {
        $hash = hash('sha256', $value);
        $units = 0;
        $bars = '';
        $len = strlen($hash);
        $i = 0;
        $x = 0;
        $isBar = true;
        while ($units < 120 && $i < $len) {
            $width = (hexdec($hash[$i]) % 3) + 1;
            if ($units + $width > 120) {
                $width = 120 - $units;
            }
            if ($isBar && $width > 0) {
                $bars .= '<rect x="'.$x.'" y="0" width="'.$width.'" height="'.$height.'" fill="#000"/>';
            }
            $x += $width;
            $units += $width;
            $isBar = ! $isBar;
            $i = ($i + 1) % $len;
        }
        $w = 120 * $moduleWidth;
        $h = $height;

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="'.$h.'" viewBox="0 0 120 '.$height.'" role="img" aria-label="Barcode '.htmlspecialchars($value, ENT_QUOTES).'">'.$bars.'</svg>';
    }

    protected function qrSvg(string $value, int $size = 84): string
    {
        $grid = 21;
        $bytes = hash('sha256', $value, true);
        $finder = function (int $r, int $c) use ($grid): ?bool {
            $positions = [[0, 0], [0, $grid - 7], [$grid - 7, 0]];
            foreach ($positions as [$r0, $c0]) {
                if ($r >= $r0 && $r < $r0 + 7 && $c >= $c0 && $c < $c0 + 7) {
                    $rr = $r - $r0;
                    $cc = $c - $c0;
                    $border = $rr === 0 || $rr === 6 || $cc === 0 || $cc === 6;
                    $center = $rr >= 2 && $rr <= 4 && $cc >= 2 && $cc <= 4;

                    return $border || $center;
                }
            }

            return null;
        };
        $rects = '';
        for ($r = 0; $r < $grid; $r++) {
            for ($c = 0; $c < $grid; $c++) {
                $fixed = $finder($r, $c);
                if ($fixed === null) {
                    $byte = ord($bytes[($r * $grid + $c) % strlen($bytes)]);
                    $dark = (($byte >> (($r + $c) % 8)) & 1) === 1;
                } else {
                    $dark = $fixed;
                }
                if ($dark) {
                    $rects .= '<rect x="'.$c.'" y="'.$r.'" width="1" height="1" fill="#000"/>';
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$size.'" height="'.$size.'" viewBox="0 0 '.$grid.' '.$grid.'" shape-rendering="crispEdges" role="img" aria-label="QR Code">'.$rects.'</svg>';
    }

    protected function categoryIdsWithDescendants(string $tenantId, string $categoryId): array
    {
        $rows = AssetCategory::where('tenant_id', $tenantId)->get(['id', 'parent_id']);
        $ids = [$categoryId];
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($rows as $row) {
                if ($row->parent_id && in_array($row->parent_id, $ids, true) && ! in_array($row->id, $ids, true)) {
                    $ids[] = $row->id;
                    $changed = true;
                }
            }
        }

        return $ids;
    }

    protected function cleanString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
