<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetAllocation;
use App\Models\AssetAuditCampaign;
use App\Models\AssetAuditItem;
use App\Models\AssetDepreciationEntry;
use App\Models\AssetDisposal;
use App\Models\AssetMaintenanceCostRecord;
use App\Models\AssetMaintenanceRequest;
use App\Models\AssetMaintenanceSchedule;
use App\Models\AssetWarranty;
use App\Services\Asset\Concerns\AssetHelpers;
use Carbon\Carbon;

class AssetAnalyticsService
{
    use AssetHelpers;

    public function overview(string $tenantId): array
    {
        $today = Carbon::today();
        $monthStart = $today->copy()->startOfMonth()->toDateString();
        $monthEnd = $today->copy()->endOfMonth()->toDateString();
        $warrantyEnd = $today->copy()->addDays(30)->toDateString();
        $activeQuery = Asset::where('tenant_id', $tenantId)
            ->whereNotIn('status', [Asset::STATUS_DISPOSED]);

        $totalActiveCount = (int) (clone $activeQuery)->count();
        $totalActiveValue = round((float) (clone $activeQuery)->sum('current_book_value'), 2);
        $underRepair = (int) Asset::where('tenant_id', $tenantId)
            ->whereIn('status', [Asset::STATUS_UNDER_REPAIR, Asset::STATUS_MAINTENANCE_QUEUE])
            ->count();
        $underRepairOnly = (int) Asset::where('tenant_id', $tenantId)
            ->where('status', Asset::STATUS_UNDER_REPAIR)
            ->count();
        $maintenanceDueThisMonth = (int) AssetMaintenanceSchedule::where('tenant_id', $tenantId)
            ->where('status', AssetMaintenanceSchedule::STATUS_ACTIVE)
            ->whereNotNull('next_due_date')
            ->whereBetween('next_due_date', [$monthStart, $monthEnd])
            ->count();
        $warrantyExpiring = (int) AssetWarranty::where('tenant_id', $tenantId)
            ->whereNotNull('warranty_expiry_date')
            ->whereDate('warranty_expiry_date', '>=', $today->toDateString())
            ->whereDate('warranty_expiry_date', '<=', $warrantyEnd)
            ->whereHas('asset', fn ($q) => $q->where('tenant_id', $tenantId)->where('status', '!=', Asset::STATUS_DISPOSED))
            ->count();
        $openMaintenanceRequests = (int) AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->whereNotIn('status', [AssetMaintenanceRequest::STATUS_CLOSED])
            ->count();
        $pendingDisposals = (int) AssetDisposal::where('tenant_id', $tenantId)
            ->whereIn('status', [
                AssetDisposal::STATUS_PENDING_APPROVAL,
                AssetDisposal::STATUS_APPROVED,
                AssetDisposal::STATUS_DEFERRED,
            ])
            ->count();
        $activeAudits = (int) AssetAuditCampaign::where('tenant_id', $tenantId)
            ->whereIn('status', [AssetAuditCampaign::STATUS_PLANNED, AssetAuditCampaign::STATUS_IN_PROGRESS])
            ->count();
        $discrepancies = (int) AssetAuditItem::where('tenant_id', $tenantId)
            ->where('discrepancy_flag', true)
            ->count();

        $recentlyAdded = Asset::where('tenant_id', $tenantId)
            ->with(['category:id,name_en,code', 'currentAllocation:id,asset_id,allocation_type,location_name,person_name,recipient_name,status'])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (Asset $asset) => [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'name_en' => $asset->name_en,
                'name_bn' => $asset->name_bn,
                'category_id' => $asset->category_id,
                'category_name' => $asset->category?->name_en,
                'purchase_date' => $asset->purchase_date?->toDateString(),
                'purchase_price' => (float) $asset->purchase_price,
                'current_book_value' => (float) $asset->current_book_value,
                'status' => $asset->status,
                'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                'location' => $asset->location,
                'custodian' => $this->custodianFor($asset),
                'created_at' => $asset->created_at?->toIso8601String(),
            ])->values()->all();

        $recentDisposals = AssetDisposal::where('tenant_id', $tenantId)
            ->whereIn('status', [AssetDisposal::STATUS_DISPOSED, AssetDisposal::STATUS_APPROVED])
            ->with(['asset:id,asset_code,name_en,status,category_id', 'asset.category:id,name_en,code'])
            ->orderByDesc('disposed_at')
            ->orderByDesc('disposal_date')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (AssetDisposal $disposal) => [
                'id' => $disposal->id,
                'disposal_number' => $disposal->disposal_number,
                'asset_id' => $disposal->asset_id,
                'asset_code' => $disposal->asset?->asset_code,
                'asset_name' => $disposal->asset?->name_en,
                'category_name' => $disposal->asset?->category?->name_en,
                'disposal_type' => $disposal->disposal_type,
                'disposal_type_label' => AssetDisposal::TYPES[$disposal->disposal_type] ?? $disposal->disposal_type,
                'disposal_date' => $disposal->disposal_date?->toDateString(),
                'current_book_value' => (float) $disposal->current_book_value,
                'disposal_value' => (float) $disposal->disposal_value,
                'gain_loss_type' => $disposal->gain_loss_type,
                'gain_loss_amount' => (float) $disposal->gain_loss_amount,
                'status' => $disposal->status,
                'status_label' => AssetDisposal::STATUSES[$disposal->status] ?? $disposal->status,
            ])->values()->all();

        return [
            'as_of' => now()->toIso8601String(),
            'total_asset_count' => $totalActiveCount,
            'active_asset_count' => $totalActiveCount,
            'total_asset_value' => $totalActiveValue,
            'current_book_value' => $totalActiveValue,
            'assets_under_repair' => $underRepair,
            'under_repair_count' => $underRepairOnly,
            'maintenance_due_this_month' => $maintenanceDueThisMonth,
            'warranty_expiring_next_30_days' => $warrantyExpiring,
            'warranty_expiring_30_days' => $warrantyExpiring,
            'open_maintenance_requests' => $openMaintenanceRequests,
            'pending_disposals' => $pendingDisposals,
            'active_audits' => $activeAudits,
            'audit_discrepancies' => $discrepancies,
            'total_assets_all_statuses' => (int) Asset::where('tenant_id', $tenantId)->count(),
            'disposed_assets_count' => (int) Asset::where('tenant_id', $tenantId)->where('status', Asset::STATUS_DISPOSED)->count(),
            'lost_stolen_assets_count' => (int) Asset::where('tenant_id', $tenantId)->where('status', Asset::STATUS_LOST_STOLEN)->count(),
            'recently_added_assets' => $recentlyAdded,
            'recent_disposals' => $recentDisposals,
        ];
    }

    public function financialOverview(string $tenantId): array
    {
        $year = (int) now()->year;
        $activeScope = Asset::where('tenant_id', $tenantId)->whereNotIn('status', [Asset::STATUS_DISPOSED]);
        $allTimePurchaseValue = round((float) Asset::where('tenant_id', $tenantId)->sum('purchase_price'), 2);
        $activePurchaseValue = round((float) (clone $activeScope)->sum('purchase_price'), 2);
        $activeAccumulated = round((float) (clone $activeScope)->sum('accumulated_depreciation'), 2);
        $activeNetBookValue = round((float) (clone $activeScope)->sum('current_book_value'), 2);
        $allAccumulated = round((float) Asset::where('tenant_id', $tenantId)->sum('accumulated_depreciation'), 2);
        $allNetBookValue = round((float) Asset::where('tenant_id', $tenantId)->sum('current_book_value'), 2);

        $thisYearDepreciation = round((float) AssetDepreciationEntry::where('tenant_id', $tenantId)
            ->where('period_year', $year)
            ->where('status', AssetDepreciationEntry::STATUS_POSTED)
            ->sum('depreciation_amount'), 2);

        $maintenanceQuery = AssetMaintenanceCostRecord::where('tenant_id', $tenantId)
            ->where('status', AssetMaintenanceCostRecord::STATUS_POSTED);
        $maintenanceQuery->where(function ($q) use ($year) {
            $q->whereYear('payment_date', $year)
                ->orWhere(function ($inner) use ($year) {
                    $inner->whereNull('payment_date')->whereYear('created_at', $year);
                });
        });
        $thisYearMaintenance = round((float) $maintenanceQuery->sum('total_cost'), 2);
        $totalMaintenance = round((float) AssetMaintenanceCostRecord::where('tenant_id', $tenantId)
            ->where('status', AssetMaintenanceCostRecord::STATUS_POSTED)
            ->sum('total_cost'), 2);

        $disposalQuery = AssetDisposal::where('tenant_id', $tenantId)
            ->where('status', AssetDisposal::STATUS_DISPOSED)
            ->whereYear('disposal_date', $year);
        $disposalGain = round((float) (clone $disposalQuery)->where('gain_loss_type', AssetDisposal::GAIN_LOSS_GAIN)->sum('gain_loss_amount'), 2);
        $disposalLoss = round((float) (clone $disposalQuery)->where('gain_loss_type', AssetDisposal::GAIN_LOSS_LOSS)->sum('gain_loss_amount'), 2);
        $disposalNet = round($disposalGain - $disposalLoss, 2);
        $disposalCount = (int) (clone $disposalQuery)->count();
        $disposalProceeds = round((float) (clone $disposalQuery)->sum('disposal_value'), 2);
        $disposalBookValue = round((float) (clone $disposalQuery)->sum('current_book_value'), 2);

        return [
            'year' => $year,
            'as_of' => now()->toIso8601String(),
            'total_purchase_value' => $allTimePurchaseValue,
            'total_purchase_value_all_time' => $allTimePurchaseValue,
            'active_purchase_value' => $activePurchaseValue,
            'total_accumulated_depreciation' => $activeAccumulated,
            'all_assets_accumulated_depreciation' => $allAccumulated,
            'current_net_book_value' => $activeNetBookValue,
            'all_assets_net_book_value' => $allNetBookValue,
            'this_year_depreciation' => $thisYearDepreciation,
            'current_year_depreciation' => $thisYearDepreciation,
            'maintenance_cost_this_year' => $thisYearMaintenance,
            'this_year_maintenance_cost' => $thisYearMaintenance,
            'total_maintenance_cost' => $totalMaintenance,
            'disposal_gain_loss_this_year' => [
                'gain' => $disposalGain,
                'loss' => $disposalLoss,
                'net' => $disposalNet,
                'disposed_assets' => $disposalCount,
                'disposal_value' => $disposalProceeds,
                'book_value' => $disposalBookValue,
            ],
            'this_year_disposal_gain_loss' => $disposalNet,
        ];
    }

    public function dashboard(string $tenantId): array
    {
        return [
            'overview' => $this->overview($tenantId),
            'financial_overview' => $this->financialOverview($tenantId),
        ];
    }

    protected function custodianFor(Asset $asset): ?string
    {
        $allocation = $asset->relationLoaded('currentAllocation') ? $asset->currentAllocation : null;
        if (! $allocation) {
            return null;
        }
        if ($allocation->allocation_type === AssetAllocation::TYPE_LOCATION) {
            return $this->assetCleanString($allocation->location_name);
        }

        return $this->assetCleanString($allocation->person_name)
            ?? $this->assetCleanString($allocation->recipient_name);
    }
}
