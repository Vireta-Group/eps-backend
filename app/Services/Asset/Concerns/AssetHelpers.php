<?php

namespace App\Services\Asset\Concerns;

use App\Models\Asset;
use App\Models\AssetAllocation;
use App\Models\AssetCategory;
use App\Models\AssetMaintenanceAssignmentRule;
use App\Models\AssetMaintenanceCertificate;
use App\Models\AssetMaintenanceCostEstimate;
use App\Models\AssetMaintenanceCostRecord;
use App\Models\AssetMaintenanceRequest;
use App\Models\AssetMaintenanceSchedule;
use App\Models\AssetPhoto;
use App\Models\AssetReturnRequest;
use App\Models\AssetWarrantyClaim;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Settings\AuditService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait AssetHelpers
{
    public const ACTION_LABELS = [
        'asset_category_created' => 'Asset Category Created',
        'asset_category_updated' => 'Asset Category Updated',
        'asset_category_deleted' => 'Asset Category Deleted',
        'asset_created' => 'Asset Registered',
        'asset_updated' => 'Asset Updated',
        'asset_deleted' => 'Asset Deleted',
        'asset_photo_added' => 'Asset Photo Added',
        'asset_photo_deleted' => 'Asset Photo Deleted',
        'asset_photo_primary_set' => 'Asset Primary Photo Set',
        'asset_warranty_updated' => 'Asset Warranty/AMC Updated',
        'asset_warranty_claim_created' => 'Asset Warranty Claim Created',
        'asset_warranty_claim_updated' => 'Asset Warranty Claim Updated',
        'asset_depreciation_run' => 'Asset Depreciation Calculated',
        'asset_depreciation_posted' => 'Asset Depreciation Posted to Accounts',
        'asset_allocated' => 'Asset Allocated',
        'asset_allocation_acknowledged' => 'Asset Allocation Acknowledged',
        'asset_allocation_reminder_sent' => 'Asset Allocation Reminder Sent',
        'asset_returned' => 'Asset Returned',
        'asset_damage_charge_processed' => 'Asset Damage Charge Processed',
        'asset_maintenance_request_created' => 'Asset Maintenance Request Created',
        'asset_maintenance_request_assigned' => 'Asset Maintenance Request Assigned',
        'asset_maintenance_request_status_changed' => 'Asset Maintenance Request Status Changed',
        'asset_maintenance_request_comment_added' => 'Asset Maintenance Request Comment Added',
        'asset_maintenance_request_photo_added' => 'Asset Maintenance Request Progress Photo Added',
        'asset_maintenance_sla_escalated' => 'Asset Maintenance SLA Escalated',
        'asset_maintenance_schedule_created' => 'Asset Maintenance Schedule Created',
        'asset_maintenance_schedule_updated' => 'Asset Maintenance Schedule Updated',
        'asset_maintenance_schedule_defaults_applied' => 'Asset Maintenance Default Schedules Applied',
        'asset_maintenance_work_order_generated' => 'Asset Maintenance Work Order Generated',
        'asset_maintenance_schedule_escalated' => 'Asset Maintenance Schedule Overdue Escalated',
        'asset_maintenance_usage_recorded' => 'Asset Maintenance Usage Recorded',
        'asset_maintenance_assignment_rule_created' => 'Asset Maintenance Assignment Rule Created',
        'asset_maintenance_assignment_rule_updated' => 'Asset Maintenance Assignment Rule Updated',
        'asset_maintenance_assignment_rule_deleted' => 'Asset Maintenance Assignment Rule Deleted',
        'asset_maintenance_cost_estimate_submitted' => 'Asset Maintenance Cost Estimate Submitted',
        'asset_maintenance_cost_approved' => 'Asset Maintenance Cost Approved',
        'asset_maintenance_cost_rejected' => 'Asset Maintenance Cost Rejected',
        'asset_maintenance_cost_reapproval_required' => 'Asset Maintenance Cost Re-approval Required',
        'asset_maintenance_cost_recorded' => 'Asset Maintenance Cost Recorded',
        'asset_maintenance_cost_posted' => 'Asset Maintenance Cost Posted to Accounts',
        'asset_maintenance_certificate_uploaded' => 'Asset Maintenance Certificate Uploaded',
        'asset_maintenance_warranty_work_recorded' => 'Asset Maintenance Warranty Work Recorded',
        'asset_downtime_recorded' => 'Asset Downtime Recorded',
        'asset_quick_check' => 'Asset Quick Check',
    ];

    protected function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    protected function findAssetCategory(string $tenantId, string $id): AssetCategory
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $category = AssetCategory::where('tenant_id', $tenantId)->find($id);
        if (! $category) {
            abort(404);
        }

        return $category;
    }

    protected function findAsset(string $tenantId, string $id): Asset
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $asset = Asset::where('tenant_id', $tenantId)->find($id);
        if (! $asset) {
            abort(404);
        }

        return $asset;
    }

    protected function findAssetPhoto(string $tenantId, string $assetId, string $id): AssetPhoto
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $photo = AssetPhoto::where('tenant_id', $tenantId)
            ->where('asset_id', $assetId)
            ->find($id);
        if (! $photo) {
            abort(404);
        }

        return $photo;
    }

    protected function findWarrantyClaim(string $tenantId, string $id): AssetWarrantyClaim
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $claim = AssetWarrantyClaim::where('tenant_id', $tenantId)->find($id);
        if (! $claim) {
            abort(404);
        }

        return $claim;
    }

    protected function findAssetAllocation(string $tenantId, string $id): AssetAllocation
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $allocation = AssetAllocation::where('tenant_id', $tenantId)->find($id);
        if (! $allocation) {
            abort(404);
        }

        return $allocation;
    }

    protected function findAssetReturnRequest(string $tenantId, string $id): AssetReturnRequest
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $return = AssetReturnRequest::where('tenant_id', $tenantId)->find($id);
        if (! $return) {
            abort(404);
        }

        return $return;
    }

    protected function findAssetMaintenanceRequest(string $tenantId, string $id): AssetMaintenanceRequest
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $request = AssetMaintenanceRequest::where('tenant_id', $tenantId)->find($id);
        if (! $request) {
            abort(404);
        }

        return $request;
    }

    protected function findAssetMaintenanceSchedule(string $tenantId, string $id): AssetMaintenanceSchedule
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $schedule = AssetMaintenanceSchedule::where('tenant_id', $tenantId)->find($id);
        if (! $schedule) {
            abort(404);
        }

        return $schedule;
    }

    protected function findAssetMaintenanceAssignmentRule(string $tenantId, string $id): AssetMaintenanceAssignmentRule
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $rule = AssetMaintenanceAssignmentRule::where('tenant_id', $tenantId)->find($id);
        if (! $rule) {
            abort(404);
        }

        return $rule;
    }

    protected function findAssetMaintenanceCostEstimate(string $tenantId, string $id): AssetMaintenanceCostEstimate
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $estimate = AssetMaintenanceCostEstimate::where('tenant_id', $tenantId)->find($id);
        if (! $estimate) {
            abort(404);
        }

        return $estimate;
    }

    protected function findAssetMaintenanceCostRecord(string $tenantId, string $id): AssetMaintenanceCostRecord
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $record = AssetMaintenanceCostRecord::where('tenant_id', $tenantId)->find($id);
        if (! $record) {
            abort(404);
        }

        return $record;
    }

    protected function findAssetMaintenanceCertificate(string $tenantId, string $id): AssetMaintenanceCertificate
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $certificate = AssetMaintenanceCertificate::where('tenant_id', $tenantId)->find($id);
        if (! $certificate) {
            abort(404);
        }

        return $certificate;
    }

    protected function assetCleanString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = trim((string) $value);

        return $clean === '' ? null : $clean;
    }

    protected function normalizeAssetEvidence(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $items = [];
        foreach (array_values($value) as $item) {
            if (count($items) >= 20) {
                break;
            }
            if (is_string($item) || is_numeric($item)) {
                $clean = $this->assetCleanString($item);
                if ($clean !== null) {
                    $items[] = $clean;
                }
                continue;
            }
            if (is_array($item)) {
                $normalized = [];
                foreach (['file_path', 'path', 'url', 'name', 'caption'] as $key) {
                    if (! array_key_exists($key, $item)) {
                        continue;
                    }
                    $clean = $this->assetCleanString($item[$key]);
                    if ($clean !== null) {
                        $normalized[$key] = mb_substr($clean, 0, 500);
                    }
                }
                if ($normalized !== []) {
                    $items[] = $normalized;
                }
            }
        }

        return $items;
    }

    protected function assetUserName(?User $user): ?string
    {
        if (! $user) {
            return null;
        }
        foreach (['name_en', 'name_bn', 'username', 'email'] as $key) {
            $value = $this->assetCleanString($user->{$key} ?? null);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    protected function assetAllocationPlace(AssetAllocation $allocation): string
    {
        if ($allocation->allocation_type === AssetAllocation::TYPE_LOCATION) {
            return $this->assetCleanString($allocation->location_name)
                ?? (AssetAllocation::LOCATION_TYPES[$allocation->location_type] ?? 'Location');
        }
        $typeLabel = AssetAllocation::PERSON_TYPES[$allocation->person_type] ?? 'Person';
        $name = $this->assetCleanString($allocation->person_name)
            ?? $this->assetCleanString($allocation->recipient_name)
            ?? 'Unassigned';

        return $typeLabel.': '.$name;
    }

    protected function nextReturnNumber(string $tenantId): string
    {
        $year = now()->year;
        $prefix = 'AR-'.$year.'-';
        $numbers = AssetReturnRequest::where('tenant_id', $tenantId)
            ->where('return_number', 'like', $prefix.'%')
            ->pluck('return_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function nextMaintenanceRequestNumber(string $tenantId): string
    {
        $year = now()->year;
        $prefix = 'MR-'.$year.'-';
        $numbers = AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->where('request_number', 'like', $prefix.'%')
            ->pluck('request_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function nextMaintenanceScheduleNumber(string $tenantId): string
    {
        $prefix = 'MS-'.now()->year.'-';
        $numbers = AssetMaintenanceSchedule::where('tenant_id', $tenantId)
            ->where('schedule_number', 'like', $prefix.'%')
            ->pluck('schedule_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function nextMaintenanceEstimateNumber(string $tenantId): string
    {
        $prefix = 'ME-'.now()->year.'-';
        $numbers = AssetMaintenanceCostEstimate::where('tenant_id', $tenantId)
            ->where('estimate_number', 'like', $prefix.'%')
            ->pluck('estimate_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function nextMaintenanceCostNumber(string $tenantId): string
    {
        $prefix = 'MC-'.now()->year.'-';
        $numbers = AssetMaintenanceCostRecord::where('tenant_id', $tenantId)
            ->where('cost_number', 'like', $prefix.'%')
            ->pluck('cost_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function nextMaintenanceCertificateNumber(string $tenantId): string
    {
        $prefix = 'AMC-'.now()->year.'-';
        $numbers = AssetMaintenanceCertificate::where('tenant_id', $tenantId)
            ->where('certificate_number', 'like', $prefix.'%')
            ->pluck('certificate_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function maintenanceSlaFor(string $urgency, ?Carbon $base = null): array
    {
        $hours = AssetMaintenanceRequest::SLA_HOURS[$urgency] ?? 168;
        $start = $base ? $base->copy() : now();

        return [
            'hours' => $hours,
            'due_at' => $start->copy()->addHours($hours),
        ];
    }

    protected function assetLogAudit(
        string $tenantId,
        ?User $actor,
        string $action,
        ?string $entityType = 'asset',
        ?string $entityId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        bool $success = true,
        ?string $errorMessage = null
    ): void {
        try {
            app(AuditService::class)->record(
                $tenantId,
                $actor?->id,
                $actor?->user_type,
                $action,
                'asset',
                $entityType,
                $entityId,
                $oldValues,
                $newValues,
                request()?->ip(),
                request()?->userAgent(),
                $success,
                $errorMessage
            );
        } catch (\Throwable) {
            // Audit failures must never block asset operations.
        }
    }

    protected function schoolCodeForTenant(string $tenantId): string
    {
        $tenant = Tenant::whereKey($tenantId)->first();
        if (! $tenant) {
            return 'SCH';
        }
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $code = $settings['school_code'] ?? $tenant->eiin_number ?? $tenant->slug ?? 'SCH';
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $code));

        return $code !== '' ? substr($code, 0, 12) : 'SCH';
    }

    protected function nextAssetSequence(string $tenantId, string $year, string $prefix): string
    {
        $fullPrefix = $prefix.$year.'-';
        $codes = Asset::where('tenant_id', $tenantId)
            ->where(function ($q) use ($fullPrefix) {
                $q->where('asset_code', 'like', $fullPrefix.'%')
                    ->orWhere('category_asset_code', 'like', $fullPrefix.'%');
            })
            ->pluck('asset_code')
            ->merge(Asset::where('tenant_id', $tenantId)->where('category_asset_code', 'like', $fullPrefix.'%')->pluck('category_asset_code'));
        $max = 0;
        foreach ($codes as $code) {
            $code = (string) $code;
            $pos = strrpos($code, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr($code, $pos + 1));
            }
        }

        return $fullPrefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function nextCategoryAssetCode(string $tenantId, AssetCategory $category, int $year): string
    {
        $prefix = strtoupper($category->code).'-'.$year.'-';
        $codes = Asset::where('tenant_id', $tenantId)
            ->where('category_asset_code', 'like', $prefix.'%')
            ->pluck('category_asset_code');
        $max = 0;
        foreach ($codes as $code) {
            $pos = strrpos((string) $code, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $code, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    protected function nextClaimNumber(string $tenantId): string
    {
        $year = now()->year;
        $prefix = 'WC-'.$year.'-';
        $numbers = AssetWarrantyClaim::where('tenant_id', $tenantId)
            ->where('claim_number', 'like', $prefix.'%')
            ->pluck('claim_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function lockTenant(string $tenantId): void
    {
        DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
    }

    protected function categoryAndDescendantIds(string $tenantId, string $categoryId): array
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

    protected function keyOptions(array $map): array
    {
        return collect($map)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all();
    }
}
