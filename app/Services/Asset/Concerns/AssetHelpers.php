<?php

namespace App\Services\Asset\Concerns;

use App\Models\Asset;
use App\Models\AssetAllocation;
use App\Models\AssetAuditAdjustment;
use App\Models\AssetAuditCampaign;
use App\Models\AssetAuditItem;
use App\Models\AssetCategory;
use App\Models\AssetDisposal;
use App\Models\AssetDisposalApproval;
use App\Models\AssetDisposalCommittee;
use App\Models\AssetDisposalCommitteeMember;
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
        // Module 20 Phase 4: Disposal, Analytics, Reporting & Physical Audit
        'asset_disposal_created' => 'Asset Disposal Request Created',
        'asset_disposal_updated' => 'Asset Disposal Request Updated',
        'asset_disposal_submitted' => 'Asset Disposal Submitted for Approval',
        'asset_disposal_approved' => 'Asset Disposal Approved',
        'asset_disposal_rejected' => 'Asset Disposal Rejected',
        'asset_disposal_deferred' => 'Asset Disposal Deferred',
        'asset_disposal_alternative_recommended' => 'Asset Disposal Alternative Recommended',
        'asset_disposal_checklist_updated' => 'Asset Disposal Pre-Disposal Checklist Updated',
        'asset_disposal_confirmed' => 'Asset Disposal Confirmed',
        'asset_disposal_accounting_posted' => 'Asset Disposal Posted to Accounts',
        'asset_disposal_committee_created' => 'Asset Disposal Committee Created',
        'asset_disposal_committee_updated' => 'Asset Disposal Committee Updated',
        'asset_disposal_committee_member_added' => 'Asset Disposal Committee Member Added',
        'asset_disposal_committee_member_removed' => 'Asset Disposal Committee Member Removed',
        'asset_disposal_committee_meeting_scheduled' => 'Asset Disposal Committee Meeting Scheduled',
        'asset_disposal_committee_minutes_recorded' => 'Asset Disposal Committee Minutes Recorded',
        'asset_disposal_committee_report_generated' => 'Asset Disposal Committee Report Generated',
        'asset_disposal_official_approval_generated' => 'Asset Disposal Official Approval Generated',
        'asset_audit_campaign_created' => 'Asset Audit Campaign Created',
        'asset_audit_campaign_updated' => 'Asset Audit Campaign Updated',
        'asset_audit_campaign_started' => 'Asset Audit Campaign Started',
        'asset_audit_asset_list_downloaded' => 'Asset Audit Asset List Downloaded',
        'asset_audit_extra_item_added' => 'Asset Audit Extra Item Added',
        'asset_audit_item_verified' => 'Asset Audit Item Verified',
        'asset_audit_physical_visit_recorded' => 'Asset Audit Physical Visit Recorded',
        'asset_audit_scan_verified' => 'Asset Audit QR/Barcode Scan Verified',
        'asset_audit_campaign_completed' => 'Asset Audit Campaign Completed',
        'asset_audit_adjustment_requested' => 'Asset Audit Adjustment Requested',
        'asset_audit_adjustment_reviewed' => 'Asset Audit Adjustment Reviewed',
        'asset_audit_adjustment_applied' => 'Asset Audit Adjustment Applied',
        'asset_audit_certificate_generated' => 'Asset Audit Certificate Generated',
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

    protected function findAssetDisposal(string $tenantId, string $id): AssetDisposal
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $disposal = AssetDisposal::where('tenant_id', $tenantId)->find($id);
        if (! $disposal) {
            abort(404);
        }

        return $disposal;
    }

    protected function findAssetDisposalApproval(string $tenantId, string $id): AssetDisposalApproval
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $approval = AssetDisposalApproval::where('tenant_id', $tenantId)->find($id);
        if (! $approval) {
            abort(404);
        }

        return $approval;
    }

    protected function findAssetDisposalCommittee(string $tenantId, string $id): AssetDisposalCommittee
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $committee = AssetDisposalCommittee::where('tenant_id', $tenantId)->find($id);
        if (! $committee) {
            abort(404);
        }

        return $committee;
    }

    protected function findAssetDisposalCommitteeMember(string $tenantId, string $committeeId, string $id): AssetDisposalCommitteeMember
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $member = AssetDisposalCommitteeMember::where('tenant_id', $tenantId)
            ->where('committee_id', $committeeId)
            ->find($id);
        if (! $member) {
            abort(404);
        }

        return $member;
    }

    protected function findAssetAuditCampaign(string $tenantId, string $id): AssetAuditCampaign
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $campaign = AssetAuditCampaign::where('tenant_id', $tenantId)->find($id);
        if (! $campaign) {
            abort(404);
        }

        return $campaign;
    }

    protected function findAssetAuditItem(string $tenantId, string $campaignId, string $id): AssetAuditItem
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $item = AssetAuditItem::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaignId)
            ->find($id);
        if (! $item) {
            abort(404);
        }

        return $item;
    }

    protected function findAssetAuditAdjustment(string $tenantId, string $id): AssetAuditAdjustment
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $adjustment = AssetAuditAdjustment::where('tenant_id', $tenantId)->find($id);
        if (! $adjustment) {
            abort(404);
        }

        return $adjustment;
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

    protected function nextDisposalNumber(string $tenantId): string
    {
        $prefix = 'AD-'.now()->year.'-';
        $numbers = AssetDisposal::where('tenant_id', $tenantId)
            ->where('disposal_number', 'like', $prefix.'%')
            ->pluck('disposal_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function nextDisposalCommitteeNumber(string $tenantId): string
    {
        $prefix = 'ADC-'.now()->year.'-';
        $numbers = AssetDisposalCommittee::where('tenant_id', $tenantId)
            ->where('committee_number', 'like', $prefix.'%')
            ->pluck('committee_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function nextAuditCampaignNumber(string $tenantId): string
    {
        $prefix = 'AA-'.now()->year.'-';
        $numbers = AssetAuditCampaign::where('tenant_id', $tenantId)
            ->where('audit_number', 'like', $prefix.'%')
            ->pluck('audit_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function nextAuditAdjustmentNumber(string $tenantId): string
    {
        $prefix = 'AAC-'.now()->year.'-';
        $numbers = AssetAuditAdjustment::where('tenant_id', $tenantId)
            ->where('adjustment_number', 'like', $prefix.'%')
            ->pluck('adjustment_number');
        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            if ($pos !== false) {
                $max = max($max, (int) substr((string) $number, $pos + 1));
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function nextAuditCertificateNumber(string $tenantId): string
    {
        $prefix = 'ACERT-'.now()->year.'-';
        $numbers = AssetAuditCampaign::where('tenant_id', $tenantId)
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

    protected function disposalApprovalLevelFor(float $bookValue): string
    {
        if ($bookValue < AssetDisposal::THRESHOLD_LOW_MAX) {
            return AssetDisposal::LEVEL_ADMIN;
        }
        if ($bookValue <= AssetDisposal::THRESHOLD_MEDIUM_MAX) {
            return AssetDisposal::LEVEL_PRINCIPAL;
        }

        return AssetDisposal::LEVEL_MANAGING_COMMITTEE;
    }

    protected function disposalChecklistComplete(AssetDisposal $disposal): bool
    {
        foreach (array_keys(AssetDisposal::CHECKLIST_KEYS) as $key) {
            if (! (bool) $disposal->{$key}) {
                return false;
            }
        }

        return true;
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

    protected function assetPrintHtml(string $title, string $schoolName, array $meta = [], array $columns = [], array $rows = [], array $notes = []): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>'.$escape($title).'</title>';
        $html .= '<style>body{font-family:Arial,Helvetica,sans-serif;color:#111;margin:24px;font-size:12px;line-height:1.45}'
            .'h1{font-size:20px;margin:0 0 4px;text-align:center}h2{font-size:14px;margin:18px 0 8px}'
            .'.school{text-align:center;font-weight:bold;font-size:14px;margin-bottom:2px}.sub{text-align:center;color:#555;margin-bottom:16px}'
            .'table{width:100%;border-collapse:collapse;margin-bottom:14px}th,td{border:1px solid #444;padding:5px 7px;text-align:left;vertical-align:top}'
            .'th{background:#eef1f5;font-weight:bold}.meta th{width:28%;background:#f7f8fa}.notes{margin-top:12px;white-space:pre-line}'
            .'.signatures{display:flex;justify-content:space-between;margin-top:48px}.signature{width:30%;text-align:center;border-top:1px solid #333;padding-top:5px}'
            .'@media print{body{margin:10mm}}</style></head><body>';
        $html .= '<div class="school">'.$escape($schoolName).'</div><h1>'.$escape($title).'</h1>';
        $html .= '<div class="sub">Generated: '.$escape(now()->toDateTimeString()).'</div>';
        if ($meta !== []) {
            $html .= '<table class="meta"><tbody>';
            foreach ($meta as $label => $value) {
                $html .= '<tr><th>'.$escape($label).'</th><td>'.$escape(is_scalar($value) || $value === null ? ($value ?? '') : json_encode($value)).'</td></tr>';
            }
            $html .= '</tbody></table>';
        }
        if ($columns !== [] && $rows !== []) {
            $html .= '<table><thead><tr>';
            foreach ($columns as $column) {
                $html .= '<th>'.$escape($column).'</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $html .= '<tr>';
                foreach (array_values($row) as $cell) {
                    $html .= '<td>'.$escape(is_scalar($cell) || $cell === null ? ($cell ?? '') : json_encode($cell)).'</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';
        }
        if ($notes !== []) {
            $html .= '<div class="notes">';
            foreach ($notes as $note) {
                $html .= '<p>'.$escape($note).'</p>';
            }
            $html .= '</div>';
        }
        $html .= '<div class="signatures"><div class="signature">Prepared By</div><div class="signature">Verified By</div><div class="signature">Chairman / Authorized Signatory</div></div>';
        $html .= '</body></html>';

        return $html;
    }
}
