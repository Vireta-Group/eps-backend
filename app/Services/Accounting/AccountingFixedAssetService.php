<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingAssetAudit;
use App\Models\AccountingAssetAuditItem;
use App\Models\AccountingAssetCategory;
use App\Models\AccountingAssetCheckout;
use App\Models\AccountingAssetDepreciation;
use App\Models\AccountingAssetDisposal;
use App\Models\AccountingAssetTransfer;
use App\Models\AccountingFixedAsset;
use App\Models\AccountingMonthClosing;
use App\Models\AccountingVoucher;
use App\Models\AccountingYearClosing;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountingFixedAssetService
{
    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingLedgerService $ledger
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    // ── Categories ─────────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    public function defaultCategories(): array
    {
        return [
            ['slug' => 'land_building', 'name' => 'Land & Building', 'account_code' => '1210', 'depreciation_method' => AccountingAssetCategory::METHOD_SLM, 'rate_percent' => 2.5, 'useful_life_years' => 40],
            ['slug' => 'furniture_fixture', 'name' => 'Furniture & Fixture', 'account_code' => '1220', 'depreciation_method' => AccountingAssetCategory::METHOD_SLM, 'rate_percent' => 10, 'useful_life_years' => 10],
            ['slug' => 'computer_peripheral', 'name' => 'Computer & Peripheral', 'account_code' => '1230', 'depreciation_method' => AccountingAssetCategory::METHOD_WDV, 'rate_percent' => 25, 'useful_life_years' => null],
            ['slug' => 'vehicle', 'name' => 'Vehicle', 'account_code' => '1240', 'depreciation_method' => AccountingAssetCategory::METHOD_WDV, 'rate_percent' => 20, 'useful_life_years' => null],
            ['slug' => 'laboratory_equipment', 'name' => 'Laboratory Equipment', 'account_code' => '1260', 'depreciation_method' => AccountingAssetCategory::METHOD_SLM, 'rate_percent' => 15, 'useful_life_years' => 6.67],
            ['slug' => 'library_books', 'name' => 'Library Books (Bulk)', 'account_code' => '1250', 'depreciation_method' => AccountingAssetCategory::METHOD_SLM, 'rate_percent' => 10, 'useful_life_years' => 10],
            ['slug' => 'sports_equipment', 'name' => 'Sports Equipment', 'account_code' => '1270', 'depreciation_method' => AccountingAssetCategory::METHOD_SLM, 'rate_percent' => 10, 'useful_life_years' => 10],
            ['slug' => 'musical_instrument', 'name' => 'Musical Instrument', 'account_code' => '1280', 'depreciation_method' => AccountingAssetCategory::METHOD_SLM, 'rate_percent' => 10, 'useful_life_years' => 10],
            ['slug' => 'kitchen_equipment', 'name' => 'Kitchen Equipment', 'account_code' => '1295', 'depreciation_method' => AccountingAssetCategory::METHOD_SLM, 'rate_percent' => 10, 'useful_life_years' => 10],
            ['slug' => 'custom', 'name' => 'Custom', 'account_code' => '1295', 'depreciation_method' => AccountingAssetCategory::METHOD_SLM, 'rate_percent' => 10, 'useful_life_years' => 10],
        ];
    }

    public function ensureCategories(string $tenantId, ?string $userId = null): Collection
    {
        $this->chart->ensureDefaults($tenantId);
        $accountsByCode = Account::where('tenant_id', $tenantId)->get()->keyBy('code');
        $accumulatedId = null;
        try {
            $accumulatedId = $this->ledger->resolveAccount($tenantId, 'accumulated_depreciation', 'asset')->id;
        } catch (\Throwable $e) {
            $accumulatedId = $accountsByCode['1290']->id ?? null;
        }

        foreach ($this->defaultCategories() as $def) {
            $assetAccount = $accountsByCode[$def['account_code']] ?? null;
            $category = AccountingAssetCategory::firstOrCreate(
                ['tenant_id' => $tenantId, 'slug' => $def['slug']],
                [
                    'name' => $def['name'],
                    'asset_account_id' => $assetAccount?->id,
                    'accumulated_depreciation_account_id' => $accumulatedId,
                    'depreciation_method' => $def['depreciation_method'],
                    'rate_percent' => $def['rate_percent'],
                    'useful_life_years' => $def['useful_life_years'],
                    'is_system' => true,
                    'is_active' => true,
                    'created_by' => $userId,
                ]
            );
            if (! $category->asset_account_id && $assetAccount) {
                $category->update(['asset_account_id' => $assetAccount->id]);
            }
            if (! $category->accumulated_depreciation_account_id && $accumulatedId) {
                $category->update(['accumulated_depreciation_account_id' => $accumulatedId]);
            }
        }

        return AccountingAssetCategory::where('tenant_id', $tenantId)
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get();
    }

    public function createCategory(string $tenantId, array $data, ?string $userId = null): AccountingAssetCategory
    {
        $this->chart->ensureDefaults($tenantId);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $this->fail('name', 'Category name is required.');
        }
        $slug = trim((string) ($data['slug'] ?? ''));
        if ($slug === '') {
            $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $name));
            $slug = trim($slug, '_') ?: 'category';
        }
        $baseSlug = $slug;
        $i = 2;
        while (AccountingAssetCategory::where('tenant_id', $tenantId)->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'_'.$i;
            $i++;
        }

        $method = (string) ($data['depreciation_method'] ?? AccountingAssetCategory::METHOD_SLM);
        if (! in_array($method, AccountingAssetCategory::METHODS, true)) {
            $this->fail('depreciation_method', 'Depreciation method must be SLM or WDV.');
        }
        $rate = round((float) ($data['rate_percent'] ?? 0), 2);
        if ($rate < 0) {
            $this->fail('rate_percent', 'Rate percent cannot be negative.');
        }

        $assetAccountId = $data['asset_account_id'] ?? null;
        if ($assetAccountId) {
            $account = Account::where('tenant_id', $tenantId)->where('id', $assetAccountId)->where('account_group', 'asset')->first();
            if (! $account) {
                $this->fail('asset_account_id', 'Asset account not found or is not an asset account.');
            }
        }
        $accumulatedId = $data['accumulated_depreciation_account_id'] ?? null;
        if ($accumulatedId) {
            $acc = Account::where('tenant_id', $tenantId)->where('id', $accumulatedId)->where('account_group', 'asset')->first();
            if (! $acc) {
                $this->fail('accumulated_depreciation_account_id', 'Accumulated depreciation account not found.');
            }
        } else {
            try {
                $accumulatedId = $this->ledger->resolveAccount($tenantId, 'accumulated_depreciation', 'asset')->id;
            } catch (\Throwable $e) {
                $accumulatedId = null;
            }
        }

        return AccountingAssetCategory::create([
            'tenant_id' => $tenantId,
            'slug' => $slug,
            'name' => $name,
            'asset_account_id' => $assetAccountId,
            'accumulated_depreciation_account_id' => $accumulatedId,
            'depreciation_method' => $method,
            'rate_percent' => $rate,
            'useful_life_years' => isset($data['useful_life_years']) && $data['useful_life_years'] !== null ? round((float) $data['useful_life_years'], 2) : null,
            'is_system' => false,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_by' => $userId,
        ])->fresh();
    }

    public function updateCategory(AccountingAssetCategory $category, array $data): AccountingAssetCategory
    {
        $updates = [];
        foreach (['name', 'slug'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = trim((string) $data[$field]) ?: null;
            }
        }
        if (array_key_exists('depreciation_method', $data)) {
            if (! in_array($data['depreciation_method'], AccountingAssetCategory::METHODS, true)) {
                $this->fail('depreciation_method', 'Depreciation method must be SLM or WDV.');
            }
            $updates['depreciation_method'] = $data['depreciation_method'];
        }
        if (array_key_exists('rate_percent', $data)) {
            $rate = round((float) $data['rate_percent'], 2);
            if ($rate < 0) {
                $this->fail('rate_percent', 'Rate percent cannot be negative.');
            }
            $updates['rate_percent'] = $rate;
        }
        if (array_key_exists('useful_life_years', $data)) {
            $updates['useful_life_years'] = $data['useful_life_years'] !== null ? round((float) $data['useful_life_years'], 2) : null;
        }
        if (array_key_exists('is_active', $data)) {
            $updates['is_active'] = (bool) $data['is_active'];
        }
        foreach (['asset_account_id', 'accumulated_depreciation_account_id'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $account = Account::where('tenant_id', $category->tenant_id)->where('id', $data[$field])->where('account_group', 'asset')->first();
                if (! $account) {
                    $this->fail($field, 'Account not found or is not an asset account.');
                }
                $updates[$field] = $account->id;
            }
        }
        if (isset($updates['slug']) && $updates['slug'] !== $category->slug) {
            if ($category->is_system) {
                $this->fail('slug', 'System category slug cannot be changed.');
            }
            $exists = AccountingAssetCategory::where('tenant_id', $category->tenant_id)
                ->where('slug', $updates['slug'])
                ->where('id', '!=', $category->id)
                ->exists();
            if ($exists) {
                $this->fail('slug', 'Category slug already exists.');
            }
        }

        $category->update($updates);

        return $category->fresh();
    }

    public function deleteCategory(AccountingAssetCategory $category): void
    {
        if ($category->is_system) {
            $this->fail('category', 'System asset categories cannot be deleted.');
        }
        if (AccountingFixedAsset::where('asset_category_id', $category->id)->exists()) {
            $this->fail('category', 'Category has assets and cannot be deleted.');
        }
        $category->delete();
    }

    // ── Assets ─────────────────────────────────────────────────────────

    public function nextAssetCode(string $tenantId, int $year): string
    {
        $prefix = "FA-{$year}-";
        $codes = AccountingFixedAsset::where('tenant_id', $tenantId)
            ->where('asset_code', 'like', $prefix.'%')
            ->pluck('asset_code');
        $max = 0;
        foreach ($codes as $code) {
            $seq = (int) substr((string) $code, strlen($prefix));
            $max = max($max, $seq);
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    public function createAsset(string $tenantId, array $data, ?string $userId = null): AccountingFixedAsset
    {
        $this->ensureCategories($tenantId, $userId);

        $category = AccountingAssetCategory::where('tenant_id', $tenantId)->where('id', $data['asset_category_id'] ?? null)->first();
        if (! $category) {
            $this->fail('asset_category_id', 'Asset category not found.');
        }
        $purchaseDate = Carbon::parse($data['purchase_date'] ?? now())->toDateString();
        $purchasePrice = round((float) ($data['purchase_price'] ?? 0), 2);
        if ($purchasePrice <= 0) {
            $this->fail('purchase_price', 'Purchase price must be greater than zero.');
        }
        $salvage = round((float) ($data['salvage_value'] ?? 0), 2);
        if ($salvage < 0 || $salvage >= $purchasePrice) {
            $this->fail('salvage_value', 'Salvage value must be >= 0 and less than purchase price.');
        }

        $year = Carbon::parse($purchaseDate)->year;
        $assetCode = isset($data['asset_code']) && trim((string) $data['asset_code']) !== ''
            ? trim((string) $data['asset_code'])
            : $this->nextAssetCode($tenantId, $year);
        if (AccountingFixedAsset::where('tenant_id', $tenantId)->where('asset_code', $assetCode)->exists()) {
            $this->fail('asset_code', 'Asset code already exists.');
        }

        $warrantyMonths = isset($data['warranty_period_months']) && $data['warranty_period_months'] !== null
            ? (int) $data['warranty_period_months']
            : null;
        $warrantyExpiry = $data['warranty_expiry_date'] ?? null;
        if (! $warrantyExpiry && $warrantyMonths) {
            $warrantyExpiry = Carbon::parse($purchaseDate)->addMonths($warrantyMonths)->toDateString();
        }

        $method = $data['depreciation_method'] ?? null;
        if ($method !== null && ! in_array($method, AccountingAssetCategory::METHODS, true)) {
            $this->fail('depreciation_method', 'Depreciation method must be SLM or WDV.');
        }
        $assetAccountId = $data['asset_account_id'] ?? $category->asset_account_id;
        if ($assetAccountId) {
            $account = Account::where('tenant_id', $tenantId)->where('id', $assetAccountId)->where('account_group', 'asset')->first();
            if (! $account) {
                $this->fail('asset_account_id', 'Asset account not found or is not an asset account.');
            }
            $assetAccountId = $account->id;
        }

        $asset = AccountingFixedAsset::create([
            'tenant_id' => $tenantId,
            'asset_code' => $assetCode,
            'asset_tag' => isset($data['asset_tag']) ? trim((string) $data['asset_tag']) ?: null : null,
            'name' => trim((string) ($data['name'] ?? '')),
            'asset_category_id' => $category->id,
            'description' => isset($data['description']) ? trim((string) $data['description']) ?: null : null,
            'purchase_date' => $purchaseDate,
            'purchase_price' => $purchasePrice,
            'vendor_id' => $data['vendor_id'] ?? null,
            'vendor_name' => isset($data['vendor_name']) ? trim((string) $data['vendor_name']) ?: null : null,
            'vendor_contact' => isset($data['vendor_contact']) ? trim((string) $data['vendor_contact']) ?: null : null,
            'invoice_number' => isset($data['invoice_number']) ? trim((string) $data['invoice_number']) ?: null : null,
            'invoice_path' => isset($data['invoice_path']) ? trim((string) $data['invoice_path']) ?: null : null,
            'warranty_period_months' => $warrantyMonths,
            'warranty_expiry_date' => $warrantyExpiry ? Carbon::parse($warrantyExpiry)->toDateString() : null,
            'serial_number' => isset($data['serial_number']) ? trim((string) $data['serial_number']) ?: null : null,
            'chassis_number' => isset($data['chassis_number']) ? trim((string) $data['chassis_number']) ?: null : null,
            'model_number' => isset($data['model_number']) ? trim((string) $data['model_number']) ?: null : null,
            'department' => isset($data['department']) ? trim((string) $data['department']) ?: null : null,
            'location_building' => isset($data['location_building']) ? trim((string) $data['location_building']) ?: null : null,
            'location_floor' => isset($data['location_floor']) ? trim((string) $data['location_floor']) ?: null : null,
            'location_room' => isset($data['location_room']) ? trim((string) $data['location_room']) ?: null : null,
            'responsible_person_id' => $data['responsible_person_id'] ?? null,
            'responsible_person_name' => isset($data['responsible_person_name']) ? trim((string) $data['responsible_person_name']) ?: null : null,
            'asset_account_id' => $assetAccountId,
            'depreciation_method' => $method,
            'rate_percent' => isset($data['rate_percent']) && $data['rate_percent'] !== null ? round((float) $data['rate_percent'], 2) : null,
            'useful_life_years' => isset($data['useful_life_years']) && $data['useful_life_years'] !== null ? round((float) $data['useful_life_years'], 2) : null,
            'salvage_value' => $salvage,
            'depreciation_start_date' => isset($data['depreciation_start_date']) && $data['depreciation_start_date']
                ? Carbon::parse($data['depreciation_start_date'])->toDateString()
                : $purchaseDate,
            'accumulated_depreciation' => 0,
            'current_book_value' => $purchasePrice,
            'status' => $data['status'] ?? AccountingFixedAsset::STATUS_ACTIVE,
            'photo_path' => isset($data['photo_path']) ? trim((string) $data['photo_path']) ?: null : null,
            'is_fully_depreciated' => false,
            'notes' => isset($data['notes']) ? trim((string) $data['notes']) ?: null : null,
            'is_demo' => (bool) ($data['is_demo'] ?? false),
            'created_by' => $userId,
        ]);

        return $this->loadAsset($asset);
    }

    public function loadAsset(AccountingFixedAsset $asset): AccountingFixedAsset
    {
        return $asset->fresh(['category', 'assetAccount:id,code,name_en', 'vendor:id,code,name']);
    }

    public function updateAsset(AccountingFixedAsset $asset, array $data): AccountingFixedAsset
    {
        if ($asset->status === AccountingFixedAsset::STATUS_DISPOSED) {
            $asset->loadMissing('disposals');
            if ($asset->disposals()->where('status', AccountingAssetDisposal::STATUS_APPROVED)->exists()) {
                $this->fail('status', 'Disposed assets cannot be edited.');
            }
        }

        $updates = [];
        foreach ([
            'name', 'description', 'asset_tag', 'vendor_name', 'vendor_contact', 'invoice_number', 'invoice_path',
            'serial_number', 'chassis_number', 'model_number', 'department', 'location_building', 'location_floor',
            'location_room', 'responsible_person_name', 'photo_path', 'notes',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field] !== null ? trim((string) $data[$field]) : null;
                $updates[$field] = $value === '' ? null : $value;
            }
        }
        foreach (['vendor_id', 'responsible_person_id'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (array_key_exists('status', $data)) {
            if (! in_array($data['status'], [AccountingFixedAsset::STATUS_ACTIVE, AccountingFixedAsset::STATUS_IDLE, AccountingFixedAsset::STATUS_UNDER_REPAIR], true)) {
                $this->fail('status', 'Status must be active, idle or under_repair.');
            }
            $updates['status'] = $data['status'];
        }
        if (array_key_exists('warranty_period_months', $data)) {
            $updates['warranty_period_months'] = $data['warranty_period_months'] !== null ? (int) $data['warranty_period_months'] : null;
        }
        if (array_key_exists('warranty_expiry_date', $data)) {
            $updates['warranty_expiry_date'] = $data['warranty_expiry_date'] ? Carbon::parse($data['warranty_expiry_date'])->toDateString() : null;
        }
        if (array_key_exists('depreciation_start_date', $data)) {
            $updates['depreciation_start_date'] = $data['depreciation_start_date'] ? Carbon::parse($data['depreciation_start_date'])->toDateString() : null;
        }
        if (array_key_exists('depreciation_method', $data)) {
            if ($data['depreciation_method'] !== null && ! in_array($data['depreciation_method'], AccountingAssetCategory::METHODS, true)) {
                $this->fail('depreciation_method', 'Depreciation method must be SLM or WDV.');
            }
            $updates['depreciation_method'] = $data['depreciation_method'];
        }
        if (array_key_exists('rate_percent', $data)) {
            $updates['rate_percent'] = $data['rate_percent'] !== null ? round((float) $data['rate_percent'], 2) : null;
        }
        if (array_key_exists('useful_life_years', $data)) {
            $updates['useful_life_years'] = $data['useful_life_years'] !== null ? round((float) $data['useful_life_years'], 2) : null;
        }
        if (array_key_exists('salvage_value', $data)) {
            $salvage = round((float) $data['salvage_value'], 2);
            if ($salvage < 0 || $salvage >= (float) $asset->purchase_price) {
                $this->fail('salvage_value', 'Salvage value must be >= 0 and less than purchase price.');
            }
            $updates['salvage_value'] = $salvage;
        }
        if (array_key_exists('asset_category_id', $data) && $data['asset_category_id'] !== $asset->asset_category_id) {
            $category = AccountingAssetCategory::where('tenant_id', $asset->tenant_id)->where('id', $data['asset_category_id'])->first();
            if (! $category) {
                $this->fail('asset_category_id', 'Asset category not found.');
            }
            $updates['asset_category_id'] = $category->id;
            if (! array_key_exists('asset_account_id', $data)) {
                $updates['asset_account_id'] = $category->asset_account_id;
            }
        }
        if (array_key_exists('asset_account_id', $data) && $data['asset_account_id'] !== null) {
            $account = Account::where('tenant_id', $asset->tenant_id)->where('id', $data['asset_account_id'])->where('account_group', 'asset')->first();
            if (! $account) {
                $this->fail('asset_account_id', 'Asset account not found or is not an asset account.');
            }
            $updates['asset_account_id'] = $account->id;
        }
        if (array_key_exists('purchase_price', $data) || array_key_exists('purchase_date', $data)) {
            $hasDep = AccountingAssetDepreciation::where('asset_id', $asset->id)->exists();
            if ($hasDep) {
                $this->fail('purchase_price', 'Purchase price/date cannot be changed after depreciation has been posted.');
            }
            if (array_key_exists('purchase_date', $data)) {
                $updates['purchase_date'] = Carbon::parse($data['purchase_date'])->toDateString();
            }
            if (array_key_exists('purchase_price', $data)) {
                $price = round((float) $data['purchase_price'], 2);
                if ($price <= 0) {
                    $this->fail('purchase_price', 'Purchase price must be greater than zero.');
                }
                $salvage = $updates['salvage_value'] ?? (float) $asset->salvage_value;
                if ($salvage >= $price) {
                    $this->fail('salvage_value', 'Salvage value must be less than purchase price.');
                }
                $updates['purchase_price'] = $price;
                $updates['current_book_value'] = $price;
            }
        }

        $asset->update($updates);

        return $this->loadAsset($asset->fresh());
    }

    public function deleteAsset(AccountingFixedAsset $asset): void
    {
        if (AccountingAssetDepreciation::where('asset_id', $asset->id)->exists()
            || AccountingAssetDisposal::where('asset_id', $asset->id)->exists()) {
            $this->fail('asset', 'Asset has depreciation or disposal history and cannot be deleted.');
        }
        $asset->transfers()->delete();
        $asset->checkouts()->delete();
        $asset->delete();
    }

    public function assetLabel(AccountingFixedAsset $asset): array
    {
        $asset->loadMissing('category');
        $tag = $asset->asset_tag ?: $asset->asset_code;
        $location = trim(implode(' / ', array_filter([
            $asset->location_building,
            $asset->location_floor,
            $asset->location_room,
        ])));

        return [
            'asset_id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'asset_tag' => $tag,
            'asset_name' => $asset->name,
            'category' => $asset->category?->name,
            'department' => $asset->department,
            'location' => $location ?: null,
            'responsible_person' => $asset->responsible_person_name,
            'barcode_value' => $tag,
            'qr_payload' => 'ASSET|'.$asset->asset_code.'|'.$asset->name.'|'.$tag.'|'.$asset->id,
            'label_fields' => [
                'Asset ID: '.$asset->asset_code,
                'Asset Name: '.$asset->name,
                'Department: '.($asset->department ?: '-'),
                'Tag: '.$tag,
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    // ── Depreciation ───────────────────────────────────────────────────

    /**
     * @return array{method:string,rate:float,useful_life:?float,amount:float,accumulated_before:float,accumulated_after:float,book_value_after:float,remaining_depreciable:float,eligible:bool,reason:?string}
     */
    public function calculateMonthlyDepreciation(AccountingFixedAsset $asset, Carbon $monthDate): array
    {
        $asset->loadMissing('category');
        $category = $asset->category;
        $method = $asset->depreciation_method ?: ($category?->depreciation_method ?: AccountingAssetCategory::METHOD_SLM);
        $rate = $asset->rate_percent !== null ? (float) $asset->rate_percent : (float) ($category?->rate_percent ?? 0);
        $life = $asset->useful_life_years !== null
            ? (float) $asset->useful_life_years
            : ($category?->useful_life_years !== null ? (float) $category->useful_life_years : null);

        $cost = round((float) $asset->purchase_price, 2);
        $salvage = round((float) $asset->salvage_value, 2);
        $accumulated = round((float) $asset->accumulated_depreciation, 2);
        $remaining = round(max(0.0, $cost - $salvage - $accumulated), 2);
        $monthEnd = $monthDate->copy()->endOfMonth();

        $base = [
            'method' => $method,
            'rate' => $rate,
            'useful_life' => $life,
            'amount' => 0.0,
            'accumulated_before' => $accumulated,
            'accumulated_after' => $accumulated,
            'book_value_after' => round($cost - $accumulated, 2),
            'remaining_depreciable' => $remaining,
            'eligible' => false,
            'reason' => null,
        ];

        if ($asset->status === AccountingFixedAsset::STATUS_DISPOSED) {
            $base['reason'] = 'Disposed asset.';

            return $base;
        }
        $startDate = $asset->depreciation_start_date ?: $asset->purchase_date;
        if ($startDate && Carbon::parse($startDate)->gt($monthEnd)) {
            $base['reason'] = 'Depreciation start date is after this month.';

            return $base;
        }
        if ($asset->is_fully_depreciated || $remaining <= 0.004) {
            $base['reason'] = 'Asset is fully depreciated.';

            return $base;
        }

        $base['eligible'] = true;

        if ($method === AccountingAssetCategory::METHOD_WDV) {
            $bookValue = max(0.0, $cost - $accumulated);
            $monthly = ($bookValue * ($rate / 100)) / 12;
            // Cap: do not depreciate below salvage value
            $cap = max(0.0, $cost - $accumulated - $salvage);
            $amount = min($monthly, $cap, $remaining);
        } else {
            if ($life !== null && $life > 0) {
                $annual = ($cost - $salvage) / $life;
            } else {
                $annual = $cost * ($rate / 100);
            }
            $monthly = $annual / 12;
            $amount = min($monthly, $remaining);
        }

        $amount = round(max(0.0, $amount), 2);
        $accumulatedAfter = round(min($cost - $salvage, $accumulated + $amount), 2);
        $bookAfter = round($cost - $accumulatedAfter, 2);

        $base['amount'] = $amount;
        $base['accumulated_after'] = $accumulatedAfter;
        $base['book_value_after'] = $bookAfter;

        return $base;
    }

    public function postDepreciation(string $tenantId, int $year, int $month, ?string $userId = null, ?string $assetId = null): array
    {
        if ($year < 2000 || $month < 1 || $month > 12) {
            $this->fail('period', 'Invalid depreciation period (year/month).');
        }
        $this->ensureCategories($tenantId, $userId);

        $monthDate = Carbon::create($year, $month, 1)->startOfMonth();
        $periodMonth = $monthDate->format('Y-m');
        $monthEnd = $monthDate->copy()->endOfMonth();
        $voucherDate = $monthEnd->toDateString();

        $monthClosed = AccountingMonthClosing::where('tenant_id', $tenantId)
            ->where('period_month', $periodMonth)
            ->where('status', AccountingMonthClosing::STATUS_CLOSED)
            ->exists();
        if ($monthClosed) {
            $this->fail('period', "Accounting period {$periodMonth} is closed; depreciation cannot be posted.");
        }
        $yearClosed = AccountingYearClosing::where('tenant_id', $tenantId)
            ->where('status', AccountingYearClosing::STATUS_CLOSED)
            ->whereDate('period_start', '<=', $voucherDate)
            ->whereDate('period_end', '>=', $voucherDate)
            ->exists();
        if ($yearClosed) {
            $this->fail('period', "Fiscal year {$year} is closed; depreciation cannot be posted.");
        }

        $expenseAccount = $this->ledger->resolveAccount($tenantId, 'depreciation_expense', 'expense');
        $accumulatedAccount = $this->ledger->resolveAccount($tenantId, 'accumulated_depreciation', 'asset');

        $assets = AccountingFixedAsset::where('tenant_id', $tenantId)
            ->when($assetId, fn ($q) => $q->where('id', $assetId))
            ->where('status', '!=', AccountingFixedAsset::STATUS_DISPOSED)
            ->whereDate('purchase_date', '<=', $voucherDate)
            ->where(function ($q) use ($voucherDate) {
                $q->whereNull('depreciation_start_date')->orWhereDate('depreciation_start_date', '<=', $voucherDate);
            })
            ->orderBy('asset_code')
            ->get();

        $summary = [
            'tenant_id' => $tenantId,
            'period_month' => $periodMonth,
            'year' => $year,
            'month' => $month,
            'voucher_date' => $voucherDate,
            'eligible_assets' => $assets->count(),
            'posted_count' => 0,
            'already_posted_count' => 0,
            'skipped_count' => 0,
            'failed_count' => 0,
            'total_depreciation' => 0.0,
            'items' => [],
            'fully_depreciated_assets' => [],
        ];

        foreach ($assets as $asset) {
            $existing = AccountingAssetDepreciation::where('asset_id', $asset->id)
                ->where('period_month', $periodMonth)
                ->first();
            if ($existing) {
                $summary['already_posted_count']++;
                $summary['items'][] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name,
                    'status' => 'already_posted',
                    'amount' => round((float) $existing->amount, 2),
                    'depreciation_id' => $existing->id,
                ];
                continue;
            }

            $calc = $this->calculateMonthlyDepreciation($asset, $monthDate);
            if (! $calc['eligible'] || $calc['amount'] <= 0) {
                $summary['skipped_count']++;
                if (! $asset->is_fully_depreciated && $calc['remaining_depreciable'] <= 0.004 && $asset->status !== AccountingFixedAsset::STATUS_DISPOSED) {
                    $asset->update([
                        'is_fully_depreciated' => true,
                        'current_book_value' => round((float) $asset->purchase_price - (float) $asset->accumulated_depreciation, 2),
                    ]);
                    $this->alertFullyDepreciated($asset);
                }
                $summary['items'][] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name,
                    'status' => 'skipped',
                    'amount' => 0.0,
                    'reason' => $calc['reason'],
                ];
                continue;
            }

            try {
                $voucher = DB::transaction(function () use (
                    $tenantId, $asset, $periodMonth, $voucherDate, $calc, $userId,
                    $expenseAccount, $accumulatedAccount
                ) {
                    $voucher = $this->ledger->postVoucher([
                        'tenant_id' => $tenantId,
                        'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                        'voucher_date' => $voucherDate,
                        'narration' => "Monthly depreciation - {$asset->asset_code} {$asset->name} ({$periodMonth})",
                        'module' => 'accounting_fixed_asset',
                        'reference_type' => 'accounting_fixed_asset',
                        'reference_id' => $asset->id,
                        'reference_action' => 'depreciate:'.$periodMonth,
                        'entries' => [
                            [
                                'account_id' => $expenseAccount->id,
                                'debit' => $calc['amount'],
                                'credit' => 0,
                                'description' => 'Depreciation expense - '.$asset->asset_code,
                            ],
                            [
                                'account_id' => $accumulatedAccount->id,
                                'debit' => 0,
                                'credit' => $calc['amount'],
                                'description' => 'Accumulated depreciation - '.$asset->asset_code,
                            ],
                        ],
                        'created_by' => $userId,
                        'prepared_by' => $userId,
                    ]);

                    $newAccumulated = round((float) $asset->accumulated_depreciation + $calc['amount'], 2);
                    $bookAfter = round((float) $asset->purchase_price - $newAccumulated, 2);
                    $fullyDepreciated = $newAccumulated >= round((float) $asset->purchase_price - (float) $asset->salvage_value, 2) - 0.004;

                    $depreciation = AccountingAssetDepreciation::create([
                        'tenant_id' => $tenantId,
                        'asset_id' => $asset->id,
                        'period_month' => $periodMonth,
                        'depreciation_date' => $voucherDate,
                        'amount' => $calc['amount'],
                        'accumulated_total' => $newAccumulated,
                        'book_value_after' => $bookAfter,
                        'method' => $calc['method'],
                        'voucher_id' => $voucher->id,
                        'posted_by' => $userId,
                        'notes' => 'Auto depreciation '.$periodMonth,
                    ]);

                    $asset->update([
                        'accumulated_depreciation' => $newAccumulated,
                        'current_book_value' => $bookAfter,
                        'is_fully_depreciated' => $fullyDepreciated,
                    ]);

                    return $depreciation;
                });

                if ($asset->fresh()->is_fully_depreciated) {
                    $this->alertFullyDepreciated($asset->fresh());
                    $summary['fully_depreciated_assets'][] = [
                        'asset_id' => $asset->id,
                        'asset_code' => $asset->asset_code,
                        'asset_name' => $asset->name,
                    ];
                }

                $summary['posted_count']++;
                $summary['total_depreciation'] = round($summary['total_depreciation'] + $calc['amount'], 2);
                $summary['items'][] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name,
                    'status' => 'posted',
                    'amount' => $calc['amount'],
                    'accumulated_total' => $calc['accumulated_after'],
                    'book_value_after' => $calc['book_value_after'],
                    'method' => $calc['method'],
                    'voucher_id' => $voucher->id,
                    'depreciation_id' => $depreciation->id,
                ];
            } catch (\Throwable $e) {
                $summary['failed_count']++;
                $summary['items'][] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name,
                    'status' => 'failed',
                    'amount' => $calc['amount'],
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $summary;
    }

    private function alertFullyDepreciated(AccountingFixedAsset $asset): void
    {
        $existing = AccountingAlert::where('tenant_id', $asset->tenant_id)
            ->where('alert_type', 'asset_fully_depreciated')
            ->where('is_read', false)
            ->get()
            ->contains(function ($alert) use ($asset) {
                $ctx = is_array($alert->context) ? $alert->context : [];

                return ($ctx['asset_id'] ?? null) === $asset->id;
            });
        if ($existing) {
            return;
        }

        $this->chart->alert(
            $asset->tenant_id,
            'asset_fully_depreciated',
            "Asset {$asset->asset_code} - {$asset->name} is fully depreciated.",
            AccountingAlert::SEVERITY_WARNING,
            [
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'purchase_price' => round((float) $asset->purchase_price, 2),
                'accumulated_depreciation' => round((float) $asset->accumulated_depreciation, 2),
                'salvage_value' => round((float) $asset->salvage_value, 2),
            ]
        );
    }

    public function checkFullyDepreciatedAlerts(?string $tenantId = null): array
    {
        $query = AccountingFixedAsset::where('status', '!=', AccountingFixedAsset::STATUS_DISPOSED)
            ->where('is_fully_depreciated', true);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }
        $assets = $query->get();
        $created = 0;
        foreach ($assets as $asset) {
            $before = AccountingAlert::where('tenant_id', $asset->tenant_id)
                ->where('alert_type', 'asset_fully_depreciated')
                ->where('is_read', false)
                ->count();
            $this->alertFullyDepreciated($asset);
            $after = AccountingAlert::where('tenant_id', $asset->tenant_id)
                ->where('alert_type', 'asset_fully_depreciated')
                ->where('is_read', false)
                ->count();
            if ($after > $before) {
                $created++;
            }
        }

        return ['checked' => $assets->count(), 'alerts_created' => $created];
    }

    public function fullyDepreciatedAssets(string $tenantId): Collection
    {
        return AccountingFixedAsset::where('tenant_id', $tenantId)
            ->where('status', '!=', AccountingFixedAsset::STATUS_DISPOSED)
            ->where(function ($q) {
                $q->where('is_fully_depreciated', true)
                    ->orWhereRaw('accumulated_depreciation >= (purchase_price - salvage_value)');
            })
            ->with('category:id,name')
            ->orderBy('asset_code')
            ->get();
    }

    // ── Asset schedule ─────────────────────────────────────────────────

    public function assetSchedule(string $tenantId, ?int $year = null): array
    {
        $year = $year ?: (int) now()->year;
        $start = "{$year}-01-01";
        $end = "{$year}-12-31";

        $assets = AccountingFixedAsset::where('tenant_id', $tenantId)
            ->whereDate('purchase_date', '<=', $end)
            ->with(['category:id,name', 'disposals' => function ($q) {
                $q->where('status', AccountingAssetDisposal::STATUS_APPROVED);
            }])
            ->orderBy('asset_code')
            ->get();

        $rows = [];
        $totals = [
            'opening_book_value' => 0.0,
            'additions' => 0.0,
            'depreciation' => 0.0,
            'disposals' => 0.0,
            'closing_book_value' => 0.0,
        ];

        foreach ($assets as $asset) {
            $cost = round((float) $asset->purchase_price, 2);
            $purchaseDate = $asset->purchase_date?->toDateString();
            if (! $purchaseDate) {
                continue;
            }

            $approvedDisposals = $asset->disposals->filter(fn ($d) => $d->disposal_date && $d->disposal_date->toDateString() <= $end)->values();
            $disposalInYear = $approvedDisposals->first(fn ($d) => $d->disposal_date->toDateString() >= $start);
            $disposedBeforeYear = $approvedDisposals->contains(fn ($d) => $d->disposal_date->toDateString() < $start);
            if ($disposedBeforeYear) {
                continue;
            }

            $purchasedThisYear = $purchaseDate >= $start && $purchaseDate <= $end;
            $openingCost = $purchasedThisYear ? 0.0 : $cost;
            $accumBeforeStart = AccountingAssetDepreciation::where('asset_id', $asset->id)
                ->whereDate('depreciation_date', '<', $start)
                ->sum('amount');
            $accumBeforeStart = min(round((float) $accumBeforeStart, 2), $cost);
            $openingBook = round($openingCost - ($purchasedThisYear ? 0.0 : $accumBeforeStart), 2);

            $additions = $purchasedThisYear ? $cost : 0.0;
            $depreciation = round((float) AccountingAssetDepreciation::where('asset_id', $asset->id)
                ->whereDate('depreciation_date', '>=', $start)
                ->whereDate('depreciation_date', '<=', $end)
                ->sum('amount'), 2);

            // Also include any depreciation records taken up on a different date but period within year
            $depreciationPeriod = round((float) AccountingAssetDepreciation::where('asset_id', $asset->id)
                ->where('period_month', 'like', "{$year}-%")
                ->sum('amount'), 2);
            if ($depreciationPeriod > $depreciation) {
                $depreciation = $depreciationPeriod;
            }

            $disposalBook = 0.0;
            if ($disposalInYear) {
                $disposalBook = round((float) $disposalInYear->book_value, 2);
            }
            $disposalsNegative = $disposalBook > 0 ? -$disposalBook : 0.0;

            $closingBook = round($openingBook + $additions - $depreciation + $disposalsNegative, 2);

            $totals['opening_book_value'] += $openingBook;
            $totals['additions'] += $additions;
            $totals['depreciation'] += $depreciation;
            $totals['disposals'] += $disposalsNegative;
            $totals['closing_book_value'] += $closingBook;

            $rows[] = [
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'asset_name' => $asset->name,
                'category' => $asset->category?->name,
                'purchase_date' => $purchaseDate,
                'status' => $asset->status,
                'opening_book_value' => $openingBook,
                'additions' => $additions,
                'depreciation' => $depreciation,
                'disposals' => $disposalsNegative,
                'closing_book_value' => $closingBook,
            ];
        }

        foreach ($totals as $key => $value) {
            $totals[$key] = round($value, 2);
        }

        return [
            'title' => 'Fixed Asset Schedule',
            'fiscal_year' => $year,
            'period_start' => $start,
            'period_end' => $end,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    public function assetDepreciationHistory(AccountingFixedAsset $asset, ?int $year = null): array
    {
        $records = AccountingAssetDepreciation::where('asset_id', $asset->id)
            ->when($year, fn ($q) => $q->where('period_month', 'like', "{$year}-%"))
            ->orderBy('period_month')
            ->get();

        return [
            'asset_id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'asset_name' => $asset->name,
            'purchase_price' => round((float) $asset->purchase_price, 2),
            'salvage_value' => round((float) $asset->salvage_value, 2),
            'accumulated_depreciation' => round((float) $asset->accumulated_depreciation, 2),
            'current_book_value' => round((float) $asset->current_book_value, 2),
            'is_fully_depreciated' => (bool) $asset->is_fully_depreciated,
            'records' => $records,
        ];
    }

    // ── Disposals ──────────────────────────────────────────────────────

    public function nextDisposalNumber(string $tenantId, int $year): string
    {
        $prefix = "DSP-{$year}-";
        $codes = AccountingAssetDisposal::where('tenant_id', $tenantId)
            ->where('disposal_number', 'like', $prefix.'%')
            ->pluck('disposal_number');
        $max = 0;
        foreach ($codes as $code) {
            $max = max($max, (int) substr((string) $code, strlen($prefix)));
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    public function requestDisposal(AccountingFixedAsset $asset, array $data, ?string $userId = null): AccountingAssetDisposal
    {
        if ($asset->status === AccountingFixedAsset::STATUS_DISPOSED) {
            $this->fail('asset', 'Asset is already disposed.');
        }
        $type = (string) ($data['disposal_type'] ?? AccountingAssetDisposal::TYPE_WRITE_OFF);
        if (! in_array($type, AccountingAssetDisposal::TYPES, true)) {
            $this->fail('disposal_type', 'Invalid disposal type.');
        }
        $pending = AccountingAssetDisposal::where('asset_id', $asset->id)
            ->where('status', AccountingAssetDisposal::STATUS_PENDING)
            ->exists();
        if ($pending) {
            $this->fail('asset', 'A pending disposal request already exists for this asset.');
        }

        $disposalDate = isset($data['disposal_date']) && $data['disposal_date']
            ? Carbon::parse($data['disposal_date'])->toDateString()
            : now()->toDateString();
        $saleAmount = $type === AccountingAssetDisposal::TYPE_SALE ? round((float) ($data['sale_amount'] ?? 0), 2) : 0.0;
        if ($saleAmount < 0) {
            $this->fail('sale_amount', 'Sale amount cannot be negative.');
        }

        $accumulated = round((float) $asset->accumulated_depreciation, 2);
        $bookValue = round(max(0.0, (float) $asset->purchase_price - $accumulated), 2);
        $gain = 0.0;
        $loss = 0.0;
        if ($type === AccountingAssetDisposal::TYPE_SALE) {
            if ($saleAmount > $bookValue) {
                $gain = round($saleAmount - $bookValue, 2);
            } elseif ($saleAmount < $bookValue) {
                $loss = round($bookValue - $saleAmount, 2);
            }
        } else {
            $loss = $bookValue;
        }

        $year = Carbon::parse($disposalDate)->year;

        return AccountingAssetDisposal::create([
            'tenant_id' => $asset->tenant_id,
            'disposal_number' => $this->nextDisposalNumber($asset->tenant_id, $year),
            'asset_id' => $asset->id,
            'disposal_type' => $type,
            'disposal_date' => $disposalDate,
            'sale_amount' => $saleAmount,
            'payment_method' => $data['payment_method'] ?? null,
            'book_value' => $bookValue,
            'accumulated_depreciation' => $accumulated,
            'gain_amount' => $gain,
            'loss_amount' => $loss,
            'buyer_name' => isset($data['buyer_name']) ? trim((string) $data['buyer_name']) ?: null : null,
            'reason' => isset($data['reason']) ? trim((string) $data['reason']) ?: null : null,
            'document_path' => isset($data['document_path']) ? trim((string) $data['document_path']) ?: null : null,
            'status' => AccountingAssetDisposal::STATUS_PENDING,
            'requested_by' => $userId,
        ])->fresh(['asset']);
    }

    public function approveDisposal(AccountingAssetDisposal $disposal, ?string $userId = null): AccountingAssetDisposal
    {
        if ($disposal->status !== AccountingAssetDisposal::STATUS_PENDING) {
            $this->fail('status', 'Only pending disposals can be approved.');
        }
        $asset = AccountingFixedAsset::where('tenant_id', $disposal->tenant_id)->where('id', $disposal->asset_id)->first();
        if (! $asset) {
            $this->fail('asset_id', 'Asset not found.');
        }
        if ($asset->status === AccountingFixedAsset::STATUS_DISPOSED) {
            $this->fail('asset', 'Asset is already disposed.');
        }

        $asset->loadMissing('category');
        $this->chart->ensureDefaults($disposal->tenant_id);

        $cost = round((float) $asset->purchase_price, 2);
        $accumulated = round((float) $asset->accumulated_depreciation, 2);
        $bookValue = round(max(0.0, $cost - $accumulated), 2);
        $type = $disposal->disposal_type;
        $saleAmount = $type === AccountingAssetDisposal::TYPE_SALE ? round((float) $disposal->sale_amount, 2) : 0.0;
        $gain = 0.0;
        $loss = 0.0;
        if ($type === AccountingAssetDisposal::TYPE_SALE) {
            if ($saleAmount > $bookValue) {
                $gain = round($saleAmount - $bookValue, 2);
            } elseif ($saleAmount < $bookValue) {
                $loss = round($bookValue - $saleAmount, 2);
            }
        } else {
            $loss = $bookValue;
        }

        $assetAccount = $asset->asset_account_id
            ? Account::where('tenant_id', $disposal->tenant_id)->where('id', $asset->asset_account_id)->first()
            : null;
        if (! $assetAccount && $asset->category?->asset_account_id) {
            $assetAccount = Account::where('tenant_id', $disposal->tenant_id)->where('id', $asset->category->asset_account_id)->first();
        }
        if (! $assetAccount) {
            $this->fail('asset_account', 'Asset account is not configured for this asset.');
        }

        $accumulatedAccount = $this->ledger->resolveAccount($disposal->tenant_id, 'accumulated_depreciation', 'asset');
        $lossAccount = $this->ledger->resolveAccount($disposal->tenant_id, 'loss_on_disposal', 'expense');
        $gainAccount = $this->ledger->resolveAccount($disposal->tenant_id, 'gain_on_disposal', 'income');

        $entries = [];
        if ($saleAmount > 0) {
            $depositAccount = $this->ledger->depositAccountFor($disposal->tenant_id, $disposal->payment_method ?: 'cash');
            $entries[] = [
                'account_id' => $depositAccount->id,
                'debit' => $saleAmount,
                'credit' => 0,
                'description' => 'Sale proceeds - '.$asset->asset_code,
            ];
        }
        if ($accumulated > 0) {
            $entries[] = [
                'account_id' => $accumulatedAccount->id,
                'debit' => $accumulated,
                'credit' => 0,
                'description' => 'Accumulated depreciation - '.$asset->asset_code,
            ];
        }
        if ($loss > 0) {
            $entries[] = [
                'account_id' => $lossAccount->id,
                'debit' => $loss,
                'credit' => 0,
                'description' => 'Loss on disposal - '.$asset->asset_code,
            ];
        }
        if ($cost > 0) {
            $entries[] = [
                'account_id' => $assetAccount->id,
                'debit' => 0,
                'credit' => $cost,
                'description' => 'Asset cost disposed - '.$asset->asset_code,
            ];
        }
        if ($gain > 0) {
            $entries[] = [
                'account_id' => $gainAccount->id,
                'debit' => 0,
                'credit' => $gain,
                'description' => 'Gain on disposal - '.$asset->asset_code,
            ];
        }

        $disposalDate = $disposal->disposal_date?->toDateString() ?? now()->toDateString();

        $disposal = DB::transaction(function () use (
            $disposal, $asset, $userId, $entries, $disposalDate, $accumulated, $bookValue, $gain, $loss
        ) {
            $voucher = null;
            if (count($entries) >= 2) {
                $voucher = $this->ledger->postVoucher([
                    'tenant_id' => $disposal->tenant_id,
                    'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                    'voucher_date' => $disposalDate,
                    'narration' => 'Asset disposal ('.str_replace('_', ' ', $disposal->disposal_type).') - '.$asset->asset_code.' '.$asset->name,
                    'module' => 'accounting_fixed_asset',
                    'reference_type' => 'accounting_asset_disposal',
                    'reference_id' => $disposal->id,
                    'reference_action' => 'dispose',
                    'entries' => $entries,
                    'created_by' => $userId,
                    'prepared_by' => $userId,
                    'approved_by' => $userId,
                ]);
            }

            $disposal->update([
                'status' => AccountingAssetDisposal::STATUS_APPROVED,
                'approved_by' => $userId,
                'approved_at' => now(),
                'book_value' => $bookValue,
                'accumulated_depreciation' => $accumulated,
                'gain_amount' => $gain,
                'loss_amount' => $loss,
                'voucher_id' => $voucher?->id,
            ]);

            $asset->update([
                'status' => AccountingFixedAsset::STATUS_DISPOSED,
                'disposed_at' => Carbon::parse($disposalDate)->endOfDay(),
                'current_book_value' => 0,
            ]);

            return $disposal->fresh(['asset', 'voucher']);
        });

        return $disposal;
    }

    public function rejectDisposal(AccountingAssetDisposal $disposal, ?string $userId = null, ?string $reason = null): AccountingAssetDisposal
    {
        if ($disposal->status !== AccountingAssetDisposal::STATUS_PENDING) {
            $this->fail('status', 'Only pending disposals can be rejected.');
        }
        $disposal->update([
            'status' => AccountingAssetDisposal::STATUS_REJECTED,
            'rejection_reason' => $reason !== null ? trim($reason) ?: null : null,
        ]);

        return $disposal->fresh(['asset']);
    }

    public function lostAssetsReport(string $tenantId): array
    {
        $theftDisposals = AccountingAssetDisposal::where('tenant_id', $tenantId)
            ->where('disposal_type', AccountingAssetDisposal::TYPE_THEFT_LOSS)
            ->where('status', AccountingAssetDisposal::STATUS_APPROVED)
            ->with('asset')
            ->orderByDesc('disposal_date')
            ->get()
            ->map(function (AccountingAssetDisposal $d) {
                $asset = $d->asset;

                return [
                    'disposal_id' => $d->id,
                    'disposal_number' => $d->disposal_number,
                    'disposal_date' => $d->disposal_date?->toDateString(),
                    'asset_id' => $asset?->id,
                    'asset_code' => $asset?->asset_code,
                    'asset_name' => $asset?->name,
                    'last_known_location' => $asset ? trim(implode(', ', array_filter([$asset->location_building, $asset->location_floor, $asset->location_room]))) : null,
                    'last_responsible_person' => $asset?->responsible_person_name,
                    'book_value' => round((float) $d->book_value, 2),
                    'loss_amount' => round((float) $d->loss_amount, 2),
                    'reason' => $d->reason,
                    'document_path' => $d->document_path,
                ];
            })->values();

        $missingItems = AccountingAssetAuditItem::where('tenant_id', $tenantId)
            ->where('scan_status', AccountingAssetAuditItem::SCAN_MISSING)
            ->with(['asset', 'audit:id,audit_number,audit_date,audit_type,status'])
            ->orderByDesc('created_at')
            ->get()
            ->map(function (AccountingAssetAuditItem $item) {
                $asset = $item->asset;

                return [
                    'audit_id' => $item->audit_id,
                    'audit_number' => $item->audit?->audit_number,
                    'audit_date' => $item->audit?->audit_date?->toDateString(),
                    'audit_type' => $item->audit?->audit_type,
                    'asset_id' => $item->asset_id,
                    'asset_code' => $item->asset_code ?: $asset?->asset_code,
                    'asset_name' => $item->asset_name ?: $asset?->name,
                    'last_known_location' => $asset ? trim(implode(', ', array_filter([$asset->location_building, $asset->location_floor, $asset->location_room]))) : null,
                    'last_responsible_person' => $asset?->responsible_person_name ?: $item->expected_responsible_person,
                    'notes' => $item->notes,
                ];
            })->values();

        return [
            'title' => 'Lost Asset Report',
            'theft_loss_disposals' => $theftDisposals,
            'audit_missing_assets' => $missingItems,
            'summary' => [
                'theft_loss_count' => $theftDisposals->count(),
                'audit_missing_count' => $missingItems->count(),
                'theft_loss_amount' => round((float) $theftDisposals->sum('loss_amount'), 2),
            ],
        ];
    }

    // ── Transfers ──────────────────────────────────────────────────────

    public function requestTransfer(AccountingFixedAsset $asset, array $data, ?string $userId = null): AccountingAssetTransfer
    {
        if ($asset->status === AccountingFixedAsset::STATUS_DISPOSED) {
            $this->fail('asset', 'Disposed assets cannot be transferred.');
        }
        $type = (string) ($data['transfer_type'] ?? AccountingAssetTransfer::TYPE_LOCATION);
        if (! in_array($type, [AccountingAssetTransfer::TYPE_LOCATION, AccountingAssetTransfer::TYPE_PERSON], true)) {
            $this->fail('transfer_type', 'Transfer type must be location or person.');
        }

        $payload = [
            'tenant_id' => $asset->tenant_id,
            'asset_id' => $asset->id,
            'transfer_type' => $type,
            'from_building' => $asset->location_building,
            'from_floor' => $asset->location_floor,
            'from_room' => $asset->location_room,
            'from_person_id' => $asset->responsible_person_id,
            'from_person_name' => $asset->responsible_person_name,
            'reason' => isset($data['reason']) ? trim((string) $data['reason']) ?: null : null,
            'status' => AccountingAssetTransfer::STATUS_PENDING,
            'requested_by' => $userId,
        ];

        if ($type === AccountingAssetTransfer::TYPE_PERSON) {
            $toName = isset($data['to_person_name']) ? trim((string) $data['to_person_name']) : '';
            if ($toName === '' && empty($data['to_person_id'])) {
                $this->fail('to_person_name', 'New responsible person is required for a person transfer.');
            }
            $payload['to_person_id'] = $data['to_person_id'] ?? null;
            $payload['to_person_name'] = $toName !== '' ? $toName : null;
        } else {
            $toBuilding = isset($data['to_building']) ? trim((string) $data['to_building']) : null;
            $toFloor = isset($data['to_floor']) ? trim((string) $data['to_floor']) : null;
            $toRoom = isset($data['to_room']) ? trim((string) $data['to_room']) : null;
            if (! $toBuilding && ! $toFloor && ! $toRoom) {
                $this->fail('to_building', 'At least one destination location field is required.');
            }
            $payload['to_building'] = $toBuilding ?: null;
            $payload['to_floor'] = $toFloor ?: null;
            $payload['to_room'] = $toRoom ?: null;
        }

        return AccountingAssetTransfer::create($payload)->fresh(['asset']);
    }

    public function approveTransfer(AccountingAssetTransfer $transfer, ?string $userId = null): AccountingAssetTransfer
    {
        if ($transfer->status !== AccountingAssetTransfer::STATUS_PENDING) {
            $this->fail('status', 'Only pending transfers can be approved.');
        }
        $asset = AccountingFixedAsset::where('tenant_id', $transfer->tenant_id)->where('id', $transfer->asset_id)->first();
        if (! $asset) {
            $this->fail('asset_id', 'Asset not found.');
        }

        DB::transaction(function () use ($transfer, $asset, $userId) {
            if ($transfer->transfer_type === AccountingAssetTransfer::TYPE_PERSON) {
                $asset->update([
                    'responsible_person_id' => $transfer->to_person_id,
                    'responsible_person_name' => $transfer->to_person_name,
                ]);
            } else {
                $asset->update([
                    'location_building' => $transfer->to_building ?: $asset->location_building,
                    'location_floor' => $transfer->to_floor ?: $asset->location_floor,
                    'location_room' => $transfer->to_room ?: $asset->location_room,
                ]);
            }
            $transfer->update([
                'status' => AccountingAssetTransfer::STATUS_APPROVED,
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);
        });

        return $transfer->fresh(['asset']);
    }

    public function rejectTransfer(AccountingAssetTransfer $transfer, ?string $userId = null, ?string $reason = null): AccountingAssetTransfer
    {
        if ($transfer->status !== AccountingAssetTransfer::STATUS_PENDING) {
            $this->fail('status', 'Only pending transfers can be rejected.');
        }
        $transfer->update([
            'status' => AccountingAssetTransfer::STATUS_REJECTED,
            'rejection_reason' => $reason !== null ? trim($reason) ?: null : null,
        ]);

        return $transfer->fresh(['asset']);
    }

    // ── Check-in / Check-out ───────────────────────────────────────────

    public function checkoutAsset(AccountingFixedAsset $asset, array $data, ?string $userId = null): AccountingAssetCheckout
    {
        if ($asset->status === AccountingFixedAsset::STATUS_DISPOSED) {
            $this->fail('asset', 'Disposed assets cannot be checked out.');
        }
        $open = AccountingAssetCheckout::where('asset_id', $asset->id)
            ->where('status', AccountingAssetCheckout::STATUS_CHECKED_OUT)
            ->exists();
        if ($open) {
            $this->fail('asset', 'Asset is already checked out and not yet returned.');
        }
        $name = trim((string) ($data['checked_out_by_name'] ?? ''));
        if ($name === '') {
            $this->fail('checked_out_by_name', 'Checked out by name is required.');
        }

        return AccountingAssetCheckout::create([
            'tenant_id' => $asset->tenant_id,
            'asset_id' => $asset->id,
            'checked_out_by_user_id' => $data['checked_out_by_user_id'] ?? null,
            'checked_out_by_name' => $name,
            'checked_out_at' => isset($data['checked_out_at']) && $data['checked_out_at'] ? Carbon::parse($data['checked_out_at']) : now(),
            'expected_return_at' => isset($data['expected_return_at']) && $data['expected_return_at'] ? Carbon::parse($data['expected_return_at']) : null,
            'status' => AccountingAssetCheckout::STATUS_CHECKED_OUT,
            'notes' => isset($data['notes']) ? trim((string) $data['notes']) ?: null : null,
            'created_by' => $userId,
        ])->fresh(['asset']);
    }

    public function checkinAsset(AccountingAssetCheckout $checkout, array $data = [], ?string $userId = null): AccountingAssetCheckout
    {
        if ($checkout->status === AccountingAssetCheckout::STATUS_RETURNED) {
            $this->fail('status', 'This checkout is already returned.');
        }
        $receivedName = isset($data['received_by_name']) ? trim((string) $data['received_by_name']) : '';
        if ($receivedName === '' && ! empty($data['received_by_user_id']) && empty($userId)) {
            $receivedName = null;
        }
        $notes = $checkout->notes;
        if (isset($data['notes']) && trim((string) $data['notes']) !== '') {
            $notes = trim(($notes ? $notes."\n" : '').trim((string) $data['notes']));
        }

        $checkout->update([
            'status' => AccountingAssetCheckout::STATUS_RETURNED,
            'checked_in_at' => isset($data['checked_in_at']) && $data['checked_in_at'] ? Carbon::parse($data['checked_in_at']) : now(),
            'received_by_user_id' => $data['received_by_user_id'] ?? $userId,
            'received_by_name' => $receivedName !== '' ? $receivedName : null,
            'notes' => $notes,
        ]);

        return $checkout->fresh(['asset']);
    }

    // ── Physical Audit ─────────────────────────────────────────────────

    public function nextAuditNumber(string $tenantId, int $year): string
    {
        $prefix = "AUD-{$year}-";
        $codes = AccountingAssetAudit::where('tenant_id', $tenantId)
            ->where('audit_number', 'like', $prefix.'%')
            ->pluck('audit_number');
        $max = 0;
        foreach ($codes as $code) {
            $max = max($max, (int) substr((string) $code, strlen($prefix)));
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    public function createAudit(string $tenantId, array $data, ?string $userId = null): AccountingAssetAudit
    {
        $type = (string) ($data['audit_type'] ?? AccountingAssetAudit::TYPE_PHYSICAL);
        if (! in_array($type, AccountingAssetAudit::TYPES, true)) {
            $this->fail('audit_type', 'Audit type must be physical or annual_verification.');
        }
        $auditDate = isset($data['audit_date']) && $data['audit_date']
            ? Carbon::parse($data['audit_date'])->toDateString()
            : now()->toDateString();
        $year = Carbon::parse($auditDate)->year;

        return DB::transaction(function () use ($tenantId, $data, $userId, $type, $auditDate, $year) {
            $audit = AccountingAssetAudit::create([
                'tenant_id' => $tenantId,
                'audit_number' => $this->nextAuditNumber($tenantId, $year),
                'title' => isset($data['title']) ? trim((string) $data['title']) ?: null : null,
                'audit_type' => $type,
                'audit_date' => $auditDate,
                'status' => AccountingAssetAudit::STATUS_IN_PROGRESS,
                'conducted_by' => $userId,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) ?: null : null,
            ]);

            $assets = AccountingFixedAsset::where('tenant_id', $tenantId)
                ->where('status', '!=', AccountingFixedAsset::STATUS_DISPOSED)
                ->orderBy('asset_code')
                ->get();

            foreach ($assets as $asset) {
                AccountingAssetAuditItem::create([
                    'tenant_id' => $tenantId,
                    'audit_id' => $audit->id,
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name,
                    'expected_building' => $asset->location_building,
                    'expected_floor' => $asset->location_floor,
                    'expected_room' => $asset->location_room,
                    'expected_responsible_person' => $asset->responsible_person_name,
                    'scan_status' => AccountingAssetAuditItem::SCAN_PENDING,
                ]);
            }

            return $audit->fresh(['items']);
        });
    }

    public function scanAuditItem(AccountingAssetAudit $audit, array $data, ?string $userId = null): AccountingAssetAuditItem
    {
        if ($audit->status !== AccountingAssetAudit::STATUS_IN_PROGRESS) {
            $this->fail('status', 'Audit is already completed.');
        }

        $item = null;
        if (! empty($data['audit_item_id'])) {
            $item = AccountingAssetAuditItem::where('tenant_id', $audit->tenant_id)
                ->where('audit_id', $audit->id)
                ->where('id', $data['audit_item_id'])
                ->first();
        }
        if (! $item) {
            $code = trim((string) ($data['asset_code'] ?? $data['barcode'] ?? $data['asset_tag'] ?? ''));
            if ($code === '') {
                $this->fail('asset_code', 'Asset code/barcode is required to scan.');
            }
            $asset = AccountingFixedAsset::where('tenant_id', $audit->tenant_id)
                ->where(function ($q) use ($code) {
                    $q->where('asset_code', $code)->orWhere('asset_tag', $code);
                })
                ->first();
            if (! $asset) {
                $this->fail('asset_code', 'No asset found for the scanned code.');
            }
            $item = AccountingAssetAuditItem::where('tenant_id', $audit->tenant_id)
                ->where('audit_id', $audit->id)
                ->where('asset_id', $asset->id)
                ->first();
        }
        if (! $item) {
            $this->fail('asset_code', 'Asset is not part of this audit.');
        }

        $status = (string) ($data['scan_status'] ?? AccountingAssetAuditItem::SCAN_VERIFIED);
        if (! in_array($status, [
            AccountingAssetAuditItem::SCAN_VERIFIED,
            AccountingAssetAuditItem::SCAN_MISSING,
            AccountingAssetAuditItem::SCAN_MISPLACED,
        ], true)) {
            $this->fail('scan_status', 'Scan status must be verified, misplaced or missing.');
        }

        $item->update([
            'scan_status' => $status,
            'scanned_at' => now(),
            'scanned_by' => $userId,
            'scanned_location' => isset($data['scanned_location']) ? trim((string) $data['scanned_location']) ?: null : $item->scanned_location,
            'notes' => isset($data['notes']) ? trim((string) $data['notes']) ?: null : $item->notes,
        ]);

        return $item->fresh(['asset']);
    }

    public function buildAuditReport(AccountingAssetAudit $audit): array
    {
        $items = AccountingAssetAuditItem::where('tenant_id', $audit->tenant_id)
            ->where('audit_id', $audit->id)
            ->with('asset')
            ->get();

        $byStatus = [
            AccountingAssetAuditItem::SCAN_VERIFIED => 0,
            AccountingAssetAuditItem::SCAN_MISSING => 0,
            AccountingAssetAuditItem::SCAN_MISPLACED => 0,
            AccountingAssetAuditItem::SCAN_PENDING => 0,
        ];
        foreach ($items as $item) {
            $byStatus[$item->scan_status] = ($byStatus[$item->scan_status] ?? 0) + 1;
        }
        $total = $items->count();
        $scanned = $byStatus[AccountingAssetAuditItem::SCAN_VERIFIED]
            + $byStatus[AccountingAssetAuditItem::SCAN_MISSING]
            + $byStatus[AccountingAssetAuditItem::SCAN_MISPLACED];

        $format = fn (AccountingAssetAuditItem $item) => [
            'item_id' => $item->id,
            'asset_id' => $item->asset_id,
            'asset_code' => $item->asset_code,
            'asset_name' => $item->asset_name,
            'expected_location' => trim(implode(', ', array_filter([$item->expected_building, $item->expected_floor, $item->expected_room]))),
            'expected_responsible_person' => $item->expected_responsible_person,
            'scan_status' => $item->scan_status,
            'scanned_at' => $item->scanned_at?->toDateTimeString(),
            'scanned_location' => $item->scanned_location,
            'notes' => $item->notes,
        ];

        return [
            'audit_id' => $audit->id,
            'audit_number' => $audit->audit_number,
            'title' => $audit->title,
            'audit_type' => $audit->audit_type,
            'audit_date' => $audit->audit_date?->toDateString(),
            'status' => $audit->status,
            'total_assets' => $total,
            'scanned' => $scanned,
            'counts' => [
                'verified' => $byStatus[AccountingAssetAuditItem::SCAN_VERIFIED],
                'missing' => $byStatus[AccountingAssetAuditItem::SCAN_MISSING],
                'misplaced' => $byStatus[AccountingAssetAuditItem::SCAN_MISPLACED],
                'pending' => $byStatus[AccountingAssetAuditItem::SCAN_PENDING],
            ],
            'completion_rate' => $total > 0 ? round(($scanned / $total) * 100, 2) : 100.0,
            'missing_assets' => $items->where('scan_status', AccountingAssetAuditItem::SCAN_MISSING)->map($format)->values()->all(),
            'misplaced_assets' => $items->where('scan_status', AccountingAssetAuditItem::SCAN_MISPLACED)->map($format)->values()->all(),
            'pending_assets' => $items->where('scan_status', AccountingAssetAuditItem::SCAN_PENDING)->map($format)->values()->all(),
            'verified_assets' => $items->where('scan_status', AccountingAssetAuditItem::SCAN_VERIFIED)->map($format)->values()->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function completeAudit(AccountingAssetAudit $audit, ?string $userId = null, ?string $notes = null): AccountingAssetAudit
    {
        if ($audit->status === AccountingAssetAudit::STATUS_COMPLETED) {
            $this->fail('status', 'Audit is already completed.');
        }

        DB::transaction(function () use ($audit, $userId, $notes) {
            AccountingAssetAuditItem::where('tenant_id', $audit->tenant_id)
                ->where('audit_id', $audit->id)
                ->where('scan_status', AccountingAssetAuditItem::SCAN_PENDING)
                ->update(['scan_status' => AccountingAssetAuditItem::SCAN_MISSING]);

            $audit->update([
                'status' => AccountingAssetAudit::STATUS_COMPLETED,
                'completed_at' => now(),
                'completed_by' => $userId,
                'notes' => $notes !== null ? trim($notes) ?: $audit->notes : $audit->notes,
            ]);

            $report = $this->buildAuditReport($audit->fresh());
            $audit->update(['report' => $report]);
        });

        return $audit->fresh(['items']);
    }

    // ── Summary ────────────────────────────────────────────────────────

    public function assetSummary(string $tenantId): array
    {
        $this->ensureCategories($tenantId);
        $assets = AccountingFixedAsset::where('tenant_id', $tenantId)->with('category:id,name')->get();

        $byStatus = array_fill_keys(AccountingFixedAsset::STATUSES, 0);
        $byCategory = [];
        $totalCost = 0.0;
        $totalAccumulated = 0.0;
        $totalBook = 0.0;

        foreach ($assets as $asset) {
            $byStatus[$asset->status] = ($byStatus[$asset->status] ?? 0) + 1;
            $catName = $asset->category?->name ?? 'Uncategorized';
            if (! isset($byCategory[$catName])) {
                $byCategory[$catName] = ['category' => $catName, 'count' => 0, 'cost' => 0.0, 'accumulated_depreciation' => 0.0, 'book_value' => 0.0];
            }
            $byCategory[$catName]['count']++;
            $byCategory[$catName]['cost'] += (float) $asset->purchase_price;
            $byCategory[$catName]['accumulated_depreciation'] += (float) $asset->accumulated_depreciation;
            $byCategory[$catName]['book_value'] += (float) $asset->current_book_value;
            $totalCost += (float) $asset->purchase_price;
            $totalAccumulated += (float) $asset->accumulated_depreciation;
            $totalBook += (float) $asset->current_book_value;
        }
        foreach ($byCategory as $name => $row) {
            foreach (['cost', 'accumulated_depreciation', 'book_value'] as $k) {
                $byCategory[$name][$k] = round($row[$k], 2);
            }
        }

        $pendingDisposals = AccountingAssetDisposal::where('tenant_id', $tenantId)->where('status', AccountingAssetDisposal::STATUS_PENDING)->count();
        $pendingTransfers = AccountingAssetTransfer::where('tenant_id', $tenantId)->where('status', AccountingAssetTransfer::STATUS_PENDING)->count();
        $openCheckouts = AccountingAssetCheckout::where('tenant_id', $tenantId)->where('status', AccountingAssetCheckout::STATUS_CHECKED_OUT)->count();
        $fullyDepreciated = $this->fullyDepreciatedAssets($tenantId)->count();

        return [
            'total_assets' => $assets->count(),
            'total_cost' => round($totalCost, 2),
            'total_accumulated_depreciation' => round($totalAccumulated, 2),
            'total_book_value' => round($totalBook, 2),
            'by_status' => $byStatus,
            'by_category' => array_values($byCategory),
            'fully_depreciated_count' => $fullyDepreciated,
            'pending_disposals' => $pendingDisposals,
            'pending_transfers' => $pendingTransfers,
            'open_checkouts' => $openCheckouts,
        ];
    }
}
