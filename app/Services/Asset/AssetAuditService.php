<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetAllocation;
use App\Models\AssetAuditAdjustment;
use App\Models\AssetAuditCampaign;
use App\Models\AssetAuditItem;
use App\Models\AssetCategory;
use App\Models\User;
use App\Services\Asset\Concerns\AssetHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssetAuditService
{
    use AssetHelpers;

    public function meta(string $tenantId): array
    {
        $base = AssetAuditCampaign::where('tenant_id', $tenantId);
        $statusCounts = (clone $base)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $itemBase = AssetAuditItem::where('tenant_id', $tenantId);
        $verificationCounts = (clone $itemBase)->selectRaw('verification_status, COUNT(*) as total')->groupBy('verification_status')->pluck('total', 'verification_status');

        return [
            'feature' => 'Physical Asset Audit - Annual Audit, QR/Barcode Verification, Discrepancy & Adjustment',
            'statuses' => $this->keyOptions(AssetAuditCampaign::STATUSES),
            'verification_statuses' => $this->keyOptions(AssetAuditItem::STATUSES),
            'verification_methods' => $this->keyOptions(AssetAuditItem::VERIFICATION_METHODS),
            'adjustment_types' => $this->keyOptions(AssetAuditAdjustment::TYPES),
            'adjustment_statuses' => $this->keyOptions(AssetAuditAdjustment::STATUSES),
            'asset_statuses' => $this->keyOptions(Asset::STATUSES),
            'asset_conditions' => $this->keyOptions(Asset::CONDITIONS),
            'categories' => AssetCategory::where('tenant_id', $tenantId)
                ->orderBy('name_en')
                ->get(['id', 'name_en', 'code'])
                ->map(fn (AssetCategory $category) => [
                    'id' => $category->id,
                    'name_en' => $category->name_en,
                    'code' => $category->code,
                ])->values()->all(),
            'stats' => [
                'total_campaigns' => (int) (clone $base)->count(),
                'active_campaigns' => (int) (clone $base)->whereIn('status', [
                    AssetAuditCampaign::STATUS_PLANNED,
                    AssetAuditCampaign::STATUS_IN_PROGRESS,
                ])->count(),
                'completed_campaigns' => (int) (clone $base)->where('status', AssetAuditCampaign::STATUS_COMPLETED)->count(),
                'certificates_generated' => (int) (clone $base)->whereNotNull('certificate_generated_at')->count(),
                'total_audit_items' => (int) (clone $itemBase)->count(),
                'verified_items' => (int) ($verificationCounts[AssetAuditItem::STATUS_VERIFIED] ?? 0),
                'present_but_damaged_items' => (int) ($verificationCounts[AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED] ?? 0),
                'missing_items' => (int) ($verificationCounts[AssetAuditItem::STATUS_MISSING] ?? 0),
                'extra_items' => (int) ($verificationCounts[AssetAuditItem::STATUS_EXTRA] ?? 0),
                'pending_items' => (int) ($verificationCounts[AssetAuditItem::STATUS_PENDING] ?? 0),
                'discrepancy_items' => (int) (clone $itemBase)->where('discrepancy_flag', true)->count(),
                'pending_adjustments' => (int) AssetAuditAdjustment::where('tenant_id', $tenantId)
                    ->where('status', AssetAuditAdjustment::STATUS_PENDING)->count(),
                'applied_adjustments' => (int) AssetAuditAdjustment::where('tenant_id', $tenantId)
                    ->where('status', AssetAuditAdjustment::STATUS_APPLIED)->count(),
                'status_counts' => $statusCounts,
                'verification_status_counts' => $verificationCounts,
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AssetAuditCampaign::where('asset_audit_campaigns.tenant_id', $tenantId);
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('asset_audit_campaigns.audit_number', 'ilike', "%{$search}%")
                    ->orWhere('asset_audit_campaigns.title', 'ilike', "%{$search}%")
                    ->orWhere('asset_audit_campaigns.instructions', 'ilike', "%{$search}%");
            });
        }
        if (! empty($filters['status'])) {
            $query->where('asset_audit_campaigns.status', (string) $filters['status']);
        }
        if (! empty($filters['audit_year'])) {
            $query->where('asset_audit_campaigns.audit_year', (int) $filters['audit_year']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('asset_audit_campaigns.start_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('asset_audit_campaigns.end_date', '<=', (string) $filters['date_to']);
        }

        return $query->orderByDesc('asset_audit_campaigns.audit_year')
            ->orderByDesc('asset_audit_campaigns.start_date')
            ->orderByDesc('asset_audit_campaigns.created_at')
            ->paginate($perPage)
            ->through(fn (AssetAuditCampaign $campaign) => $this->campaignPayload($campaign));
    }

    public function schedule(string $tenantId, array $data, User $actor): array
    {
        $title = $this->assetCleanString($data['title'] ?? null);
        if ($title === null) {
            $this->fail('title', 'Audit title is required.');
        }
        $auditYear = (int) ($data['audit_year'] ?? now()->year);
        if ($auditYear < 2000 || $auditYear > 2100) {
            $this->fail('audit_year', 'Audit year must be between 2000 and 2100.');
        }
        $startDate = ! empty($data['start_date']) ? Carbon::parse((string) $data['start_date'])->startOfDay() : null;
        $endDate = ! empty($data['end_date']) ? Carbon::parse((string) $data['end_date'])->startOfDay() : null;
        if ($startDate === null || $endDate === null) {
            $this->fail('start_date', 'Audit start date and end date are required.');
        }
        if ($endDate->lt($startDate)) {
            $this->fail('end_date', 'Audit end date must be on or after start date.');
        }
        $scope = $this->normalizeScopeFilters($data['scope_filters'] ?? null, $tenantId);
        $instructions = $this->assetCleanString($data['instructions'] ?? null);

        $campaign = DB::transaction(function () use ($tenantId, $title, $auditYear, $startDate, $endDate, $scope, $instructions, $actor) {
            $this->lockTenant($tenantId);
            $campaign = AssetAuditCampaign::create([
                'tenant_id' => $tenantId,
                'audit_number' => $this->nextAuditCampaignNumber($tenantId),
                'title' => $title,
                'audit_year' => $auditYear,
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'scope_filters' => $scope === [] ? null : $scope,
                'instructions' => $instructions,
                'status' => AssetAuditCampaign::STATUS_PLANNED,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $this->assetLogAudit($tenantId, $actor, 'asset_audit_scheduled', 'asset_audit_campaign', $campaign->id, null, [
                'audit_number' => $campaign->audit_number,
                'title' => $campaign->title,
                'audit_year' => $campaign->audit_year,
                'start_date' => $campaign->start_date?->toDateString(),
                'end_date' => $campaign->end_date?->toDateString(),
                'scope_filters' => $scope,
            ]);

            return $campaign;
        });

        return $this->show($tenantId, $campaign->id);
    }

    public function updateCampaign(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findAssetAuditCampaign($tenantId, $id);
        if (in_array($campaign->status, [AssetAuditCampaign::STATUS_COMPLETED, AssetAuditCampaign::STATUS_CANCELLED], true)) {
            $this->fail('status', 'Completed or cancelled audit campaigns cannot be updated.');
        }
        $old = $campaign->only(['title', 'audit_year', 'start_date', 'end_date', 'scope_filters', 'instructions', 'status']);
        if (array_key_exists('title', $data)) {
            $title = $this->assetCleanString($data['title']);
            if ($title === null) {
                $this->fail('title', 'Audit title is required.');
            }
            $campaign->title = $title;
        }
        if (array_key_exists('audit_year', $data)) {
            $year = (int) $data['audit_year'];
            if ($year < 2000 || $year > 2100) {
                $this->fail('audit_year', 'Audit year must be between 2000 and 2100.');
            }
            $campaign->audit_year = $year;
        }
        if (array_key_exists('start_date', $data)) {
            if (empty($data['start_date'])) {
                $this->fail('start_date', 'Audit start date is required.');
            }
            $campaign->start_date = Carbon::parse((string) $data['start_date'])->startOfDay();
        }
        if (array_key_exists('end_date', $data)) {
            if (empty($data['end_date'])) {
                $this->fail('end_date', 'Audit end date is required.');
            }
            $campaign->end_date = Carbon::parse((string) $data['end_date'])->startOfDay();
        }
        if ($campaign->end_date && $campaign->start_date && $campaign->end_date->lt($campaign->start_date)) {
            $this->fail('end_date', 'Audit end date must be on or after start date.');
        }
        if (array_key_exists('scope_filters', $data)) {
            if ($campaign->asset_list_generated_at !== null) {
                $this->fail('scope_filters', 'Scope filters cannot be changed after the asset list is generated.');
            }
            $campaign->scope_filters = $this->normalizeScopeFilters($data['scope_filters'], $tenantId) ?: null;
        }
        if (array_key_exists('instructions', $data)) {
            $campaign->instructions = $this->assetCleanString($data['instructions']);
        }
        if (array_key_exists('status', $data)) {
            $status = (string) $data['status'];
            if (! isset(AssetAuditCampaign::STATUSES[$status]) || $status === AssetAuditCampaign::STATUS_COMPLETED) {
                $this->fail('status', 'Invalid audit campaign status.');
            }
            $campaign->status = $status;
        }
        $campaign->updated_by = $actor->id;

        DB::transaction(function () use ($tenantId, $campaign, $old, $actor) {
            $this->lockTenant($tenantId);
            $campaign->save();
            $this->assetLogAudit($tenantId, $actor, 'asset_audit_updated', 'asset_audit_campaign', $campaign->id, $old, [
                'audit_number' => $campaign->audit_number,
                'title' => $campaign->title,
                'audit_year' => $campaign->audit_year,
                'start_date' => $campaign->start_date?->toDateString(),
                'end_date' => $campaign->end_date?->toDateString(),
                'scope_filters' => $campaign->scope_filters,
                'status' => $campaign->status,
            ]);
        });

        return $this->show($tenantId, $campaign->id);
    }

    public function show(string $tenantId, string $id): array
    {
        $campaign = $this->findAssetAuditCampaign($tenantId, $id);
        $campaign->load([
            'startedBy:id,name_en,username,email',
            'completedBy:id,name_en,username,email',
            'createdBy:id,name_en,username,email',
        ]);
        $items = AssetAuditItem::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->with([
                'asset:id,asset_code,name_en,status,category_id,location,purchase_date,purchase_price,current_book_value',
                'asset.category:id,name_en,code',
                'category:id,name_en,code',
                'verifiedBy:id,name_en,username,email',
                'physicalVisitBy:id,name_en,username,email',
            ])
            ->orderBy('asset_code')
            ->orderBy('id')
            ->get()
            ->map(fn (AssetAuditItem $item) => $this->itemPayload($item))
            ->values()
            ->all();
        $adjustments = AssetAuditAdjustment::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->with([
                'item:id,campaign_id,asset_id,asset_code,asset_name,verification_status',
                'asset:id,asset_code,name_en,status,location,condition_at_purchase,current_book_value',
                'requestedBy:id,name_en,username,email',
                'reviewedBy:id,name_en,username,email',
                'appliedBy:id,name_en,username,email',
            ])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (AssetAuditAdjustment $adjustment) => $this->adjustmentPayload($adjustment))
            ->values()
            ->all();
        $counts = $this->countMap($tenantId, $campaign->id);
        $payload = $this->campaignPayload($campaign, $counts);
        $payload['items'] = $items;
        $payload['adjustments'] = $adjustments;
        $payload['verification_summary'] = $this->verificationSummary($counts);

        return $payload;
    }

    public function generateAssetList(string $tenantId, string $id, User $actor): array
    {
        $campaign = $this->findAssetAuditCampaign($tenantId, $id);
        if ($campaign->status === AssetAuditCampaign::STATUS_CANCELLED) {
            $this->fail('status', 'Cancelled audit campaigns cannot generate an asset list.');
        }
        if ($campaign->asset_list_generated_at !== null) {
            $this->fail('asset_list', 'Asset list has already been generated for this audit campaign.');
        }
        $scope = is_array($campaign->scope_filters) ? $campaign->scope_filters : [];
        $query = Asset::where('assets.tenant_id', $tenantId)
            ->where('assets.status', '!=', Asset::STATUS_DISPOSED)
            ->with(['currentAllocation:id,asset_id,allocation_type,location_name,person_name,recipient_name,status']);
        if (! empty($scope['category_id'])) {
            $query->whereIn('assets.category_id', $this->categoryAndDescendantIds($tenantId, (string) $scope['category_id']));
        }
        if (! empty($scope['department_id'])) {
            $query->where('assets.department_id', (string) $scope['department_id']);
        }
        if (! empty($scope['location'])) {
            $location = trim((string) $scope['location']);
            $query->where(function ($q) use ($location, $tenantId) {
                $q->where('assets.location', 'ilike', "%{$location}%")
                    ->orWhereHas('currentAllocation', fn ($aq) => $aq->where('tenant_id', $tenantId)
                        ->where('status', AssetAllocation::STATUS_ACTIVE)
                        ->where('location_name', 'ilike', "%{$location}%"));
            });
        }
        if (! empty($scope['status'])) {
            $query->where('assets.status', (string) $scope['status']);
        }
        if (! empty($scope['condition'])) {
            $query->where('assets.condition_at_purchase', (string) $scope['condition']);
        }
        if (! empty($scope['purchase_date_from'])) {
            $query->whereDate('assets.purchase_date', '>=', (string) $scope['purchase_date_from']);
        }
        if (! empty($scope['purchase_date_to'])) {
            $query->whereDate('assets.purchase_date', '<=', (string) $scope['purchase_date_to']);
        }
        if ((int) (clone $query)->count() === 0) {
            $this->fail('scope_filters', 'No active assets match the selected audit scope.');
        }

        DB::transaction(function () use ($tenantId, $campaign, $query, $actor) {
            $this->lockTenant($tenantId);
            $expected = 0;
            $query->chunkById(500, function ($assets) use ($tenantId, $campaign, &$expected) {
                foreach ($assets as $asset) {
                    AssetAuditItem::create($this->itemSeedFromAsset($tenantId, $campaign, $asset));
                    $expected++;
                }
            }, 'assets.id', 'id');
            $campaign->asset_list_generated_at = now();
            $campaign->expected_asset_count = $expected;
            $campaign->status = AssetAuditCampaign::STATUS_IN_PROGRESS;
            $campaign->started_at = $campaign->started_at ?? now();
            $campaign->started_by = $campaign->started_by ?? $actor->id;
            $campaign->updated_by = $actor->id;
            $campaign->save();
            $this->refreshCampaignCounts($campaign);
            $this->assetLogAudit($tenantId, $actor, 'asset_audit_asset_list_generated', 'asset_audit_campaign', $campaign->id, null, [
                'audit_number' => $campaign->audit_number,
                'expected_asset_count' => $expected,
                'scope_filters' => $campaign->scope_filters,
                'asset_list_generated_at' => $campaign->asset_list_generated_at?->toIso8601String(),
            ]);
        });

        return $this->show($tenantId, $campaign->id);
    }

    public function assetList(string $tenantId, string $id): array
    {
        $campaign = $this->findAssetAuditCampaign($tenantId, $id);
        if ($campaign->asset_list_generated_at === null) {
            $this->fail('asset_list', 'Generate the audit asset list before downloading it.');
        }
        $items = AssetAuditItem::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->with(['asset:id,asset_code,name_en,status,category_id,location', 'asset.category:id,name_en,code', 'category:id,name_en,code'])
            ->orderBy('asset_code')
            ->orderBy('id')
            ->get()
            ->map(fn (AssetAuditItem $item) => $this->itemPayload($item))
            ->values()
            ->all();
        $rows = array_map(fn (array $item) => [
            $item['asset_code'] ?? '',
            $item['asset_name'] ?? '',
            $item['category_name'] ?? '',
            $item['expected_location'] ?? '',
            $item['expected_custodian'] ?? '',
            $item['expected_condition'] ?? '',
            $item['verification_status_label'] ?? '',
            $item['physical_location'] ?? '',
            $item['remarks'] ?? '',
        ], $items);

        return [
            'campaign' => $this->campaignPayload($campaign),
            'headers' => ['Asset Code', 'Asset Name', 'Category', 'Expected Location', 'Expected Custodian', 'Expected Condition', 'Verification Status', 'Physical Location', 'Remarks'],
            'rows' => $rows,
            'items' => $items,
            'total' => count($items),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function physicalVisit(string $tenantId, string $campaignId, string $itemId, array $data, User $actor): array
    {
        $campaign = $this->findAssetAuditCampaign($tenantId, $campaignId);
        if (in_array($campaign->status, [AssetAuditCampaign::STATUS_CANCELLED, AssetAuditCampaign::STATUS_COMPLETED], true)) {
            $this->fail('status', 'Physical visits cannot be recorded for cancelled or completed audits.');
        }
        $item = $this->findAssetAuditItem($tenantId, $campaign->id, $itemId);
        $old = $this->itemSnapshot($item);
        $item->physical_location = array_key_exists('physical_location', $data)
            ? $this->assetCleanString($data['physical_location'])
            : $item->physical_location;
        $item->physical_condition = array_key_exists('physical_condition', $data)
            ? $this->assetCleanString($data['physical_condition'])
            : $item->physical_condition;
        if (array_key_exists('remarks', $data)) {
            $item->remarks = $this->assetCleanString($data['remarks']);
        }
        $item->physical_visit_at = ! empty($data['physical_visit_at'])
            ? Carbon::parse((string) $data['physical_visit_at'])
            : now();
        $item->physical_visit_by = $actor->id;
        if (! empty($data['status']) && isset(AssetAuditItem::STATUSES[(string) $data['status']])) {
            $this->applyItemResult($item, (string) $data['status'], $actor, (string) ($data['verification_method'] ?? AssetAuditItem::METHOD_MANUAL));
        }
        if (array_key_exists('photos', $data)) {
            $item->photos = $this->normalizePhotos($data['photos']);
        }

        DB::transaction(function () use ($tenantId, $campaign, $item, $old, $actor) {
            $this->lockTenant($tenantId);
            $item->save();
            $this->refreshCampaignCounts($campaign);
            $this->assetLogAudit($tenantId, $actor, 'asset_audit_physical_visit_recorded', 'asset_audit_item', $item->id, $old, [
                'campaign_id' => $campaign->id,
                'audit_number' => $campaign->audit_number,
                'asset_code' => $item->asset_code,
                'physical_location' => $item->physical_location,
                'physical_condition' => $item->physical_condition,
                'physical_visit_at' => $item->physical_visit_at?->toIso8601String(),
                'verification_status' => $item->verification_status,
            ]);
        });

        $item->load(['asset.category:id,name_en,code', 'category:id,name_en,code', 'verifiedBy:id,name_en,username,email', 'physicalVisitBy:id,name_en,username,email']);

        return [
            'campaign_id' => $campaign->id,
            'audit_number' => $campaign->audit_number,
            'item' => $this->itemPayload($item),
            'campaign_summary' => $this->campaignPayload($campaign->fresh()),
        ];
    }

    public function scan(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findAssetAuditCampaign($tenantId, $campaignId);
        if ($campaign->status === AssetAuditCampaign::STATUS_CANCELLED) {
            $this->fail('status', 'Verification scanning is not allowed for a cancelled audit campaign.');
        }
        if ($campaign->asset_list_generated_at === null) {
            $this->fail('asset_list', 'Generate the audit asset list before scanning assets.');
        }
        $rawCode = $this->assetCleanString($data['code'] ?? $data['scanned_code'] ?? null);
        if ($rawCode === null) {
            $this->fail('code', 'QR or barcode value is required.');
        }
        $method = (string) ($data['method'] ?? $data['verification_method'] ?? AssetAuditItem::METHOD_QR);
        if (! isset(AssetAuditItem::VERIFICATION_METHODS[$method])) {
            $method = AssetAuditItem::METHOD_QR;
        }
        $status = (string) ($data['status'] ?? $data['result'] ?? AssetAuditItem::STATUS_VERIFIED);
        if (! isset(AssetAuditItem::STATUSES[$status])) {
            $this->fail('status', 'Verification result is invalid.');
        }
        $resolved = $this->resolveScannedAsset($tenantId, $rawCode);
        $asset = $resolved['asset'];
        $normalizedCode = $resolved['code'];
        $item = null;
        if ($asset !== null) {
            $item = AssetAuditItem::where('tenant_id', $tenantId)
                ->where('campaign_id', $campaign->id)
                ->where('asset_id', $asset->id)
                ->first();
        }
        if (! $item) {
            $item = AssetAuditItem::where('tenant_id', $tenantId)
                ->where('campaign_id', $campaign->id)
                ->where(function ($q) use ($rawCode, $normalizedCode) {
                    $q->where('scanned_code', $rawCode)
                        ->orWhere('asset_code', $normalizedCode);
                })
                ->first();
        }

        $createdExtra = false;
        if (! $item) {
            $createdExtra = true;
            $item = new AssetAuditItem([
                'tenant_id' => $tenantId,
                'campaign_id' => $campaign->id,
                'asset_id' => $asset?->id,
                'asset_code' => $asset?->asset_code ?? $normalizedCode,
                'asset_name' => $asset?->name_en ?? 'Extra Asset (Not in Audit List)',
                'category_id' => $asset?->category_id,
                'expected_location' => null,
                'expected_custodian' => null,
                'expected_condition' => null,
                'is_extra' => true,
                'verification_status' => AssetAuditItem::STATUS_PENDING,
                'adjustment_status' => 'none',
            ]);
        }
        $old = $createdExtra ? null : $this->itemSnapshot($item);
        if ($createdExtra || $item->is_extra) {
            // An extra finding is an asset present physically but not in the audit list/system.
            $item->verification_status = AssetAuditItem::STATUS_EXTRA;
            $item->is_extra = true;
        } else {
            $item->verification_status = $status;
        }
        $item->verification_method = $method;
        $item->scanned_code = $rawCode;
        $item->physical_location = array_key_exists('physical_location', $data)
            ? $this->assetCleanString($data['physical_location'])
            : ($item->physical_location ?? $item->expected_location);
        $item->physical_condition = array_key_exists('physical_condition', $data)
            ? $this->assetCleanString($data['physical_condition'])
            : $item->physical_condition;
        if (array_key_exists('remarks', $data)) {
            $item->remarks = $this->assetCleanString($data['remarks']);
        }
        if (array_key_exists('photos', $data)) {
            $item->photos = $this->normalizePhotos($data['photos']);
        }
        $item->physical_visit_at = $item->physical_visit_at ?? now();
        $item->physical_visit_by = $item->physical_visit_by ?? $actor->id;
        $item->verified_at = now();
        $item->verified_by = $actor->id;
        $item->discrepancy_flag = in_array($item->verification_status, [
            AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED,
            AssetAuditItem::STATUS_MISSING,
            AssetAuditItem::STATUS_EXTRA,
        ], true);

        DB::transaction(function () use ($tenantId, $campaign, $item, $old, $actor, $createdExtra) {
            $this->lockTenant($tenantId);
            $item->save();
            $this->refreshCampaignCounts($campaign);
            $this->assetLogAudit(
                $tenantId,
                $actor,
                $createdExtra ? 'asset_audit_extra_asset_found' : 'asset_audit_item_verified',
                'asset_audit_item',
                $item->id,
                $old,
                [
                    'campaign_id' => $campaign->id,
                    'audit_number' => $campaign->audit_number,
                    'asset_code' => $item->asset_code,
                    'verification_status' => $item->verification_status,
                    'verification_method' => $item->verification_method,
                    'scanned_code' => $item->scanned_code,
                    'is_extra' => (bool) $item->is_extra,
                    'discrepancy_flag' => (bool) $item->discrepancy_flag,
                ]
            );
        });

        $item->load(['asset.category:id,name_en,code', 'category:id,name_en,code', 'verifiedBy:id,name_en,username,email', 'physicalVisitBy:id,name_en,username,email']);

        return [
            'matched' => ! $createdExtra,
            'extra_item_created' => $createdExtra,
            'campaign_id' => $campaign->id,
            'audit_number' => $campaign->audit_number,
            'item' => $this->itemPayload($item),
            'campaign_summary' => $this->campaignPayload($campaign->fresh(), $this->countMap($tenantId, $campaign->id)),
        ];
    }

    public function updateResult(string $tenantId, string $campaignId, string $itemId, array $data, User $actor): array
    {
        $campaign = $this->findAssetAuditCampaign($tenantId, $campaignId);
        if (in_array($campaign->status, [AssetAuditCampaign::STATUS_CANCELLED, AssetAuditCampaign::STATUS_COMPLETED], true)) {
            $this->fail('status', 'Verification results cannot be changed for cancelled or completed audits.');
        }
        $item = $this->findAssetAuditItem($tenantId, $campaign->id, $itemId);
        $status = (string) ($data['status'] ?? $data['verification_status'] ?? '');
        if (! isset(AssetAuditItem::STATUSES[$status])) {
            $this->fail('status', 'Verification result is invalid.');
        }
        if ($status === AssetAuditItem::STATUS_EXTRA && ! $item->is_extra) {
            $this->fail('status', 'Extra status can only be applied to an extra asset finding.');
        }
        $method = (string) ($data['verification_method'] ?? $data['method'] ?? AssetAuditItem::METHOD_MANUAL);
        if (! isset(AssetAuditItem::VERIFICATION_METHODS[$method])) {
            $method = AssetAuditItem::METHOD_MANUAL;
        }
        $old = $this->itemSnapshot($item);
        if (array_key_exists('physical_location', $data)) {
            $item->physical_location = $this->assetCleanString($data['physical_location']);
        }
        if (array_key_exists('physical_condition', $data)) {
            $item->physical_condition = $this->assetCleanString($data['physical_condition']);
        }
        if (array_key_exists('remarks', $data)) {
            $item->remarks = $this->assetCleanString($data['remarks']);
        }
        if (array_key_exists('scanned_code', $data)) {
            $item->scanned_code = $this->assetCleanString($data['scanned_code']);
        }
        if (array_key_exists('photos', $data)) {
            $item->photos = $this->normalizePhotos($data['photos']);
        }
        $this->applyItemResult($item, $status, $actor, $method);

        DB::transaction(function () use ($tenantId, $campaign, $item, $old, $actor, $status) {
            $this->lockTenant($tenantId);
            $item->save();
            $this->refreshCampaignCounts($campaign);
            $this->assetLogAudit($tenantId, $actor, 'asset_audit_result_updated', 'asset_audit_item', $item->id, $old, [
                'campaign_id' => $campaign->id,
                'audit_number' => $campaign->audit_number,
                'asset_code' => $item->asset_code,
                'verification_status' => $status,
                'verification_method' => $item->verification_method,
                'discrepancy_flag' => (bool) $item->discrepancy_flag,
            ]);
        });

        $item->load(['asset.category:id,name_en,code', 'category:id,name_en,code', 'verifiedBy:id,name_en,username,email', 'physicalVisitBy:id,name_en,username,email']);

        return [
            'campaign_id' => $campaign->id,
            'audit_number' => $campaign->audit_number,
            'item' => $this->itemPayload($item),
            'campaign_summary' => $this->campaignPayload($campaign->fresh(), $this->countMap($tenantId, $campaign->id)),
        ];
    }

    public function discrepancyReport(string $tenantId, string $id): array
    {
        $campaign = $this->findAssetAuditCampaign($tenantId, $id);
        $counts = $this->countMap($tenantId, $campaign->id);
        $items = AssetAuditItem::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->where(function ($q) {
                $q->where('discrepancy_flag', true)
                    ->orWhereIn('verification_status', [
                        AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED,
                        AssetAuditItem::STATUS_MISSING,
                        AssetAuditItem::STATUS_EXTRA,
                    ]);
            })
            ->with([
                'asset:id,asset_code,name_en,status,category_id,location,purchase_date,purchase_price,current_book_value',
                'asset.category:id,name_en,code',
                'category:id,name_en,code',
                'verifiedBy:id,name_en,username,email',
            ])
            ->orderBy('verification_status')
            ->orderBy('asset_code')
            ->get()
            ->map(fn (AssetAuditItem $item) => $this->itemPayload($item))
            ->values()
            ->all();
        $summary = $this->verificationSummary($counts);
        $missing = array_values(array_filter($items, fn ($item) => $item['verification_status'] === AssetAuditItem::STATUS_MISSING));
        $damaged = array_values(array_filter($items, fn ($item) => $item['verification_status'] === AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED));
        $extra = array_values(array_filter($items, fn ($item) => $item['verification_status'] === AssetAuditItem::STATUS_EXTRA));
        $missingBookValue = round(array_sum(array_map(fn ($item) => (float) ($item['asset']['current_book_value'] ?? 0), $missing)), 2);
        $printHtml = $this->assetPrintHtml(
            'Asset Audit Discrepancy Report',
            $this->schoolCodeForTenant($tenantId),
            [
                'Audit Number' => $campaign->audit_number,
                'Audit Title' => $campaign->title,
                'Audit Year' => $campaign->audit_year,
                'Period' => $campaign->start_date?->toDateString().' to '.$campaign->end_date?->toDateString(),
                'Expected Assets' => $campaign->expected_asset_count,
                'Total Verified' => $summary['verified'],
                'Present But Damaged' => $summary['present_but_damaged'],
                'Missing' => $summary['missing'],
                'Extra (Not in System)' => $summary['extra'],
                'Pending' => $summary['pending'],
                'Total Discrepancies' => $summary['discrepancies'],
                'Missing Asset Book Value' => number_format($missingBookValue, 2),
            ],
            ['Asset Code', 'Asset Name', 'Category', 'Expected Location', 'Verification Status', 'Method', 'Physical Location', 'Condition', 'Remarks'],
            array_map(fn ($item) => [
                $item['asset_code'],
                $item['asset_name'],
                $item['category_name'],
                $item['expected_location'],
                $item['verification_status_label'],
                $item['verification_method_label'],
                $item['physical_location'],
                $item['physical_condition'],
                $item['remarks'],
            ], $items),
            [
                'Missing assets: '.count($missing).'; damaged assets: '.count($damaged).'; extra findings: '.count($extra).'.',
                'Use the adjustment process to review and apply corrective actions for discrepancies.',
            ]
        );

        return [
            'campaign_id' => $campaign->id,
            'audit_number' => $campaign->audit_number,
            'title' => $campaign->title,
            'status' => $campaign->status,
            'status_label' => AssetAuditCampaign::STATUSES[$campaign->status] ?? $campaign->status,
            'summary' => $summary + [
                'missing_asset_book_value' => $missingBookValue,
                'expected_asset_count' => (int) $campaign->expected_asset_count,
                'total_items' => (int) array_sum($counts),
            ],
            'missing_assets' => $missing,
            'damaged_assets' => $damaged,
            'extra_assets' => $extra,
            'discrepancies' => $items,
            'items' => $items,
            'print_html' => $printHtml,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function adjustments(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AssetAuditAdjustment::where('asset_audit_adjustments.tenant_id', $tenantId)
            ->with([
                'campaign:id,audit_number,title,audit_year,status',
                'item:id,campaign_id,asset_id,asset_code,asset_name,verification_status',
                'asset:id,asset_code,name_en,status,location,condition_at_purchase,current_book_value',
                'requestedBy:id,name_en,username,email',
                'reviewedBy:id,name_en,username,email',
                'appliedBy:id,name_en,username,email',
            ]);
        if (! empty($filters['campaign_id'])) {
            $query->where('asset_audit_adjustments.campaign_id', (string) $filters['campaign_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('asset_audit_adjustments.status', (string) $filters['status']);
        }
        if (! empty($filters['adjustment_type'])) {
            $query->where('asset_audit_adjustments.adjustment_type', (string) $filters['adjustment_type']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('asset_audit_adjustments.adjustment_number', 'ilike', "%{$search}%")
                    ->orWhere('asset_audit_adjustments.reason', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', fn ($aq) => $aq->where('asset_code', 'ilike', "%{$search}%")
                        ->orWhere('name_en', 'ilike', "%{$search}%"));
            });
        }

        return $query->orderByDesc('asset_audit_adjustments.created_at')
            ->paginate($perPage)
            ->through(fn (AssetAuditAdjustment $adjustment) => $this->adjustmentPayload($adjustment));
    }

    public function requestAdjustment(string $tenantId, string $campaignId, string $itemId, array $data, User $actor): array
    {
        $campaign = $this->findAssetAuditCampaign($tenantId, $campaignId);
        if ($campaign->status === AssetAuditCampaign::STATUS_CANCELLED) {
            $this->fail('status', 'Adjustments cannot be requested for a cancelled audit campaign.');
        }
        $item = $this->findAssetAuditItem($tenantId, $campaign->id, $itemId);
        $type = (string) ($data['adjustment_type'] ?? $data['type'] ?? '');
        if (! isset(AssetAuditAdjustment::TYPES[$type])) {
            $this->fail('adjustment_type', 'Adjustment type is invalid.');
        }
        $reason = $this->assetCleanString($data['reason'] ?? null);
        if ($reason === null) {
            $this->fail('reason', 'Adjustment reason is required.');
        }
        $pendingExists = AssetAuditAdjustment::where('tenant_id', $tenantId)
            ->where('audit_item_id', $item->id)
            ->where('status', AssetAuditAdjustment::STATUS_PENDING)
            ->exists();
        if ($pendingExists) {
            $this->fail('adjustment_type', 'This audit item already has a pending adjustment request.');
        }
        $proposed = is_array($data['proposed_values'] ?? null) ? $data['proposed_values'] : [];
        $asset = $item->asset_id ? Asset::where('tenant_id', $tenantId)->find($item->asset_id) : null;
        $proposed = $this->validateAdjustmentProposal($tenantId, $item, $type, $proposed);
        $previous = $this->previousAdjustmentValues($item, $asset, $type);

        $adjustment = DB::transaction(function () use ($tenantId, $campaign, $item, $asset, $type, $previous, $proposed, $reason, $actor) {
            $this->lockTenant($tenantId);
            $adjustment = AssetAuditAdjustment::create([
                'tenant_id' => $tenantId,
                'campaign_id' => $campaign->id,
                'audit_item_id' => $item->id,
                'asset_id' => $asset?->id ?? $item->asset_id,
                'adjustment_number' => $this->nextAuditAdjustmentNumber($tenantId),
                'adjustment_type' => $type,
                'previous_values' => $previous,
                'proposed_values' => $proposed,
                'reason' => $reason,
                'status' => AssetAuditAdjustment::STATUS_PENDING,
                'requested_by' => $actor->id,
                'requested_at' => now(),
            ]);
            $item->adjustment_status = 'pending';
            $item->save();
            $this->assetLogAudit($tenantId, $actor, 'asset_audit_adjustment_requested', 'asset_audit_adjustment', $adjustment->id, null, [
                'campaign_id' => $campaign->id,
                'audit_number' => $campaign->audit_number,
                'adjustment_number' => $adjustment->adjustment_number,
                'adjustment_type' => $type,
                'audit_item_id' => $item->id,
                'previous_values' => $previous,
                'proposed_values' => $proposed,
                'reason' => $reason,
            ]);

            return $adjustment;
        });

        $adjustment->load([
            'campaign:id,audit_number,title,audit_year,status',
            'item:id,campaign_id,asset_id,asset_code,asset_name,verification_status',
            'asset:id,asset_code,name_en,status,location,condition_at_purchase,current_book_value',
            'requestedBy:id,name_en,username,email',
            'reviewedBy:id,name_en,username,email',
            'appliedBy:id,name_en,username,email',
        ]);

        return [
            'adjustment' => $this->adjustmentPayload($adjustment),
            'item' => $this->itemPayload($item->fresh(['asset.category:id,name_en,code', 'category:id,name_en,code'])),
        ];
    }

    public function reviewAdjustment(string $tenantId, string $adjustmentId, array $data, User $actor): array
    {
        $adjustment = $this->findAssetAuditAdjustment($tenantId, $adjustmentId);
        if ($adjustment->status !== AssetAuditAdjustment::STATUS_PENDING) {
            $this->fail('status', 'Only pending adjustments can be reviewed.');
        }
        $decision = strtolower(trim((string) ($data['decision'] ?? '')));
        if (! in_array($decision, ['approve', 'reject'], true)) {
            $this->fail('decision', 'Decision must be approve or reject.');
        }
        $notes = $this->assetCleanString($data['review_notes'] ?? $data['notes'] ?? null);
        if ($decision === 'reject' && $notes === null) {
            $this->fail('review_notes', 'Review notes are required when rejecting an adjustment.');
        }
        $newStatus = $decision === 'approve' ? AssetAuditAdjustment::STATUS_APPROVED : AssetAuditAdjustment::STATUS_REJECTED;
        $old = $this->adjustmentSnapshot($adjustment);

        DB::transaction(function () use ($tenantId, $adjustment, $newStatus, $notes, $old, $actor) {
            $this->lockTenant($tenantId);
            $adjustment->update([
                'status' => $newStatus,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'review_notes' => $notes,
            ]);
            $item = AssetAuditItem::where('tenant_id', $tenantId)->find($adjustment->audit_item_id);
            if ($item) {
                $item->adjustment_status = $newStatus;
                $item->save();
            }
            $this->assetLogAudit($tenantId, $actor, 'asset_audit_adjustment_reviewed', 'asset_audit_adjustment', $adjustment->id, $old, [
                'campaign_id' => $adjustment->campaign_id,
                'adjustment_number' => $adjustment->adjustment_number,
                'status' => $newStatus,
                'review_notes' => $notes,
            ]);
        });

        $adjustment->load([
            'campaign:id,audit_number,title,audit_year,status',
            'item:id,campaign_id,asset_id,asset_code,asset_name,verification_status',
            'asset:id,asset_code,name_en,status,location,condition_at_purchase,current_book_value',
            'requestedBy:id,name_en,username,email',
            'reviewedBy:id,name_en,username,email',
            'appliedBy:id,name_en,username,email',
        ]);

        return $this->adjustmentPayload($adjustment, true);
    }

    public function applyAdjustment(string $tenantId, string $adjustmentId, array $data, User $actor): array
    {
        $adjustment = $this->findAssetAuditAdjustment($tenantId, $adjustmentId);
        if ($adjustment->status !== AssetAuditAdjustment::STATUS_APPROVED) {
            $this->fail('status', 'Only approved adjustments can be applied.');
        }
        $notes = $this->assetCleanString($data['application_notes'] ?? $data['notes'] ?? null);
        $old = $this->adjustmentSnapshot($adjustment);
        $affectedAssetPayload = null;

        DB::transaction(function () use ($tenantId, $adjustment, $notes, $old, $actor, &$affectedAssetPayload) {
            $this->lockTenant($tenantId);
            $item = $this->findAssetAuditItem($tenantId, $adjustment->campaign_id, $adjustment->audit_item_id);
            $asset = $adjustment->asset_id
                ? Asset::where('tenant_id', $tenantId)->whereKey($adjustment->asset_id)->lockForUpdate()->first()
                : null;
            if ($asset === null && $item->asset_id) {
                $asset = Asset::where('tenant_id', $tenantId)->whereKey($item->asset_id)->lockForUpdate()->first();
            }
            $proposed = is_array($adjustment->proposed_values) ? $adjustment->proposed_values : [];
            $type = $adjustment->adjustment_type;

            if ($type === AssetAuditAdjustment::TYPE_ADD_EXTRA_ASSET) {
                $name = $this->assetCleanString($proposed['name_en'] ?? null) ?? $item->asset_name ?? 'Extra Asset';
                $categoryId = (string) ($proposed['category_id'] ?? $item->category_id ?? '');
                if ($categoryId === '' || ! AssetCategory::where('tenant_id', $tenantId)->whereKey($categoryId)->exists()) {
                    $this->fail('proposed_values.category_id', 'A valid category is required to add the extra asset to the register.');
                }
                $purchaseDate = ! empty($proposed['purchase_date']) ? Carbon::parse((string) $proposed['purchase_date'])->toDateString() : now()->toDateString();
                $purchasePrice = round((float) ($proposed['purchase_price'] ?? 0), 2);
                if ($purchasePrice < 0) {
                    $this->fail('proposed_values.purchase_price', 'Purchase price cannot be negative.');
                }
                $dataForCreate = [
                    'category_id' => $categoryId,
                    'name_en' => $name,
                    'name_bn' => $this->assetCleanString($proposed['name_bn'] ?? null),
                    'purchase_date' => $purchaseDate,
                    'purchase_price' => $purchasePrice,
                    'status' => isset(Asset::STATUSES[(string) ($proposed['status'] ?? '')]) ? (string) $proposed['status'] : Asset::STATUS_ACTIVE,
                    'location' => $this->assetCleanString($proposed['location'] ?? $item->physical_location),
                    'condition_at_purchase' => isset(Asset::CONDITIONS[(string) ($proposed['condition_at_purchase'] ?? '')])
                        ? (string) $proposed['condition_at_purchase']
                        : Asset::CONDITION_NEW,
                    'serial_number' => $this->assetCleanString($proposed['serial_number'] ?? null),
                    'model_number' => $this->assetCleanString($proposed['model_number'] ?? null),
                    'description' => $this->assetCleanString($proposed['description'] ?? null),
                    'notes' => 'Added to register through physical audit adjustment '.$adjustment->adjustment_number,
                ];
                $created = app(AssetRegisterService::class)->create($tenantId, $dataForCreate, $actor);
                $createdAsset = Asset::where('tenant_id', $tenantId)->find($created['id'] ?? null);
                if (! $createdAsset) {
                    $this->fail('proposed_values', 'Unable to create the extra asset in the register.');
                }
                $affectedAssetPayload = $created;
                $adjustment->asset_id = $createdAsset->id;
                $item->asset_id = $createdAsset->id;
                $item->asset_code = $createdAsset->asset_code;
                $item->asset_name = $createdAsset->name_en;
                $item->category_id = $createdAsset->category_id;
            } elseif ($type !== AssetAuditAdjustment::TYPE_NO_ACTION) {
                if (! $asset) {
                    $this->fail('asset', 'The linked asset for this adjustment could not be found.');
                }
                $updates = ['updated_by' => $actor->id];
                if ($type === AssetAuditAdjustment::TYPE_MARK_MISSING) {
                    $updates['status'] = Asset::STATUS_LOST_STOLEN;
                } elseif ($type === AssetAuditAdjustment::TYPE_WRITE_OFF) {
                    $updates['status'] = Asset::STATUS_DISPOSED;
                    $updates['disposal_date'] = now()->toDateString();
                    $updates['disposal_method'] = 'audit_write_off';
                    $updates['disposal_reference'] = $adjustment->adjustment_number;
                    $updates['disposed_at'] = now();
                } elseif ($type === AssetAuditAdjustment::TYPE_LOCATION_CORRECTION) {
                    $location = $this->assetCleanString($proposed['location'] ?? null)
                        ?? $this->assetCleanString($item->physical_location);
                    if ($location === null) {
                        $this->fail('proposed_values.location', 'Corrected location is required.');
                    }
                    $updates['location'] = $location;
                } elseif ($type === AssetAuditAdjustment::TYPE_STATUS_CORRECTION) {
                    $status = (string) ($proposed['status'] ?? '');
                    if (! isset(Asset::STATUSES[$status])) {
                        $this->fail('proposed_values.status', 'Corrected asset status is invalid.');
                    }
                    if ($status === Asset::STATUS_DISPOSED) {
                        $updates['disposal_date'] = $updates['disposal_date'] ?? now()->toDateString();
                        $updates['disposal_method'] = $updates['disposal_method'] ?? 'audit_adjustment';
                        $updates['disposal_reference'] = $updates['disposal_reference'] ?? $adjustment->adjustment_number;
                        $updates['disposed_at'] = $updates['disposed_at'] ?? now();
                    }
                    $updates['status'] = $status;
                } elseif ($type === AssetAuditAdjustment::TYPE_CONDITION_UPDATE) {
                    $condition = (string) ($proposed['condition'] ?? $proposed['condition_at_purchase'] ?? '');
                    if (! isset(Asset::CONDITIONS[$condition])) {
                        $this->fail('proposed_values.condition', 'Corrected asset condition is invalid.');
                    }
                    $updates['condition_at_purchase'] = $condition;
                }
                $asset->fill($updates);
                $asset->save();
                $affectedAssetPayload = [
                    'id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'name_en' => $asset->name_en,
                    'status' => $asset->status,
                    'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                    'location' => $asset->location,
                    'condition_at_purchase' => $asset->condition_at_purchase,
                    'current_book_value' => (float) $asset->current_book_value,
                ];
            }

            $adjustment->update([
                'status' => AssetAuditAdjustment::STATUS_APPLIED,
                'applied_by' => $actor->id,
                'applied_at' => now(),
                'application_notes' => $notes,
            ]);
            $item->adjustment_status = 'applied';
            if ($type === AssetAuditAdjustment::TYPE_LOCATION_CORRECTION && $asset) {
                $item->expected_location = $asset->location;
            } elseif ($type === AssetAuditAdjustment::TYPE_CONDITION_UPDATE && $asset) {
                $item->expected_condition = $asset->condition_at_purchase;
            }
            $item->save();
            $this->assetLogAudit($tenantId, $actor, 'asset_audit_adjustment_applied', 'asset_audit_adjustment', $adjustment->id, $old, [
                'campaign_id' => $adjustment->campaign_id,
                'adjustment_number' => $adjustment->adjustment_number,
                'adjustment_type' => $type,
                'status' => AssetAuditAdjustment::STATUS_APPLIED,
                'asset_id' => $adjustment->asset_id,
                'application_notes' => $notes,
                'affected_asset' => $affectedAssetPayload,
            ]);
        });

        $adjustment->load([
            'campaign:id,audit_number,title,audit_year,status',
            'item:id,campaign_id,asset_id,asset_code,asset_name,verification_status,adjustment_status',
            'asset:id,asset_code,name_en,status,location,condition_at_purchase,current_book_value',
            'requestedBy:id,name_en,username,email',
            'reviewedBy:id,name_en,username,email',
            'appliedBy:id,name_en,username,email',
        ]);

        return [
            'adjustment' => $this->adjustmentPayload($adjustment),
            'affected_asset' => $affectedAssetPayload,
            'item' => $this->itemPayload($adjustment->item->fresh(['asset.category:id,name_en,code', 'category:id,name_en,code'])),
        ];
    }

    public function generateCertificate(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findAssetAuditCampaign($tenantId, $id);
        if ($campaign->status === AssetAuditCampaign::STATUS_CANCELLED) {
            $this->fail('status', 'Audit certificate cannot be generated for a cancelled campaign.');
        }
        if ($campaign->asset_list_generated_at === null) {
            $this->fail('asset_list', 'Generate the audit asset list before issuing the audit certificate.');
        }
        $counts = $this->countMap($tenantId, $campaign->id);
        $summary = $this->verificationSummary($counts);
        $pendingAdjustments = (int) AssetAuditAdjustment::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', [AssetAuditAdjustment::STATUS_PENDING, AssetAuditAdjustment::STATUS_APPROVED])
            ->count();
        $issuedDate = ! empty($data['certificate_issued_date'])
            ? Carbon::parse((string) $data['certificate_issued_date'])->toDateString()
            : now()->toDateString();
        $filePath = array_key_exists('certificate_file_path', $data)
            ? $this->assetCleanString($data['certificate_file_path'])
            : $campaign->certificate_file_path;
        $certificateNumber = $campaign->certificate_number ?: $this->nextAuditCertificateNumber($tenantId);
        $certificateSummary = [
            'audit_number' => $campaign->audit_number,
            'title' => $campaign->title,
            'audit_year' => (int) $campaign->audit_year,
            'start_date' => $campaign->start_date?->toDateString(),
            'end_date' => $campaign->end_date?->toDateString(),
            'expected_asset_count' => (int) $campaign->expected_asset_count,
            'total_items' => (int) array_sum($counts),
            'verified' => $summary['verified'],
            'present_but_damaged' => $summary['present_but_damaged'],
            'missing' => $summary['missing'],
            'extra' => $summary['extra'],
            'pending' => $summary['pending'],
            'discrepancies' => $summary['discrepancies'],
            'verification_percent' => $summary['verification_percent'],
            'pending_adjustments' => $pendingAdjustments,
            'certificate_number' => $certificateNumber,
            'certificate_issued_date' => $issuedDate,
            'issued_by' => $this->assetUserName($actor),
            'generated_at' => now()->toIso8601String(),
        ];
        $printHtml = $this->assetPrintHtml(
            'Physical Asset Audit Certificate',
            $this->schoolCodeForTenant($tenantId),
            [
                'Certificate Number' => $certificateNumber,
                'Audit Number' => $campaign->audit_number,
                'Audit Title' => $campaign->title,
                'Audit Year' => $campaign->audit_year,
                'Audit Period' => $campaign->start_date?->toDateString().' to '.$campaign->end_date?->toDateString(),
                'Issue Date' => $issuedDate,
                'Expected Assets' => (int) $campaign->expected_asset_count,
                'Verified (Present & Good)' => $summary['verified'],
                'Present But Damaged' => $summary['present_but_damaged'],
                'Missing' => $summary['missing'],
                'Extra (Not in System)' => $summary['extra'],
                'Pending Verification' => $summary['pending'],
                'Total Discrepancies' => $summary['discrepancies'],
                'Verification %' => $summary['verification_percent'],
                'Pending Adjustments' => $pendingAdjustments,
                'Issued By' => $this->assetUserName($actor),
            ],
            [],
            [],
            [
                'This certificate confirms that the annual physical asset audit for the period above has been conducted.',
                'Verification summary: '.$summary['verified'].' verified, '.$summary['present_but_damaged'].' present but damaged, '.$summary['missing'].' missing, '.$summary['extra'].' extra, '.$summary['pending'].' pending.',
                'Discrepancy findings and approved adjustments are documented in the audit discrepancy report.',
            ]
        );
        $old = $campaign->only(['certificate_number', 'certificate_issued_date', 'certificate_generated_at', 'certificate_summary', 'certificate_file_path', 'status', 'completed_at', 'completed_by']);

        DB::transaction(function () use ($tenantId, $campaign, $certificateNumber, $issuedDate, $filePath, $certificateSummary, $counts, $actor, $old) {
            $this->lockTenant($tenantId);
            $campaign->certificate_number = $certificateNumber;
            $campaign->certificate_issued_date = $issuedDate;
            $campaign->certificate_generated_at = now();
            $campaign->certificate_summary = $certificateSummary;
            $campaign->certificate_file_path = $filePath;
            $campaign->status = AssetAuditCampaign::STATUS_COMPLETED;
            $campaign->completed_at = $campaign->completed_at ?? now();
            $campaign->completed_by = $campaign->completed_by ?? $actor->id;
            $campaign->updated_by = $actor->id;
            $campaign->save();
            $this->applyCountMap($campaign, $counts);
            $this->assetLogAudit($tenantId, $actor, 'asset_audit_certificate_generated', 'asset_audit_campaign', $campaign->id, $old, [
                'audit_number' => $campaign->audit_number,
                'certificate_number' => $certificateNumber,
                'certificate_issued_date' => $issuedDate,
                'certificate_summary' => $certificateSummary,
                'status' => AssetAuditCampaign::STATUS_COMPLETED,
            ]);
        });

        return [
            'campaign_id' => $campaign->id,
            'audit_number' => $campaign->audit_number,
            'title' => $campaign->title,
            'certificate_number' => $campaign->certificate_number,
            'certificate_issued_date' => $campaign->certificate_issued_date?->toDateString(),
            'certificate_generated_at' => $campaign->certificate_generated_at?->toIso8601String(),
            'certificate_file_path' => $campaign->certificate_file_path,
            'certificate_summary' => $campaign->certificate_summary,
            'status' => $campaign->status,
            'status_label' => AssetAuditCampaign::STATUSES[$campaign->status] ?? $campaign->status,
            'print_html' => $printHtml,
        ];
    }

    protected function normalizeScopeFilters(mixed $scope, string $tenantId): array
    {
        if (! is_array($scope)) {
            return [];
        }
        $normalized = [];
        if (! empty($scope['category_id'])) {
            $categoryId = (string) $scope['category_id'];
            if (! Str::isUuid($categoryId) || ! AssetCategory::where('tenant_id', $tenantId)->whereKey($categoryId)->exists()) {
                $this->fail('scope_filters.category_id', 'Selected scope category was not found.');
            }
            $normalized['category_id'] = $categoryId;
        }
        if (! empty($scope['department_id'])) {
            $departmentId = (string) $scope['department_id'];
            if (! Str::isUuid($departmentId)) {
                $this->fail('scope_filters.department_id', 'Selected scope department is invalid.');
            }
            $normalized['department_id'] = $departmentId;
        }
        if (! empty($scope['location'])) {
            $normalized['location'] = trim((string) $scope['location']);
        }
        if (! empty($scope['status'])) {
            $status = (string) $scope['status'];
            if (! isset(Asset::STATUSES[$status])) {
                $this->fail('scope_filters.status', 'Selected scope asset status is invalid.');
            }
            $normalized['status'] = $status;
        }
        if (! empty($scope['condition'])) {
            $condition = (string) $scope['condition'];
            if (! isset(Asset::CONDITIONS[$condition])) {
                $this->fail('scope_filters.condition', 'Selected scope asset condition is invalid.');
            }
            $normalized['condition'] = $condition;
        }
        if (! empty($scope['purchase_date_from'])) {
            $normalized['purchase_date_from'] = Carbon::parse((string) $scope['purchase_date_from'])->toDateString();
        }
        if (! empty($scope['purchase_date_to'])) {
            $normalized['purchase_date_to'] = Carbon::parse((string) $scope['purchase_date_to'])->toDateString();
        }

        return $normalized;
    }

    protected function itemSeedFromAsset(string $tenantId, AssetAuditCampaign $campaign, Asset $asset): array
    {
        $allocation = $asset->relationLoaded('currentAllocation') ? $asset->currentAllocation : null;
        $custodian = null;
        if ($allocation) {
            $custodian = $this->assetCleanString($allocation->person_name)
                ?? $this->assetCleanString($allocation->recipient_name)
                ?? $this->assetCleanString($allocation->location_name);
        }

        return [
            'tenant_id' => $tenantId,
            'campaign_id' => $campaign->id,
            'asset_id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'asset_name' => $asset->name_en,
            'category_id' => $asset->category_id,
            'expected_location' => $asset->location ?? ($allocation?->location_name),
            'expected_custodian' => $custodian,
            'expected_condition' => $asset->condition_at_purchase,
            'is_extra' => false,
            'verification_status' => AssetAuditItem::STATUS_PENDING,
            'discrepancy_flag' => false,
            'adjustment_status' => 'none',
        ];
    }

    protected function resolveScannedAsset(string $tenantId, string $rawCode): array
    {
        $code = trim($rawCode);
        $parsedCode = $code;
        $parsedId = null;
        if (Str::startsWith($code, 'ASSET|')) {
            $parts = explode('|', $code);
            $parsedCode = trim((string) ($parts[1] ?? $code));
            $parsedId = trim((string) ($parts[2] ?? ''));
        }
        $asset = Asset::where('tenant_id', $tenantId)
            ->where(function ($q) use ($rawCode, $code, $parsedCode, $parsedId) {
                $q->where('asset_code', $parsedCode)
                    ->orWhere('asset_code', $code)
                    ->orWhere('barcode_value', $rawCode)
                    ->orWhere('barcode_value', $code)
                    ->orWhere('barcode_value', $parsedCode)
                    ->orWhere('qr_code_value', $rawCode)
                    ->orWhere('qr_code_value', $code);
                if ($parsedId !== null && Str::isUuid($parsedId)) {
                    $q->orWhere('id', $parsedId);
                }
            })
            ->first();

        return [
            'asset' => $asset,
            'code' => $asset?->asset_code ?? $parsedCode,
        ];
    }

    protected function applyItemResult(AssetAuditItem $item, string $status, User $actor, string $method): void
    {
        $item->verification_status = $status;
        $item->verification_method = $method;
        $item->verified_at = now();
        $item->verified_by = $actor->id;
        $item->discrepancy_flag = in_array($status, [
            AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED,
            AssetAuditItem::STATUS_MISSING,
            AssetAuditItem::STATUS_EXTRA,
        ], true);
        if ($status === AssetAuditItem::STATUS_EXTRA) {
            $item->is_extra = true;
        }
    }

    protected function validateAdjustmentProposal(string $tenantId, AssetAuditItem $item, string $type, array $proposed): array
    {
        if ($type === AssetAuditAdjustment::TYPE_ADD_EXTRA_ASSET) {
            if (! $item->is_extra && $item->asset_id !== null) {
                $this->fail('adjustment_type', 'Add extra asset adjustment is only valid for extra asset findings.');
            }
            $categoryId = (string) ($proposed['category_id'] ?? $item->category_id ?? '');
            if ($categoryId !== '' && (! Str::isUuid($categoryId) || ! AssetCategory::where('tenant_id', $tenantId)->whereKey($categoryId)->exists())) {
                $this->fail('proposed_values.category_id', 'Selected category for the extra asset was not found.');
            }
            if (! empty($proposed['status']) && ! isset(Asset::STATUSES[(string) $proposed['status']])) {
                $this->fail('proposed_values.status', 'Proposed asset status is invalid.');
            }
            if (! empty($proposed['condition_at_purchase']) && ! isset(Asset::CONDITIONS[(string) $proposed['condition_at_purchase']])) {
                $this->fail('proposed_values.condition_at_purchase', 'Proposed asset condition is invalid.');
            }

            return $proposed;
        }
        if ($type === AssetAuditAdjustment::TYPE_NO_ACTION) {
            return [];
        }
        if ($item->asset_id === null) {
            $this->fail('adjustment_type', 'This finding is not linked to an asset in the register.');
        }
        if ($type === AssetAuditAdjustment::TYPE_LOCATION_CORRECTION) {
            if (empty($proposed['location']) && empty($item->physical_location)) {
                $this->fail('proposed_values.location', 'Corrected location is required.');
            }
        }
        if ($type === AssetAuditAdjustment::TYPE_STATUS_CORRECTION) {
            $status = (string) ($proposed['status'] ?? '');
            if (! isset(Asset::STATUSES[$status])) {
                $this->fail('proposed_values.status', 'Corrected asset status is required and must be valid.');
            }
        }
        if ($type === AssetAuditAdjustment::TYPE_CONDITION_UPDATE) {
            $condition = (string) ($proposed['condition'] ?? $proposed['condition_at_purchase'] ?? '');
            if (! isset(Asset::CONDITIONS[$condition])) {
                $this->fail('proposed_values.condition', 'Corrected asset condition is required and must be valid.');
            }
            $proposed['condition'] = $condition;
        }

        return $proposed;
    }

    protected function previousAdjustmentValues(AssetAuditItem $item, ?Asset $asset, string $type): array
    {
        $base = [
            'verification_status' => $item->verification_status,
            'physical_location' => $item->physical_location,
            'physical_condition' => $item->physical_condition,
        ];
        if ($type === AssetAuditAdjustment::TYPE_NO_ACTION || $type === AssetAuditAdjustment::TYPE_ADD_EXTRA_ASSET) {
            return $base;
        }
        if (! $asset) {
            return $base;
        }
        $base['asset_status'] = $asset->status;
        $base['location'] = $asset->location;
        $base['condition_at_purchase'] = $asset->condition_at_purchase;
        $base['current_book_value'] = (float) $asset->current_book_value;

        return $base;
    }

    protected function normalizePhotos(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $photos = [];
        foreach (array_values($value) as $item) {
            if (count($photos) >= 20) {
                break;
            }
            if (is_string($item) || is_numeric($item)) {
                $clean = $this->assetCleanString($item);
                if ($clean !== null) {
                    $photos[] = $clean;
                }
            } elseif (is_array($item)) {
                $clean = array_filter([
                    'path' => $this->assetCleanString($item['path'] ?? $item['file_path'] ?? $item['url'] ?? null),
                    'caption' => $this->assetCleanString($item['caption'] ?? $item['label'] ?? null),
                ], fn ($v) => $v !== null);
                if ($clean !== []) {
                    $photos[] = $clean;
                }
            }
        }

        return $photos === [] ? null : $photos;
    }

    protected function countMap(string $tenantId, string $campaignId): array
    {
        $rows = AssetAuditItem::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaignId)
            ->selectRaw('verification_status, COUNT(*) as total')
            ->groupBy('verification_status')
            ->pluck('total', 'verification_status');

        $counts = [];
        foreach (array_keys(AssetAuditItem::STATUSES) as $status) {
            $counts[$status] = (int) ($rows[$status] ?? 0);
        }

        return $counts;
    }

    protected function verificationSummary(array $counts): array
    {
        $verified = (int) ($counts[AssetAuditItem::STATUS_VERIFIED] ?? 0);
        $damaged = (int) ($counts[AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED] ?? 0);
        $missing = (int) ($counts[AssetAuditItem::STATUS_MISSING] ?? 0);
        $extra = (int) ($counts[AssetAuditItem::STATUS_EXTRA] ?? 0);
        $pending = (int) ($counts[AssetAuditItem::STATUS_PENDING] ?? 0);
        $total = array_sum($counts);
        $verifiedTotal = $verified + $damaged;

        return [
            'total_items' => (int) $total,
            'verified' => $verified,
            'present_but_damaged' => $damaged,
            'missing' => $missing,
            'extra' => $extra,
            'pending' => $pending,
            'verified_total' => $verifiedTotal,
            'discrepancies' => $damaged + $missing + $extra,
            'verification_percent' => $total > 0 ? round(($verifiedTotal / $total) * 100, 2) : 0.0,
            'status_counts' => $counts,
        ];
    }

    protected function applyCountMap(AssetAuditCampaign $campaign, array $counts): void
    {
        $campaign->verified_count = (int) ($counts[AssetAuditItem::STATUS_VERIFIED] ?? 0);
        $campaign->present_but_damaged_count = (int) ($counts[AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED] ?? 0);
        $campaign->missing_count = (int) ($counts[AssetAuditItem::STATUS_MISSING] ?? 0);
        $campaign->extra_count = (int) ($counts[AssetAuditItem::STATUS_EXTRA] ?? 0);
        $campaign->pending_count = (int) ($counts[AssetAuditItem::STATUS_PENDING] ?? 0);
        $campaign->save();
    }

    protected function refreshCampaignCounts(AssetAuditCampaign $campaign): void
    {
        $counts = $this->countMap($campaign->tenant_id, $campaign->id);
        $campaign->verified_count = (int) ($counts[AssetAuditItem::STATUS_VERIFIED] ?? 0);
        $campaign->present_but_damaged_count = (int) ($counts[AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED] ?? 0);
        $campaign->missing_count = (int) ($counts[AssetAuditItem::STATUS_MISSING] ?? 0);
        $campaign->extra_count = (int) ($counts[AssetAuditItem::STATUS_EXTRA] ?? 0);
        $campaign->pending_count = (int) ($counts[AssetAuditItem::STATUS_PENDING] ?? 0);
        $campaign->save();
    }

    protected function campaignPayload(AssetAuditCampaign $campaign, ?array $counts = null): array
    {
        $counts = $counts ?? [
            AssetAuditItem::STATUS_VERIFIED => (int) $campaign->verified_count,
            AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED => (int) $campaign->present_but_damaged_count,
            AssetAuditItem::STATUS_MISSING => (int) $campaign->missing_count,
            AssetAuditItem::STATUS_EXTRA => (int) $campaign->extra_count,
            AssetAuditItem::STATUS_PENDING => (int) $campaign->pending_count,
        ];
        $summary = $this->verificationSummary($counts);
        $certificateSummary = $campaign->certificate_summary;
        if (is_string($certificateSummary)) {
            $decoded = json_decode($certificateSummary, true);
            $certificateSummary = is_array($decoded) ? $decoded : null;
        }

        return [
            'id' => $campaign->id,
            'audit_number' => $campaign->audit_number,
            'title' => $campaign->title,
            'audit_year' => (int) $campaign->audit_year,
            'start_date' => $campaign->start_date?->toDateString(),
            'end_date' => $campaign->end_date?->toDateString(),
            'scope_filters' => $campaign->scope_filters,
            'instructions' => $campaign->instructions,
            'status' => $campaign->status,
            'status_label' => AssetAuditCampaign::STATUSES[$campaign->status] ?? $campaign->status,
            'asset_list_generated' => $campaign->asset_list_generated_at !== null,
            'asset_list_generated_at' => $campaign->asset_list_generated_at?->toIso8601String(),
            'expected_asset_count' => (int) $campaign->expected_asset_count,
            'verified_count' => $summary['verified'],
            'present_but_damaged_count' => $summary['present_but_damaged'],
            'missing_count' => $summary['missing'],
            'extra_count' => $summary['extra'],
            'pending_count' => $summary['pending'],
            'total_items' => $summary['total_items'],
            'discrepancies' => $summary['discrepancies'],
            'verification_percent' => $summary['verification_percent'],
            'started_at' => $campaign->started_at?->toIso8601String(),
            'started_by' => $campaign->started_by,
            'completed_at' => $campaign->completed_at?->toIso8601String(),
            'completed_by' => $campaign->completed_by,
            'certificate_number' => $campaign->certificate_number,
            'certificate_issued_date' => $campaign->certificate_issued_date?->toDateString(),
            'certificate_generated' => $campaign->certificate_generated_at !== null,
            'certificate_generated_at' => $campaign->certificate_generated_at?->toIso8601String(),
            'certificate_summary' => $certificateSummary,
            'certificate_file_path' => $campaign->certificate_file_path,
            'created_at' => $campaign->created_at?->toIso8601String(),
            'updated_at' => $campaign->updated_at?->toIso8601String(),
        ];
    }

    protected function itemPayload(AssetAuditItem $item): array
    {
        $asset = $item->relationLoaded('asset') ? $item->asset : null;
        $category = $item->relationLoaded('category') ? $item->category : ($asset && $asset->relationLoaded('category') ? $asset->category : null);
        $verifiedBy = $item->relationLoaded('verifiedBy') ? $item->verifiedBy : null;
        $physicalVisitBy = $item->relationLoaded('physicalVisitBy') ? $item->physicalVisitBy : null;

        return [
            'id' => $item->id,
            'campaign_id' => $item->campaign_id,
            'asset_id' => $item->asset_id,
            'asset_code' => $item->asset_code ?? $asset?->asset_code,
            'asset_name' => $item->asset_name ?? $asset?->name_en,
            'category_id' => $item->category_id ?? $asset?->category_id,
            'category_name' => $category?->name_en,
            'category_code' => $category?->code,
            'expected_location' => $item->expected_location,
            'expected_custodian' => $item->expected_custodian,
            'expected_condition' => $item->expected_condition,
            'is_extra' => (bool) $item->is_extra,
            'verification_status' => $item->verification_status,
            'verification_status_label' => AssetAuditItem::STATUSES[$item->verification_status] ?? $item->verification_status,
            'verification_method' => $item->verification_method,
            'verification_method_label' => $item->verification_method
                ? (AssetAuditItem::VERIFICATION_METHODS[$item->verification_method] ?? $item->verification_method)
                : null,
            'scanned_code' => $item->scanned_code,
            'physical_location' => $item->physical_location,
            'physical_condition' => $item->physical_condition,
            'physical_visit_at' => $item->physical_visit_at?->toIso8601String(),
            'physical_visit_by' => $item->physical_visit_by,
            'physical_visit_by_name' => $physicalVisitBy ? $this->assetUserName($physicalVisitBy) : null,
            'verified_at' => $item->verified_at?->toIso8601String(),
            'verified_by' => $item->verified_by,
            'verified_by_name' => $verifiedBy ? $this->assetUserName($verifiedBy) : null,
            'discrepancy_flag' => (bool) $item->discrepancy_flag,
            'adjustment_status' => $item->adjustment_status,
            'remarks' => $item->remarks,
            'photos' => $item->photos ?? [],
            'asset' => $asset ? [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'name_en' => $asset->name_en,
                'status' => $asset->status,
                'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                'location' => $asset->location,
                'purchase_date' => $asset->purchase_date?->toDateString(),
                'purchase_price' => (float) $asset->purchase_price,
                'current_book_value' => (float) $asset->current_book_value,
            ] : null,
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    protected function itemSnapshot(AssetAuditItem $item): array
    {
        return $item->only([
            'verification_status', 'verification_method', 'scanned_code', 'physical_location',
            'physical_condition', 'physical_visit_at', 'verified_at', 'discrepancy_flag',
            'adjustment_status', 'remarks', 'photos',
        ]);
    }

    protected function adjustmentPayload(AssetAuditAdjustment $adjustment, bool $detail = false): array
    {
        $campaign = $adjustment->relationLoaded('campaign') ? $adjustment->campaign : null;
        $item = $adjustment->relationLoaded('item') ? $adjustment->item : null;
        $asset = $adjustment->relationLoaded('asset') ? $adjustment->asset : null;
        $requestedBy = $adjustment->relationLoaded('requestedBy') ? $adjustment->requestedBy : null;
        $reviewedBy = $adjustment->relationLoaded('reviewedBy') ? $adjustment->reviewedBy : null;
        $appliedBy = $adjustment->relationLoaded('appliedBy') ? $adjustment->appliedBy : null;

        $payload = [
            'id' => $adjustment->id,
            'campaign_id' => $adjustment->campaign_id,
            'audit_number' => $campaign?->audit_number,
            'campaign_title' => $campaign?->title,
            'audit_item_id' => $adjustment->audit_item_id,
            'asset_id' => $adjustment->asset_id,
            'adjustment_number' => $adjustment->adjustment_number,
            'adjustment_type' => $adjustment->adjustment_type,
            'adjustment_type_label' => AssetAuditAdjustment::TYPES[$adjustment->adjustment_type] ?? $adjustment->adjustment_type,
            'previous_values' => $adjustment->previous_values ?? [],
            'proposed_values' => $adjustment->proposed_values ?? [],
            'reason' => $adjustment->reason,
            'status' => $adjustment->status,
            'status_label' => AssetAuditAdjustment::STATUSES[$adjustment->status] ?? $adjustment->status,
            'requested_by' => $adjustment->requested_by,
            'requested_by_name' => $requestedBy ? $this->assetUserName($requestedBy) : null,
            'requested_at' => $adjustment->requested_at?->toIso8601String(),
            'reviewed_by' => $adjustment->reviewed_by,
            'reviewed_by_name' => $reviewedBy ? $this->assetUserName($reviewedBy) : null,
            'reviewed_at' => $adjustment->reviewed_at?->toIso8601String(),
            'review_notes' => $adjustment->review_notes,
            'applied_by' => $adjustment->applied_by,
            'applied_by_name' => $appliedBy ? $this->assetUserName($appliedBy) : null,
            'applied_at' => $adjustment->applied_at?->toIso8601String(),
            'application_notes' => $adjustment->application_notes,
            'created_at' => $adjustment->created_at?->toIso8601String(),
            'updated_at' => $adjustment->updated_at?->toIso8601String(),
        ];
        if ($detail) {
            $payload['item'] = $item ? [
                'id' => $item->id,
                'asset_id' => $item->asset_id,
                'asset_code' => $item->asset_code,
                'asset_name' => $item->asset_name,
                'verification_status' => $item->verification_status,
                'verification_status_label' => AssetAuditItem::STATUSES[$item->verification_status] ?? $item->verification_status,
            ] : null;
            $payload['asset'] = $asset ? [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'name_en' => $asset->name_en,
                'status' => $asset->status,
                'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                'location' => $asset->location,
                'condition_at_purchase' => $asset->condition_at_purchase,
                'current_book_value' => (float) $asset->current_book_value,
            ] : null;
            $payload['adjustment_history'] = AssetAuditAdjustment::where('tenant_id', $adjustment->tenant_id)
                ->where('audit_item_id', $adjustment->audit_item_id)
                ->with(['requestedBy:id,name_en,username,email', 'reviewedBy:id,name_en,username,email', 'appliedBy:id,name_en,username,email'])
                ->orderBy('created_at')
                ->get()
                ->map(fn (AssetAuditAdjustment $row) => [
                    'id' => $row->id,
                    'adjustment_number' => $row->adjustment_number,
                    'adjustment_type' => $row->adjustment_type,
                    'adjustment_type_label' => AssetAuditAdjustment::TYPES[$row->adjustment_type] ?? $row->adjustment_type,
                    'status' => $row->status,
                    'status_label' => AssetAuditAdjustment::STATUSES[$row->status] ?? $row->status,
                    'reason' => $row->reason,
                    'requested_by_name' => $row->requestedBy ? $this->assetUserName($row->requestedBy) : null,
                    'requested_at' => $row->requested_at?->toIso8601String(),
                    'reviewed_by_name' => $row->reviewedBy ? $this->assetUserName($row->reviewedBy) : null,
                    'reviewed_at' => $row->reviewed_at?->toIso8601String(),
                    'review_notes' => $row->review_notes,
                    'applied_by_name' => $row->appliedBy ? $this->assetUserName($row->appliedBy) : null,
                    'applied_at' => $row->applied_at?->toIso8601String(),
                    'application_notes' => $row->application_notes,
                ])->values()->all();
        } else {
            $payload['item'] = $item ? [
                'id' => $item->id,
                'asset_code' => $item->asset_code,
                'asset_name' => $item->asset_name,
                'verification_status' => $item->verification_status,
            ] : null;
            $payload['asset'] = $asset ? [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'name_en' => $asset->name_en,
                'status' => $asset->status,
            ] : null;
        }

        return $payload;
    }

    protected function adjustmentSnapshot(AssetAuditAdjustment $adjustment): array
    {
        return $adjustment->only([
            'status', 'reviewed_by', 'reviewed_at', 'review_notes',
            'applied_by', 'applied_at', 'application_notes', 'asset_id',
        ]);
    }
}
