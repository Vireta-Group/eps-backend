<?php

namespace App\Services\Asset;

use App\Models\AccountingBudget;
use App\Models\AccountingBudgetItem;
use App\Models\AccountingVoucher;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetMaintenanceCostApproval;
use App\Models\AssetMaintenanceCostEstimate;
use App\Models\AssetMaintenanceCostRecord;
use App\Models\AssetMaintenancePart;
use App\Models\AssetMaintenanceRequest;
use App\Models\Department;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\AccountingLedgerService;
use App\Services\Asset\Concerns\AssetHelpers;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssetMaintenanceCostService
{
    use AssetHelpers;

    public function __construct(protected AccountingLedgerService $ledger)
    {
    }

    public function meta(string $tenantId): array
    {
        $records = AssetMaintenanceCostRecord::where('tenant_id', $tenantId);
        $posted = (clone $records)->where('status', AssetMaintenanceCostRecord::STATUS_POSTED);
        $estimates = AssetMaintenanceCostEstimate::where('tenant_id', $tenantId);

        return [
            'feature' => 'Asset Maintenance Cost & Accounting',
            'labor_types' => $this->keyOptions(AssetMaintenanceCostRecord::LABOR_TYPES),
            'payment_methods' => $this->keyOptions(AssetMaintenanceCostRecord::PAYMENT_METHODS),
            'record_statuses' => $this->keyOptions(AssetMaintenanceCostRecord::STATUSES),
            'estimate_statuses' => $this->keyOptions(AssetMaintenanceCostEstimate::STATUSES),
            'approval_levels' => $this->keyOptions(AssetMaintenanceCostEstimate::APPROVAL_LEVELS),
            'approval_thresholds' => [
                ['level' => AssetMaintenanceCostEstimate::LEVEL_MAINTENANCE_HEAD, 'label' => 'Maintenance Head', 'min' => 0, 'max' => AssetMaintenanceCostEstimate::THRESHOLD_MAINTENANCE_HEAD_MAX],
                ['level' => AssetMaintenanceCostEstimate::LEVEL_ADMIN, 'label' => 'Admin', 'min' => 5000.01, 'max' => AssetMaintenanceCostEstimate::THRESHOLD_ADMIN_MAX],
                ['level' => AssetMaintenanceCostEstimate::LEVEL_PRINCIPAL, 'label' => 'Principal', 'min' => 25000.01, 'max' => null],
            ],
            'stats' => [
                'total_records' => (int) (clone $records)->count(),
                'posted_records' => (int) (clone $posted)->count(),
                'draft_records' => (int) (clone $records)->where('status', AssetMaintenanceCostRecord::STATUS_DRAFT)->count(),
                'total_cost' => round((float) (clone $records)->sum('total_cost'), 2),
                'posted_cost' => round((float) (clone $posted)->sum('total_cost'), 2),
                'pending_estimates' => (int) (clone $estimates)->where('status', AssetMaintenanceCostEstimate::STATUS_PENDING)->count(),
                'approved_estimates' => (int) (clone $estimates)->where('status', AssetMaintenanceCostEstimate::STATUS_APPROVED)->count(),
                'reapproval_estimates' => (int) (clone $estimates)->where('status', AssetMaintenanceCostEstimate::STATUS_REAPPROVAL_REQUIRED)->count(),
                'emergency_post_approvals' => (int) (clone $estimates)->where('is_emergency_post_approval', true)->count(),
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AssetMaintenanceCostRecord::where('tenant_id', $tenantId)
            ->with([
                'request:id,request_number,issue_type,asset_id,status,request_type,schedule_id',
                'asset:id,asset_code,name_en,location,status,category_id,purchase_date,purchase_price,current_book_value,department_id',
                'asset.category:id,name_en,code',
                'estimate:id,estimate_number,status,estimated_total,required_approval_level,is_reapproval',
                'internalStaff:id,name_en,username,email',
                'externalVendor:id,code,name',
                'department:id,name_en,code',
            ])
            ->withCount('parts');

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('cost_number', 'ilike', "%{$search}%")
                    ->orWhere('vendor_name', 'ilike', "%{$search}%")
                    ->orWhere('vendor_invoice_number', 'ilike', "%{$search}%")
                    ->orWhere('cost_center', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($assetQuery) use ($search) {
                        $assetQuery->where('name_en', 'ilike', "%{$search}%")
                            ->orWhere('asset_code', 'ilike', "%{$search}%");
                    })
                    ->orWhereHas('request', function ($requestQuery) use ($search) {
                        $requestQuery->where('request_number', 'ilike', "%{$search}%");
                    });
            });
        }
        foreach (['status', 'payment_method', 'labor_type', 'asset_id', 'request_id', 'department_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, (string) $filters[$field]);
            }
        }
        if (! empty($filters['category_id'])) {
            $categoryIds = $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id']);
            $query->whereHas('asset', fn ($q) => $q->whereIn('category_id', $categoryIds));
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('payment_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('payment_date', '<=', (string) $filters['date_to']);
        }

        $paginator = $query->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (AssetMaintenanceCostRecord $record) => $this->payload($record));

        return $paginator;
    }

    public function show(string $tenantId, string $id): array
    {
        $record = $this->findAssetMaintenanceCostRecord($tenantId, $id);
        $record->load([
            'request:id,request_number,issue_type,issue_description,asset_id,status,request_type,urgency_level,is_emergency_repair,requested_by,assigned_name',
            'request.requestedBy:id,name_en,username,email',
            'asset.category:id,name_en,code',
            'asset.department:id,name_en,code',
            'estimate:id,estimate_number,status,estimated_total,required_approval_level,is_emergency_post_approval,is_reapproval,previous_estimate_id,approved_by,approved_at',
            'estimate.approvals',
            'internalStaff:id,name_en,username,email',
            'externalVendor:id,code,name,phone,email',
            'department:id,name_en,code',
            'parts',
            'voucher:id,voucher_number,voucher_type,voucher_date,status,total_debit,total_credit,narration,reference_type,reference_id,reference_action',
        ]);

        $payload = $this->payload($record, true);
        $payload['accounting_voucher'] = $record->relationLoaded('voucher') && $record->voucher ? [
            'id' => $record->voucher->id,
            'voucher_number' => $record->voucher->voucher_number,
            'voucher_type' => $record->voucher->voucher_type,
            'voucher_date' => $record->voucher->voucher_date?->toDateString(),
            'status' => $record->voucher->status,
            'total_debit' => (float) $record->voucher->total_debit,
            'total_credit' => (float) $record->voucher->total_credit,
            'narration' => $record->voucher->narration,
            'reference_type' => $record->voucher->reference_type,
            'reference_id' => $record->voucher->reference_id,
            'reference_action' => $record->voucher->reference_action,
        ] : null;

        return $payload;
    }

    public function submitEstimate(string $tenantId, string $requestId, array $data, User $actor): array
    {
        $request = $this->findAssetMaintenanceRequest($tenantId, $requestId);
        if (in_array($request->status, [AssetMaintenanceRequest::STATUS_CLOSED], true)) {
            $this->fail('request_id', 'Closed maintenance requests cannot receive new cost estimates.');
        }

        $labor = round(max(0, (float) ($data['labor_cost'] ?? 0)), 2);
        $parts = round(max(0, (float) ($data['parts_cost'] ?? 0)), 2);
        $transport = round(max(0, (float) ($data['transportation_cost'] ?? 0)), 2);
        $other = round(max(0, (float) ($data['other_cost'] ?? 0)), 2);
        $total = round($labor + $parts + $transport + $other, 2);
        if ($total <= 0) {
            $this->fail('estimated_total', 'Estimated total must be greater than zero.');
        }
        $requiredLevel = $this->approvalLevelFor($total);
        $isEmergency = (bool) ($request->is_emergency_repair || $request->urgency_level === AssetMaintenanceRequest::URGENCY_EMERGENCY);
        $postApproval = (bool) ($data['post_approval'] ?? $isEmergency);

        $previousApproved = AssetMaintenanceCostEstimate::where('tenant_id', $tenantId)
            ->where('request_id', $request->id)
            ->where('status', AssetMaintenanceCostEstimate::STATUS_APPROVED)
            ->orderByDesc('approved_at')
            ->first();
        $isReapproval = false;
        if ($previousApproved && $total > (float) $previousApproved->estimated_total + 0.001) {
            $isReapproval = true;
        }

        $estimate = DB::transaction(function () use ($tenantId, $request, $labor, $parts, $transport, $other, $total, $requiredLevel, $isEmergency, $postApproval, $previousApproved, $isReapproval, $data, $actor) {
            $this->lockTenant($tenantId);
            $estimate = AssetMaintenanceCostEstimate::create([
                'tenant_id' => $tenantId,
                'request_id' => $request->id,
                'estimate_number' => $this->nextMaintenanceEstimateNumber($tenantId),
                'labor_cost' => $labor,
                'parts_cost' => $parts,
                'transportation_cost' => $transport,
                'other_cost' => $other,
                'estimated_total' => $total,
                'notes' => $this->assetCleanString($data['notes'] ?? null),
                'status' => AssetMaintenanceCostEstimate::STATUS_PENDING,
                'required_approval_level' => $requiredLevel,
                'is_emergency_post_approval' => $isEmergency && $postApproval,
                'previous_estimate_id' => $isReapproval ? $previousApproved->id : null,
                'is_reapproval' => $isReapproval,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            AssetMaintenanceCostApproval::create([
                'tenant_id' => $tenantId,
                'estimate_id' => $estimate->id,
                'request_id' => $request->id,
                'approval_level' => $requiredLevel,
                'amount' => $total,
                'status' => AssetMaintenanceCostApproval::STATUS_PENDING,
                'is_reapproval' => $isReapproval,
            ]);

            if ($isReapproval && $previousApproved) {
                $previousApproved->update([
                    'status' => AssetMaintenanceCostEstimate::STATUS_REAPPROVAL_REQUIRED,
                    'updated_by' => $actor->id,
                ]);
            }

            $this->assetLogAudit($tenantId, $actor, $isReapproval ? 'asset_maintenance_cost_reapproval_required' : 'asset_maintenance_cost_estimate_submitted', 'asset_maintenance_cost_estimate', $estimate->id, null, [
                'request_id' => $request->id,
                'estimate_number' => $estimate->estimate_number,
                'estimated_total' => $total,
                'required_approval_level' => $requiredLevel,
                'is_emergency_post_approval' => $estimate->is_emergency_post_approval,
                'is_reapproval' => $isReapproval,
            ]);

            return $estimate;
        });

        $estimate->load(['request.asset', 'approvals', 'submittedBy:id,name_en,username', 'approvedBy:id,name_en,username', 'previousEstimate:id,estimate_number,estimated_total,status']);

        $this->notifyEstimateSubmitted($tenantId, $estimate, $request);
        return $this->estimatePayload($estimate, true);
    }

    public function approveEstimate(string $tenantId, string $estimateId, array $data, User $actor): array
    {
        $estimate = $this->findAssetMaintenanceCostEstimate($tenantId, $estimateId);
        $decision = $this->assetCleanString($data['decision'] ?? null) ?? 'approve';
        if (! in_array($decision, ['approve', 'reject'], true)) {
            $this->fail('decision', 'Decision must be approve or reject.');
        }
        if ($estimate->status !== AssetMaintenanceCostEstimate::STATUS_PENDING && $estimate->status !== AssetMaintenanceCostEstimate::STATUS_REAPPROVAL_REQUIRED) {
            $this->fail('status', 'Only pending or re-approval-required estimates can be reviewed.');
        }
        if (! $this->canApproveLevel($actor, $estimate->required_approval_level)) {
            $this->fail('approval', 'You are not authorized to approve this cost level ('.(AssetMaintenanceCostEstimate::APPROVAL_LEVELS[$estimate->required_approval_level] ?? $estimate->required_approval_level).').');
        }
        $comments = $this->assetCleanString($data['comments'] ?? null);
        if ($decision === 'reject' && $comments === null) {
            $this->fail('comments', 'Rejection reason is required.');
        }

        $estimate = DB::transaction(function () use ($tenantId, $estimate, $decision, $comments, $actor) {
            $this->lockTenant($tenantId);
            $locked = AssetMaintenanceCostEstimate::where('tenant_id', $tenantId)->whereKey($estimate->id)->lockForUpdate()->firstOrFail();
            $isReject = $decision === 'reject';
            $locked->update([
                'status' => $isReject ? AssetMaintenanceCostEstimate::STATUS_REJECTED : AssetMaintenanceCostEstimate::STATUS_APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'rejection_reason' => $isReject ? $comments : null,
                'updated_by' => $actor->id,
            ]);
            AssetMaintenanceCostApproval::where('tenant_id', $tenantId)
                ->where('estimate_id', $locked->id)
                ->where('status', AssetMaintenanceCostApproval::STATUS_PENDING)
                ->update([
                    'status' => $isReject ? AssetMaintenanceCostApproval::STATUS_REJECTED : AssetMaintenanceCostApproval::STATUS_APPROVED,
                    'approved_by' => $actor->id,
                    'approved_at' => now(),
                    'comments' => $comments,
                    'updated_at' => now(),
                ]);

            $this->assetLogAudit($tenantId, $actor, $isReject ? 'asset_maintenance_cost_rejected' : 'asset_maintenance_cost_approved', 'asset_maintenance_cost_estimate', $locked->id, [
                'status' => $estimate->status,
            ], [
                'request_id' => $locked->request_id,
                'estimate_number' => $locked->estimate_number,
                'estimated_total' => (float) $locked->estimated_total,
                'status' => $locked->status,
                'required_approval_level' => $locked->required_approval_level,
                'is_reapproval' => (bool) $locked->is_reapproval,
                'comments' => $comments,
            ]);

            return $locked->fresh();
        });

        $estimate->load(['request.asset', 'approvals', 'submittedBy:id,name_en,username', 'approvedBy:id,name_en,username', 'previousEstimate:id,estimate_number,estimated_total,status']);
        if ($estimate->status === AssetMaintenanceCostEstimate::STATUS_APPROVED) {
            $this->notifyEstimateApproved($tenantId, $estimate);
        }

        return $this->estimatePayload($estimate, true);
    }

    public function recordCost(string $tenantId, string $requestId, array $data, User $actor): array
    {
        $request = $this->findAssetMaintenanceRequest($tenantId, $requestId);
        $asset = $this->findAsset($tenantId, (string) $request->asset_id);
        $existing = AssetMaintenanceCostRecord::where('tenant_id', $tenantId)->where('request_id', $request->id)->first();
        if ($existing && $existing->status === AssetMaintenanceCostRecord::STATUS_POSTED) {
            $this->fail('request_id', 'Cost for this request is already posted to accounting and cannot be changed.');
        }

        $latestEstimate = AssetMaintenanceCostEstimate::where('tenant_id', $tenantId)
            ->where('request_id', $request->id)
            ->orderByDesc('created_at')
            ->first();
        if (! $latestEstimate) {
            $this->fail('estimate', 'Submit a cost estimate before recording the maintenance cost.');
        }
        $approvedEstimate = AssetMaintenanceCostEstimate::where('tenant_id', $tenantId)
            ->where('request_id', $request->id)
            ->where('status', AssetMaintenanceCostEstimate::STATUS_APPROVED)
            ->orderByDesc('approved_at')
            ->first();
        $emergencyPostApproval = (bool) ($latestEstimate->is_emergency_post_approval && ($request->is_emergency_repair || $request->urgency_level === AssetMaintenanceRequest::URGENCY_EMERGENCY));
        if (! $approvedEstimate && ! $emergencyPostApproval) {
            $this->fail('estimate', 'Cost estimate must be approved before recording cost. Emergency repairs may use post-approval.');
        }

        $laborType = $this->assetCleanString($data['labor_type'] ?? null)
            ?? ($request->assignment_type === AssetMaintenanceRequest::ASSIGNMENT_EXTERNAL ? AssetMaintenanceCostRecord::LABOR_EXTERNAL : AssetMaintenanceCostRecord::LABOR_INTERNAL);
        if (! isset(AssetMaintenanceCostRecord::LABOR_TYPES[$laborType])) {
            $this->fail('labor_type', 'Labor type must be internal or external.');
        }

        $internalStaffId = null;
        $internalHours = 0.0;
        $internalRate = 0.0;
        $externalVendorId = null;
        $vendorName = null;
        $vendorInvoiceNumber = null;
        $vendorInvoiceAmount = 0.0;
        $laborCost = 0.0;
        if ($laborType === AssetMaintenanceCostRecord::LABOR_INTERNAL) {
            $internalStaffId = $data['internal_staff_user_id'] ?? $request->assigned_user_id ?? null;
            if ($internalStaffId) {
                if (! Str::isUuid((string) $internalStaffId) || ! User::where('tenant_id', $tenantId)->whereKey($internalStaffId)->exists()) {
                    $this->fail('internal_staff_user_id', 'Internal staff user not found.');
                }
            }
            $internalHours = round(max(0, (float) ($data['internal_hours'] ?? 0)), 2);
            $internalRate = round(max(0, (float) ($data['internal_hourly_rate'] ?? 0)), 2);
            $laborCost = round($internalHours * $internalRate, 2);
        } else {
            $externalVendorId = $data['external_vendor_id'] ?? $request->assigned_vendor_id ?? null;
            if ($externalVendorId) {
                if (! Str::isUuid((string) $externalVendorId)) {
                    $this->fail('external_vendor_id', 'External vendor is invalid.');
                }
                $vendor = Vendor::where('tenant_id', $tenantId)->find($externalVendorId);
                if (! $vendor) {
                    $this->fail('external_vendor_id', 'External vendor not found.');
                }
                $vendorName = $vendor->name;
            }
            $vendorName = $this->assetCleanString($data['vendor_name'] ?? null) ?? $vendorName;
            if (! $vendorName) {
                $this->fail('vendor_name', 'Vendor name is required for external labor.');
            }
            $vendorInvoiceNumber = $this->assetCleanString($data['vendor_invoice_number'] ?? null);
            $vendorInvoiceAmount = round(max(0, (float) ($data['vendor_invoice_amount'] ?? $data['invoice_amount'] ?? 0)), 2);
            $laborCost = $vendorInvoiceAmount;
        }

        $rawParts = is_array($data['parts'] ?? null) ? $data['parts'] : [];
        $parts = [];
        foreach (array_values($rawParts) as $index => $part) {
            if (! is_array($part)) {
                continue;
            }
            $name = $this->assetCleanString($part['part_name'] ?? $part['name'] ?? null);
            if ($name === null) {
                $this->fail('parts.'.$index.'.part_name', 'Part name is required for each part row.');
            }
            $quantity = round(max(0, (float) ($part['quantity'] ?? 1)), 2);
            $unitPrice = round(max(0, (float) ($part['unit_price'] ?? 0)), 2);
            $supplierVendorId = $part['supplier_vendor_id'] ?? null;
            if ($supplierVendorId && (! Str::isUuid((string) $supplierVendorId) || ! Vendor::where('tenant_id', $tenantId)->whereKey($supplierVendorId)->exists())) {
                $this->fail('parts.'.$index.'.supplier_vendor_id', 'Supplier vendor not found.');
            }
            $parts[] = [
                'part_name' => $name,
                'description' => $this->assetCleanString($part['description'] ?? null),
                'part_number' => $this->assetCleanString($part['part_number'] ?? null),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_price' => round($quantity * $unitPrice, 2),
                'supplier_name' => $this->assetCleanString($part['supplier_name'] ?? null),
                'supplier_vendor_id' => $supplierVendorId ?: null,
            ];
        }
        $partsCost = $parts !== []
            ? round(array_sum(array_column($parts, 'total_price')), 2)
            : round(max(0, (float) ($data['parts_cost'] ?? 0)), 2);
        $transportationCost = round(max(0, (float) ($data['transportation_cost'] ?? 0)), 2);
        $otherCost = round(max(0, (float) ($data['other_cost'] ?? 0)), 2);
        $totalCost = round($laborCost + $partsCost + $transportationCost + $otherCost, 2);
        if ($totalCost <= 0) {
            $this->fail('total_cost', 'Total maintenance cost must be greater than zero.');
        }

        $paymentMethod = $this->assetCleanString($data['payment_method'] ?? null) ?? $existing?->payment_method;
        if ($paymentMethod !== null && ! isset(AssetMaintenanceCostRecord::PAYMENT_METHODS[$paymentMethod])) {
            $this->fail('payment_method', 'Payment method is invalid.');
        }
        $paymentDate = isset($data['payment_date']) && $data['payment_date']
            ? Carbon::parse($data['payment_date'])->toDateString()
            : ($existing?->payment_date?->toDateString());
        $departmentId = $data['department_id'] ?? $asset->department_id ?? $existing?->department_id;
        if ($departmentId && (! Str::isUuid((string) $departmentId) || ! Department::where('tenant_id', $tenantId)->whereKey($departmentId)->exists())) {
            $this->fail('department_id', 'Department not found.');
        }
        $costCenter = $this->assetCleanString($data['cost_center'] ?? null)
            ?? $this->assetCleanString($existing?->cost_center)
            ?? ($this->assetCleanString($asset->location) ?? $this->assetCleanString($asset->name_en));

        $reapprovalNeeded = false;
        $reapprovalEstimate = null;
        if ($approvedEstimate && $totalCost > (float) $approvedEstimate->estimated_total + 0.001) {
            $pendingReapproval = AssetMaintenanceCostEstimate::where('tenant_id', $tenantId)
                ->where('request_id', $request->id)
                ->whereIn('status', [AssetMaintenanceCostEstimate::STATUS_PENDING, AssetMaintenanceCostEstimate::STATUS_REAPPROVAL_REQUIRED])
                ->where('estimated_total', '>=', $totalCost)
                ->exists();
            if (! $pendingReapproval) {
                $reapprovalNeeded = true;
            }
        }

        $record = DB::transaction(function () use (
            $tenantId,
            $request,
            $asset,
            $existing,
            $latestEstimate,
            $laborType,
            $internalStaffId,
            $internalHours,
            $internalRate,
            $laborCost,
            $externalVendorId,
            $vendorName,
            $vendorInvoiceNumber,
            $vendorInvoiceAmount,
            $parts,
            $partsCost,
            $transportationCost,
            $otherCost,
            $totalCost,
            $data,
            $paymentMethod,
            $paymentDate,
            $departmentId,
            $costCenter,
            $reapprovalNeeded,
            $approvedEstimate,
            $actor
        ) {
            $this->lockTenant($tenantId);
            $payload = [
                'asset_id' => $asset->id,
                'estimate_id' => $latestEstimate->id,
                'labor_type' => $laborType,
                'internal_staff_user_id' => $internalStaffId,
                'internal_hours' => $internalHours,
                'internal_hourly_rate' => $internalRate,
                'labor_cost' => $laborCost,
                'external_vendor_id' => $externalVendorId,
                'vendor_name' => $vendorName,
                'vendor_invoice_number' => $vendorInvoiceNumber,
                'vendor_invoice_amount' => $vendorInvoiceAmount,
                'parts_cost' => $partsCost,
                'transportation_cost' => $transportationCost,
                'other_cost' => $otherCost,
                'total_cost' => $totalCost,
                'invoice_file_path' => $this->assetCleanString($data['invoice_file_path'] ?? null) ?? $existing?->invoice_file_path,
                'payment_method' => $paymentMethod,
                'payment_date' => $paymentDate,
                'department_id' => $departmentId ?: null,
                'cost_center' => $costCenter,
                'status' => AssetMaintenanceCostRecord::STATUS_DRAFT,
                'notes' => array_key_exists('notes', $data) ? $this->assetCleanString($data['notes']) : $existing?->notes,
                'updated_by' => $actor->id,
            ];
            if ($existing) {
                $existing->update($payload);
                $record = $existing->fresh();
                AssetMaintenancePart::where('tenant_id', $tenantId)->where('cost_record_id', $record->id)->delete();
            } else {
                $record = AssetMaintenanceCostRecord::create($payload + [
                    'tenant_id' => $tenantId,
                    'request_id' => $request->id,
                    'cost_number' => $this->nextMaintenanceCostNumber($tenantId),
                    'created_by' => $actor->id,
                ]);
            }
            foreach ($parts as $part) {
                AssetMaintenancePart::create($part + [
                    'tenant_id' => $tenantId,
                    'cost_record_id' => $record->id,
                    'request_id' => $request->id,
                ]);
            }

            $reapproval=null;
            if ($reapprovalNeeded) {
                $level = $this->approvalLevelFor($totalCost);
                $reapproval = AssetMaintenanceCostEstimate::create([
                    'tenant_id' => $tenantId,
                    'request_id' => $request->id,
                    'estimate_number' => $this->nextMaintenanceEstimateNumber($tenantId),
                    'labor_cost' => $laborCost,
                    'parts_cost' => $partsCost,
                    'transportation_cost' => $transportationCost,
                    'other_cost' => $otherCost,
                    'estimated_total' => $totalCost,
                    'notes' => 'Automatic re-approval estimate: actual cost exceeds approved estimate '.($approvedEstimate?->estimate_number ?? '').'.',
                    'status' => AssetMaintenanceCostEstimate::STATUS_PENDING,
                    'required_approval_level' => $level,
                    'is_emergency_post_approval' => false,
                    'previous_estimate_id' => $approvedEstimate?->id,
                    'is_reapproval' => true,
                    'submitted_by' => $actor->id,
                    'submitted_at' => now(),
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
                AssetMaintenanceCostApproval::create([
                    'tenant_id' => $tenantId,
                    'estimate_id' => $reapproval->id,
                    'request_id' => $request->id,
                    'approval_level' => $level,
                    'amount' => $totalCost,
                    'status' => AssetMaintenanceCostApproval::STATUS_PENDING,
                    'is_reapproval' => true,
                ]);
                $approvedEstimate?->update([
                    'status' => AssetMaintenanceCostEstimate::STATUS_REAPPROVAL_REQUIRED,
                    'updated_by' => $actor->id,
                ]);
                $record->update(['estimate_id' => $reapproval->id]);
            }

            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_cost_recorded', 'asset_maintenance_cost_record', $record->id, $existing ? [
                'total_cost' => (float) $existing->total_cost,
            ] : null, [
                'request_id' => $request->id,
                'cost_number' => $record->cost_number,
                'labor_type' => $laborType,
                'labor_cost' => $laborCost,
                'parts_cost' => $partsCost,
                'transportation_cost' => $transportationCost,
                'other_cost' => $otherCost,
                'total_cost' => $totalCost,
                'reapproval_required' => $reapprovalNeeded,
                'parts_count' => count($parts),
            ]);
            if ($reapprovalNeeded && $reapproval) {
                $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_cost_reapproval_required', 'asset_maintenance_cost_estimate', $reapproval->id, null, [
                    'request_id' => $request->id,
                    'estimate_number' => $reapproval->estimate_number,
                    'estimated_total' => $totalCost,
                    'required_approval_level' => $reapproval->required_approval_level,
                    'previous_estimate_id' => $approvedEstimate?->id,
                ]);
            }

            return $record->fresh();
        });

        $record->load([
            'request:id,request_number,issue_type,asset_id,status',
            'asset:id,asset_code,name_en,location,status,category_id,department_id',
            'asset.category:id,name_en,code',
            'estimate:id,estimate_number,status,estimated_total,required_approval_level,is_reapproval,is_emergency_post_approval',
            'internalStaff:id,name_en,username',
            'externalVendor:id,code,name',
            'department:id,name_en,code',
            'parts',
        ]);

        if ($reapprovalNeeded) {
            $reapprovalEstimate = AssetMaintenanceCostEstimate::where('tenant_id', $tenantId)
                ->where('request_id', $request->id)
                ->where('is_reapproval', true)
                ->where('status', AssetMaintenanceCostEstimate::STATUS_PENDING)
                ->orderByDesc('created_at')
                ->first();
            if ($reapprovalEstimate) {
                $reapprovalEstimate->load(['request.asset', 'approvals', 'submittedBy:id,name_en,username', 'approvedBy:id,name_en,username']);
                $this->notifyReapprovalRequired($tenantId, $reapprovalEstimate, $record);
            }
        }

        return $this->payload($record, true) + [
            'reapproval_required' => $reapprovalNeeded,
            'reapproval_estimate' => $reapprovalEstimate ? $this->estimatePayload($reapprovalEstimate) : null,
        ];
    }

    public function postAccounting(string $tenantId, string $costId, array $data, User $actor): array
    {
        $record = $this->findAssetMaintenanceCostRecord($tenantId, $costId);
        if ($record->status === AssetMaintenanceCostRecord::STATUS_POSTED && $record->accounting_voucher_id) {
            return $this->show($tenantId, $record->id);
        }
        $request = AssetMaintenanceRequest::where('tenant_id', $tenantId)->find($record->request_id);
        $asset = Asset::where('tenant_id', $tenantId)->find($record->asset_id);
        if (! $request || ! $asset) {
            $this->fail('request_id', 'Maintenance request or asset not found.');
        }
        $paymentMethod = $this->assetCleanString($data['payment_method'] ?? null) ?? $record->payment_method;
        if ($paymentMethod === null || ! isset(AssetMaintenanceCostRecord::PAYMENT_METHODS[$paymentMethod])) {
            $this->fail('payment_method', 'Payment method is required to post maintenance cost to accounts.');
        }
        $paymentDate = isset($data['payment_date']) && $data['payment_date']
            ? Carbon::parse($data['payment_date'])->toDateString()
            : ($record->payment_date?->toDateString() ?? now()->toDateString());
        $voucherDate = isset($data['voucher_date']) && $data['voucher_date']
            ? Carbon::parse($data['voucher_date'])->toDateString()
            : $paymentDate;

        $pendingReapproval = AssetMaintenanceCostEstimate::where('tenant_id', $tenantId)
            ->where('request_id', $record->request_id)
            ->where('is_reapproval', true)
            ->whereIn('status', [AssetMaintenanceCostEstimate::STATUS_PENDING, AssetMaintenanceCostEstimate::STATUS_REAPPROVAL_REQUIRED])
            ->exists();
        $emergencyPostApproval = (bool) ($request->is_emergency_repair || $request->urgency_level === AssetMaintenanceRequest::URGENCY_EMERGENCY);
        if ($pendingReapproval && ! $emergencyPostApproval) {
            $this->fail('estimate', 'Re-approval is pending for the increased maintenance cost. Post to accounts after approval.');
        }
        if ($record->total_cost <= 0) {
            $this->fail('total_cost', 'Maintenance cost must be greater than zero before posting.');
        }

        $expenseAccount = $this->ledger->resolveAccount($tenantId, 'maintenance_expense', 'expense');
        $isPayable = $paymentMethod === AssetMaintenanceCostRecord::PAYMENT_ACCOUNTS_PAYABLE;
        $creditAccount = $isPayable
            ? $this->ledger->resolveAccount($tenantId, 'vendor_payable', 'liability')
            : $this->ledger->depositAccountFor($tenantId, $paymentMethod);
        $voucherType = $isPayable ? AccountingVoucher::TYPE_JOURNAL : AccountingVoucher::TYPE_PAYMENT;
        $costCenter = $record->cost_center ?: ($asset->location ?: $asset->name_en);
        $narration = trim(($data['narration'] ?? '') ?: 'Maintenance cost '.$record->cost_number.' - '.$asset->asset_code.' '.$asset->name_en.($request ? ' ('.$request->request_number.')' : ''));

        DB::transaction(function () use ($tenantId, $record, $request, $asset, $paymentMethod, $paymentDate, $voucherDate, $expenseAccount, $creditAccount, $voucherType, $costCenter, $narration, $actor) {
            $this->lockTenant($tenantId);
            $voucher = $this->ledger->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => $voucherType,
                'voucher_date' => $voucherDate,
                'narration' => $narration,
                'module' => 'asset_management',
                'reference_type' => 'asset_maintenance_cost',
                'reference_id' => $record->id,
                'reference_action' => 'post_cost',
                'supporting_document_path' => $record->invoice_file_path,
                'created_by' => $actor->id,
                'entries' => [
                    [
                        'account_id' => $expenseAccount->id,
                        'debit' => (float) $record->total_cost,
                        'credit' => 0,
                        'description' => 'Maintenance expense - '.$asset->asset_code.' ('.($record->cost_center ?? $costCenter).')',
                    ],
                    [
                        'account_id' => $creditAccount->id,
                        'debit' => 0,
                        'credit' => (float) $record->total_cost,
                        'description' => 'Maintenance cost '.$record->cost_number.' - '.($paymentMethod === AssetMaintenanceCostRecord::PAYMENT_ACCOUNTS_PAYABLE ? 'Accounts payable' : 'Paid via '.$paymentMethod),
                    ],
                ],
            ]);
            $record->update([
                'payment_method' => $paymentMethod,
                'payment_date' => $paymentDate,
                'status' => AssetMaintenanceCostRecord::STATUS_POSTED,
                'accounting_voucher_id' => $voucher->id,
                'posted_at' => now(),
                'posted_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_cost_posted', 'asset_maintenance_cost_record', $record->id, [
                'status' => AssetMaintenanceCostRecord::STATUS_DRAFT,
            ], [
                'status' => AssetMaintenanceCostRecord::STATUS_POSTED,
                'cost_number' => $record->cost_number,
                'total_cost' => (float) $record->total_cost,
                'payment_method' => $paymentMethod,
                'payment_date' => $paymentDate,
                'voucher_id' => $voucher->id,
                'voucher_number' => $voucher->voucher_number,
                'voucher_type' => $voucherType,
                'expense_account_id' => $expenseAccount->id,
                'credit_account_id' => $creditAccount->id,
                'cost_center' => $costCenter,
            ]);
        });

        return $this->show($tenantId, $record->id);
    }

    public function analytics(string $tenantId, array $filters = []): array
    {
        $year = isset($filters['year']) && $filters['year'] !== '' ? (int) $filters['year'] : (int) now()->year;
        $monthlyYear = $year;

        $costQuery = AssetMaintenanceCostRecord::where('tenant_id', $tenantId);
        if (! empty($filters['date_from'])) {
            $costQuery->whereDate('payment_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $costQuery->whereDate('payment_date', '<=', (string) $filters['date_to']);
        }
        $totalCost = round((float) (clone $costQuery)->sum('total_cost'), 2);
        $recordsCount = (int) (clone $costQuery)->count();
        $postedCost = round((float) (clone $costQuery)->where('status', AssetMaintenanceCostRecord::STATUS_POSTED)->sum('total_cost'), 2);

        // Lifetime cost per asset
        $lifetimeRows = DB::table('asset_maintenance_cost_records as c')
            ->join('assets as a', function ($join) use ($tenantId) {
                $join->on('a.id', '=', 'c.asset_id')
                    ->where('a.tenant_id', '=', $tenantId);
            })
            ->where('c.tenant_id', $tenantId)
            ->groupBy('c.asset_id', 'a.asset_code', 'a.name_en', 'a.category_id', 'a.purchase_date', 'a.purchase_price', 'a.current_book_value', 'a.status')
            ->selectRaw('c.asset_id, a.asset_code, a.name_en as asset_name, a.category_id, a.purchase_date, a.purchase_price, a.current_book_value, a.status, SUM(c.total_cost) as lifetime_cost, COUNT(c.id) as maintenance_count, MAX(c.payment_date) as last_cost_date')
            ->orderByDesc('lifetime_cost')
            ->limit(100)
            ->get();

        $categoryNames = AssetCategory::where('tenant_id', $tenantId)->pluck('name_en', 'id');
        $lifetime = [];
        $highMaintenance = [];
        foreach ($lifetimeRows as $row) {
            $lifetimeCost = round((float) $row->lifetime_cost, 2);
            $purchasePrice = (float) ($row->purchase_price ?? 0);
            $currentBookValue = (float) ($row->current_book_value ?? 0);
            $referenceValue = $purchasePrice > 0 ? $purchasePrice : $currentBookValue;
            $ratio = $referenceValue > 0 ? round(($lifetimeCost / $referenceValue) * 100, 2) : null;
            $flag = $referenceValue > 0 && $lifetimeCost > ($referenceValue * 0.30);
            $item = [
                'asset_id' => $row->asset_id,
                'asset_code' => $row->asset_code,
                'asset_name' => $row->asset_name,
                'category_id' => $row->category_id,
                'category_name' => $categoryNames[$row->category_id] ?? null,
                'asset_status' => $row->status,
                'purchase_date' => $row->purchase_date ? Carbon::parse($row->purchase_date)->toDateString() : null,
                'purchase_price' => round($purchasePrice, 2),
                'current_book_value' => round($currentBookValue, 2),
                'lifetime_cost' => $lifetimeCost,
                'maintenance_count' => (int) $row->maintenance_count,
                'last_cost_date' => $row->last_cost_date ? Carbon::parse($row->last_cost_date)->toDateString() : null,
                'cost_to_value_percent' => $ratio,
                'high_maintenance_flag' => $flag,
                'replacement_recommendation' => $flag ? 'Maintenance cost exceeds 30% of asset value - evaluate replacement.' : null,
            ];
            $lifetime[] = $item;
            if ($flag) {
                $highMaintenance[] = $item;
            }
        }

        // Category breakdown
        $categoryRows = DB::table('asset_maintenance_cost_records as c')
            ->join('assets as a', function ($join) use ($tenantId) {
                $join->on('a.id', '=', 'c.asset_id')
                    ->where('a.tenant_id', '=', $tenantId);
            })
            ->leftJoin('asset_categories as cat', function ($join) use ($tenantId) {
                $join->on('cat.id', '=', 'a.category_id')
                    ->where('cat.tenant_id', '=', $tenantId);
            })
            ->where('c.tenant_id', $tenantId)
            ->groupBy('a.category_id', 'cat.name_en', 'cat.code')
            ->selectRaw('a.category_id, cat.name_en as category_name, cat.code as category_code, SUM(c.total_cost) as total_cost, COUNT(c.id) as records_count')
            ->orderByDesc('total_cost')
            ->get()
            ->map(fn ($row) => [
                'category_id' => $row->category_id,
                'category_name' => $row->category_name ?? 'Uncategorized',
                'category_code' => $row->category_code,
                'total_cost' => round((float) $row->total_cost, 2),
                'records_count' => (int) $row->records_count,
                'share_percent' => $totalCost > 0 ? round(((float) $row->total_cost / $totalCost) * 100, 2) : 0.0,
            ])->values()->all();

        // Monthly trend for selected year (12 months)
        $monthlyRaw = AssetMaintenanceCostRecord::where('tenant_id', $tenantId)
            ->whereRaw('EXTRACT(YEAR FROM COALESCE(payment_date, CAST(created_at AS date))) = ?', [$monthlyYear])
            ->selectRaw('EXTRACT(MONTH FROM COALESCE(payment_date, CAST(created_at AS date))) as month_no, SUM(total_cost) as total_cost, COUNT(*) as records_count')
            ->groupByRaw('EXTRACT(MONTH FROM COALESCE(payment_date, CAST(created_at AS date)))')
            ->orderBy('month_no')
            ->get()
            ->keyBy(fn ($row) => (int) $row->month_no);
        $monthlyTrend = [];
        for ($m = 1; $m <= 12; $m++) {
            $row = $monthlyRaw->get($m);
            $monthlyTrend[] = [
                'month' => $m,
                'label' => Carbon::create($monthlyYear, $m, 1)->format('M'),
                'total_cost' => round((float) ($row->total_cost ?? 0), 2),
                'records_count' => (int) ($row->records_count ?? 0),
            ];
        }

        // Annual trend
        $annualTrend = AssetMaintenanceCostRecord::where('tenant_id', $tenantId)
            ->selectRaw('EXTRACT(YEAR FROM COALESCE(payment_date, CAST(created_at AS date))) as year_no, SUM(total_cost) as total_cost, COUNT(*) as records_count')
            ->groupByRaw('EXTRACT(YEAR FROM COALESCE(payment_date, CAST(created_at AS date)))')
            ->orderBy('year_no')
            ->get()
            ->map(fn ($row) => [
                'year' => (int) $row->year_no,
                'total_cost' => round((float) $row->total_cost, 2),
                'records_count' => (int) $row->records_count,
            ])->values()->all();

        // Cost vs age
        $now = now();
        $costByAsset = DB::table('asset_maintenance_cost_records as c')
            ->where('c.tenant_id', $tenantId)
            ->groupBy('c.asset_id')
            ->selectRaw('c.asset_id, SUM(c.total_cost) as total_cost, COUNT(c.id) as maintenance_count')
            ->pluck('total_cost', 'asset_id');
        $assets = Asset::where('tenant_id', $tenantId)
            ->whereNotNull('purchase_date')
            ->orderBy('purchase_date')
            ->get(['id', 'asset_code', 'name_en', 'purchase_date', 'purchase_price', 'current_book_value', 'category_id', 'status']);
        $costVsAge = [];
        foreach ($assets as $asset) {
            $lifetimeCost = round((float) ($costByAsset[$asset->id] ?? 0), 2);
            $ageYears = $asset->purchase_date ? round(max(0, $asset->purchase_date->diffInDays($now) / 365), 2) : 0.0;
            $costVsAge[] = [
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'asset_name' => $asset->name_en,
                'purchase_date' => $asset->purchase_date?->toDateString(),
                'age_years' => $ageYears,
                'purchase_price' => (float) $asset->purchase_price,
                'lifetime_cost' => $lifetimeCost,
                'maintenance_count' => (int) ($costByAsset[$asset->id] ?? 0),
                'average_annual_cost' => $ageYears > 0 ? round($lifetimeCost / $ageYears, 2) : $lifetimeCost,
                'cost_to_value_percent' => (float) $asset->purchase_price > 0 ? round(($lifetimeCost / (float) $asset->purchase_price) * 100, 2) : null,
            ];
        }
        usort($costVsAge, fn ($a, $b) => [$b['lifetime_cost'], $b['age_years']] <=> [$a['lifetime_cost'], $a['age_years']]);
        $costVsAge = array_slice($costVsAge, 0, 50);

        // Budget vs actual (maintenance_expense account mapping, fiscal year)
        $expenseAccountId = null;
        $budgetRows = [];
        try {
            $expenseAccountId = $this->ledger->resolveAccount($tenantId, 'maintenance_expense', 'expense')->id;
        } catch (\Throwable) {
            $expenseAccountId = null;
        }
        if ($expenseAccountId) {
            $budgets = AccountingBudget::where('tenant_id', $tenantId)
                ->where('fiscal_year', $year)
                ->whereIn('status', [AccountingBudget::STATUS_APPROVED, AccountingBudget::STATUS_LOCKED, AccountingBudget::STATUS_CONSOLIDATED])
                ->get();
            foreach ($budgets as $budget) {
                $items = AccountingBudgetItem::where('tenant_id', $tenantId)
                    ->where('budget_id', $budget->id)
                    ->where('line_type', AccountingBudgetItem::LINE_EXPENSE)
                    ->where('account_id', $expenseAccountId)
                    ->get();
                $budgetAmount = round((float) $items->sum('annual_amount'), 2);
                $budgetIdsForScope = $items->pluck('id')->all();
                $actual = 0.0;
                if ($budgetAmount > 0) {
                    $actualQuery = AssetMaintenanceCostRecord::where('tenant_id', $tenantId)
                        ->whereRaw('EXTRACT(YEAR FROM COALESCE(payment_date, CAST(created_at AS date))) = ?', [$year]);
                    if ($budget->department_id) {
                        $actualQuery->where('department_id', $budget->department_id);
                    }
                    $actual = round((float) $actualQuery->sum('total_cost'), 2);
                }
                $budgetRows[] = [
                    'budget_id' => $budget->id,
                    'budget_title' => $budget->title,
                    'fiscal_year' => (int) $budget->fiscal_year,
                    'department_id' => $budget->department_id,
                    'department_name' => $budget->department_name,
                    'cost_center' => $budget->cost_center,
                    'budget_status' => $budget->status,
                    'budget_amount' => $budgetAmount,
                    'actual_cost' => $actual,
                    'variance' => round($budgetAmount - $actual, 2),
                    'utilization_percent' => $budgetAmount > 0 ? round(($actual / $budgetAmount) * 100, 2) : null,
                    'is_over_budget' => $budgetAmount > 0 && $actual > $budgetAmount,
                    'budget_item_ids' => $budgetIdsForScope,
                ];
            }
        }

        $highFlagCount = count($highMaintenance);
        $assetsCount = Asset::where('tenant_id', $tenantId)->count();

        return [
            'as_of' => now()->toIso8601String(),
            'filters' => ['year' => $year, 'date_from' => $filters['date_from'] ?? null, 'date_to' => $filters['date_to'] ?? null],
            'summary' => [
                'total_cost' => $totalCost,
                'posted_cost' => $postedCost,
                'draft_cost' => round(max(0, $totalCost - $postedCost), 2),
                'records_count' => $recordsCount,
                'assets_with_cost' => count($lifetime),
                'total_assets' => (int) $assetsCount,
                'high_maintenance_count' => $highFlagCount,
                'high_maintenance_threshold_percent' => 30,
            ],
            'asset_lifetime' => $lifetime,
            'high_maintenance_assets' => $highMaintenance,
            'category_breakdown' => $categoryRows,
            'monthly_trend' => $monthlyTrend,
            'annual_trend' => $annualTrend,
            'cost_vs_age' => $costVsAge,
            'budget_vs_actual' => $budgetRows,
        ];
    }

    public function expenseReport(string $tenantId, array $filters = []): array
    {
        $query = AssetMaintenanceCostRecord::where('asset_maintenance_cost_records.tenant_id', $tenantId)
            ->join('assets', function ($join) use ($tenantId) {
                $join->on('assets.id', '=', 'asset_maintenance_cost_records.asset_id')
                    ->where('assets.tenant_id', '=', $tenantId);
            })
            ->leftJoin('asset_categories', function ($join) use ($tenantId) {
                $join->on('asset_categories.id', '=', 'assets.category_id')
                    ->where('asset_categories.tenant_id', '=', $tenantId);
            });
        if (! empty($filters['date_from'])) {
            $query->whereDate('asset_maintenance_cost_records.payment_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('asset_maintenance_cost_records.payment_date', '<=', (string) $filters['date_to']);
        }
        if (! empty($filters['category_id'])) {
            $categoryIds = $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id']);
            $query->whereIn('assets.category_id', $categoryIds);
        }
        if (! empty($filters['asset_id'])) {
            $query->where('assets.id', (string) $filters['asset_id']);
        }
        if (! empty($filters['payment_method'])) {
            $query->where('asset_maintenance_cost_records.payment_method', (string) $filters['payment_method']);
        }
        if (! empty($filters['status'])) {
            $query->where('asset_maintenance_cost_records.status', (string) $filters['status']);
        }

        $totals = (clone $query)->selectRaw('COUNT(asset_maintenance_cost_records.id) as records_count, COALESCE(SUM(asset_maintenance_cost_records.total_cost), 0) as total_cost, COALESCE(SUM(asset_maintenance_cost_records.labor_cost), 0) as labor_cost, COALESCE(SUM(asset_maintenance_cost_records.parts_cost), 0) as parts_cost, COALESCE(SUM(asset_maintenance_cost_records.transportation_cost), 0) as transportation_cost, COALESCE(SUM(asset_maintenance_cost_records.other_cost), 0) as other_cost')->first();

        $byCategory = (clone $query)
            ->groupBy('assets.category_id', 'asset_categories.name_en', 'asset_categories.code')
            ->selectRaw('assets.category_id as category_id, asset_categories.name_en as category_name, asset_categories.code as category_code, COUNT(asset_maintenance_cost_records.id) as records_count, COALESCE(SUM(asset_maintenance_cost_records.total_cost), 0) as total_cost, COALESCE(SUM(asset_maintenance_cost_records.labor_cost), 0) as labor_cost, COALESCE(SUM(asset_maintenance_cost_records.parts_cost), 0) as parts_cost, COALESCE(SUM(asset_maintenance_cost_records.transportation_cost), 0) as transportation_cost, COALESCE(SUM(asset_maintenance_cost_records.other_cost), 0) as other_cost')
            ->orderByDesc('total_cost')
            ->get()
            ->map(fn ($row) => [
                'category_id' => $row->category_id,
                'category_name' => $row->category_name ?? 'Uncategorized',
                'category_code' => $row->category_code,
                'records_count' => (int) $row->records_count,
                'total_cost' => round((float) $row->total_cost, 2),
                'labor_cost' => round((float) $row->labor_cost, 2),
                'parts_cost' => round((float) $row->parts_cost, 2),
                'transportation_cost' => round((float) $row->transportation_cost, 2),
                'other_cost' => round((float) $row->other_cost, 2),
            ])->values()->all();

        $byAsset = (clone $query)
            ->groupBy('assets.id', 'assets.asset_code', 'assets.name_en', 'assets.location', 'assets.department_id')
            ->selectRaw('assets.id as asset_id, assets.asset_code, assets.name_en as asset_name, assets.location, assets.department_id, COUNT(asset_maintenance_cost_records.id) as records_count, COALESCE(SUM(asset_maintenance_cost_records.total_cost), 0) as total_cost')
            ->orderByDesc('total_cost')
            ->limit(100)
            ->get()
            ->map(fn ($row) => [
                'asset_id' => $row->asset_id,
                'asset_code' => $row->asset_code,
                'asset_name' => $row->asset_name,
                'location' => $row->location,
                'cost_center' => $row->location ?: $row->asset_name,
                'records_count' => (int) $row->records_count,
                'total_cost' => round((float) $row->total_cost, 2),
            ])->values()->all();

        $byPaymentMethod = (clone $query)
            ->groupBy('asset_maintenance_cost_records.payment_method')
            ->selectRaw('asset_maintenance_cost_records.payment_method, COUNT(asset_maintenance_cost_records.id) as records_count, COALESCE(SUM(asset_maintenance_cost_records.total_cost), 0) as total_cost')
            ->orderByDesc('total_cost')
            ->get()
            ->map(fn ($row) => [
                'payment_method' => $row->payment_method,
                'payment_method_label' => AssetMaintenanceCostRecord::PAYMENT_METHODS[$row->payment_method] ?? ($row->payment_method ?? 'Not set'),
                'records_count' => (int) $row->records_count,
                'total_cost' => round((float) $row->total_cost, 2),
            ])->values()->all();

        $byCostCenter = (clone $query)
            ->groupBy('asset_maintenance_cost_records.cost_center')
            ->selectRaw('asset_maintenance_cost_records.cost_center, COUNT(asset_maintenance_cost_records.id) as records_count, COALESCE(SUM(asset_maintenance_cost_records.total_cost), 0) as total_cost')
            ->orderByDesc('total_cost')
            ->get()
            ->map(fn ($row) => [
                'cost_center' => $row->cost_center ?? 'Unassigned',
                'records_count' => (int) $row->records_count,
                'total_cost' => round((float) $row->total_cost, 2),
            ])->values()->all();

        $lineItems = (clone $query)
            ->orderByDesc('asset_maintenance_cost_records.created_at')
            ->limit(500)
            ->get([
                'asset_maintenance_cost_records.id',
                'asset_maintenance_cost_records.cost_number',
                'asset_maintenance_cost_records.request_id',
                'asset_maintenance_cost_records.asset_id',
                'asset_maintenance_cost_records.total_cost',
                'asset_maintenance_cost_records.labor_cost',
                'asset_maintenance_cost_records.parts_cost',
                'asset_maintenance_cost_records.transportation_cost',
                'asset_maintenance_cost_records.other_cost',
                'asset_maintenance_cost_records.payment_method',
                'asset_maintenance_cost_records.payment_date',
                'asset_maintenance_cost_records.cost_center',
                'asset_maintenance_cost_records.status',
                'assets.asset_code',
                'assets.name_en as asset_name',
                'asset_categories.name_en as category_name',
            ])
            ->map(fn ($row) => [
                'id' => $row->id,
                'cost_number' => $row->cost_number,
                'request_id' => $row->request_id,
                'asset_id' => $row->asset_id,
                'asset_code' => $row->asset_code,
                'asset_name' => $row->asset_name,
                'category_name' => $row->category_name,
                'total_cost' => round((float) $row->total_cost, 2),
                'labor_cost' => round((float) $row->labor_cost, 2),
                'parts_cost' => round((float) $row->parts_cost, 2),
                'transportation_cost' => round((float) $row->transportation_cost, 2),
                'other_cost' => round((float) $row->other_cost, 2),
                'payment_method' => $row->payment_method,
                'payment_method_label' => AssetMaintenanceCostRecord::PAYMENT_METHODS[$row->payment_method] ?? $row->payment_method,
                'payment_date' => $row->payment_date ? Carbon::parse($row->payment_date)->toDateString() : null,
                'cost_center' => $row->cost_center,
                'status' => $row->status,
                'status_label' => AssetMaintenanceCostRecord::STATUSES[$row->status] ?? $row->status,
            ])->values()->all();

        return [
            'filters' => [
                'date_from' => $filters['date_from'] ?? null,
                'date_to' => $filters['date_to'] ?? null,
                'category_id' => $filters['category_id'] ?? null,
                'asset_id' => $filters['asset_id'] ?? null,
                'payment_method' => $filters['payment_method'] ?? null,
                'status' => $filters['status'] ?? null,
            ],
            'summary' => [
                'records_count' => (int) ($totals->records_count ?? 0),
                'total_cost' => round((float) ($totals->total_cost ?? 0), 2),
                'labor_cost' => round((float) ($totals->labor_cost ?? 0), 2),
                'parts_cost' => round((float) ($totals->parts_cost ?? 0), 2),
                'transportation_cost' => round((float) ($totals->transportation_cost ?? 0), 2),
                'other_cost' => round((float) ($totals->other_cost ?? 0), 2),
            ],
            'by_category' => $byCategory,
            'by_asset' => $byAsset,
            'by_payment_method' => $byPaymentMethod,
            'by_cost_center' => $byCostCenter,
            'line_items' => $lineItems,
        ];
    }

    public function estimatePayload(AssetMaintenanceCostEstimate $estimate, bool $detail = false): array
    {
        $request = $estimate->relationLoaded('request') ? $estimate->request : null;
        $asset = $request && $request->relationLoaded('asset') ? $request->asset : null;
        $previous = $estimate->relationLoaded('previousEstimate') ? $estimate->previousEstimate : null;
        $payload = [
            'id' => $estimate->id,
            'request_id' => $estimate->request_id,
            'request_number' => $request?->request_number,
            'asset_id' => $request?->asset_id,
            'asset_code' => $asset?->asset_code,
            'asset_name' => $asset?->name_en,
            'estimate_number' => $estimate->estimate_number,
            'labor_cost' => (float) $estimate->labor_cost,
            'parts_cost' => (float) $estimate->parts_cost,
            'transportation_cost' => (float) $estimate->transportation_cost,
            'other_cost' => (float) $estimate->other_cost,
            'estimated_total' => (float) $estimate->estimated_total,
            'notes' => $estimate->notes,
            'status' => $estimate->status,
            'status_label' => AssetMaintenanceCostEstimate::STATUSES[$estimate->status] ?? $estimate->status,
            'required_approval_level' => $estimate->required_approval_level,
            'required_approval_level_label' => AssetMaintenanceCostEstimate::APPROVAL_LEVELS[$estimate->required_approval_level] ?? $estimate->required_approval_level,
            'is_emergency_post_approval' => (bool) $estimate->is_emergency_post_approval,
            'previous_estimate_id' => $estimate->previous_estimate_id,
            'previous_estimate' => $previous ? [
                'id' => $previous->id,
                'estimate_number' => $previous->estimate_number,
                'estimated_total' => (float) $previous->estimated_total,
                'status' => $previous->status,
            ] : null,
            'is_reapproval' => (bool) $estimate->is_reapproval,
            'submitted_by' => $estimate->submitted_by,
            'submitted_by_name' => $estimate->relationLoaded('submittedBy') && $estimate->submittedBy ? $this->assetUserName($estimate->submittedBy) : null,
            'submitted_at' => $estimate->submitted_at?->toIso8601String(),
            'approved_by' => $estimate->approved_by,
            'approved_by_name' => $estimate->relationLoaded('approvedBy') && $estimate->approvedBy ? $this->assetUserName($estimate->approvedBy) : null,
            'approved_at' => $estimate->approved_at?->toIso8601String(),
            'rejection_reason' => $estimate->rejection_reason,
            'created_at' => $estimate->created_at?->toIso8601String(),
        ];
        if ($detail) {
            $payload['approvals'] = $estimate->relationLoaded('approvals')
                ? $estimate->approvals->map(fn (AssetMaintenanceCostApproval $a) => [
                    'id' => $a->id,
                    'approval_level' => $a->approval_level,
                    'approval_level_label' => AssetMaintenanceCostEstimate::APPROVAL_LEVELS[$a->approval_level] ?? $a->approval_level,
                    'amount' => (float) $a->amount,
                    'status' => $a->status,
                    'is_reapproval' => (bool) $a->is_reapproval,
                    'approved_by' => $a->approved_by,
                    'approved_at' => $a->approved_at?->toIso8601String(),
                    'comments' => $a->comments,
                    'created_at' => $a->created_at?->toIso8601String(),
                ])->values()->all()
                : [];
        }

        return $payload;
    }

    public function payload(AssetMaintenanceCostRecord $record, bool $detail = false): array
    {
        $request = $record->relationLoaded('request') ? $record->request : null;
        $asset = $record->relationLoaded('asset') ? $record->asset : null;
        $category = $asset && $asset->relationLoaded('category') ? $asset->category : null;
        $estimate = $record->relationLoaded('estimate') ? $record->estimate : null;
        $staff = $record->relationLoaded('internalStaff') ? $record->internalStaff : null;
        $vendor = $record->relationLoaded('externalVendor') ? $record->externalVendor : null;
        $department = $record->relationLoaded('department') ? $record->department : null;

        $payload = [
            'id' => $record->id,
            'cost_number' => $record->cost_number,
            'request_id' => $record->request_id,
            'request_number' => $request?->request_number,
            'asset_id' => $record->asset_id,
            'asset_code' => $asset?->asset_code,
            'asset_name' => $asset?->name_en,
            'asset_location' => $asset?->location,
            'asset_status' => $asset?->status,
            'category_id' => $asset?->category_id,
            'category_name' => $category?->name_en,
            'estimate_id' => $record->estimate_id,
            'estimate' => $estimate ? [
                'id' => $estimate->id,
                'estimate_number' => $estimate->estimate_number,
                'estimated_total' => (float) $estimate->estimated_total,
                'status' => $estimate->status,
                'status_label' => AssetMaintenanceCostEstimate::STATUSES[$estimate->status] ?? $estimate->status,
                'required_approval_level' => $estimate->required_approval_level,
                'is_reapproval' => (bool) $estimate->is_reapproval,
            ] : null,
            'labor_type' => $record->labor_type,
            'labor_type_label' => AssetMaintenanceCostRecord::LABOR_TYPES[$record->labor_type] ?? $record->labor_type,
            'internal_staff_user_id' => $record->internal_staff_user_id,
            'internal_staff_name' => $staff ? $this->assetUserName($staff) : null,
            'internal_hours' => (float) $record->internal_hours,
            'internal_hourly_rate' => (float) $record->internal_hourly_rate,
            'labor_cost' => (float) $record->labor_cost,
            'external_vendor_id' => $record->external_vendor_id,
            'vendor_name' => $record->vendor_name ?? $vendor?->name,
            'vendor_invoice_number' => $record->vendor_invoice_number,
            'vendor_invoice_amount' => (float) $record->vendor_invoice_amount,
            'parts_cost' => (float) $record->parts_cost,
            'transportation_cost' => (float) $record->transportation_cost,
            'other_cost' => (float) $record->other_cost,
            'total_cost' => (float) $record->total_cost,
            'invoice_file_path' => $record->invoice_file_path,
            'payment_method' => $record->payment_method,
            'payment_method_label' => AssetMaintenanceCostRecord::PAYMENT_METHODS[$record->payment_method] ?? $record->payment_method,
            'payment_date' => $record->payment_date?->toDateString(),
            'department_id' => $record->department_id,
            'department_name' => $department?->name_en,
            'cost_center' => $record->cost_center,
            'status' => $record->status,
            'status_label' => AssetMaintenanceCostRecord::STATUSES[$record->status] ?? $record->status,
            'accounting_voucher_id' => $record->accounting_voucher_id,
            'posted_at' => $record->posted_at?->toIso8601String(),
            'posted_by' => $record->posted_by,
            'notes' => $record->notes,
            'parts_count' => $record->relationLoaded('parts') ? $record->parts->count() : (int) ($record->parts_count ?? 0),
            'parts' => $record->relationLoaded('parts')
                ? $record->parts->map(fn (AssetMaintenancePart $p) => [
                    'id' => $p->id,
                    'part_name' => $p->part_name,
                    'description' => $p->description,
                    'part_number' => $p->part_number,
                    'quantity' => (float) $p->quantity,
                    'unit_price' => (float) $p->unit_price,
                    'total_price' => (float) $p->total_price,
                    'supplier_name' => $p->supplier_name,
                    'supplier_vendor_id' => $p->supplier_vendor_id,
                ])->values()->all()
                : [],
            'created_at' => $record->created_at?->toIso8601String(),
            'updated_at' => $record->updated_at?->toIso8601String(),
        ];
        if ($detail && $request) {
            $payload['request'] = [
                'id' => $request->id,
                'request_number' => $request->request_number,
                'issue_type' => $request->issue_type,
                'issue_type_label' => AssetMaintenanceRequest::ISSUE_TYPES[$request->issue_type] ?? $request->issue_type,
                'issue_description' => $request->issue_description,
                'status' => $request->status,
                'status_label' => AssetMaintenanceRequest::STATUSES[$request->status] ?? $request->status,
                'request_type' => $request->request_type,
                'urgency_level' => $request->urgency_level,
                'urgency_label' => AssetMaintenanceRequest::URGENCIES[$request->urgency_level] ?? $request->urgency_level,
                'is_emergency_repair' => (bool) $request->is_emergency_repair,
                'assigned_name' => $request->assigned_name,
            ];
        }

        return $payload;
    }

    public function approvalLevelFor(float $total): string
    {
        if ($total <= AssetMaintenanceCostEstimate::THRESHOLD_MAINTENANCE_HEAD_MAX) {
            return AssetMaintenanceCostEstimate::LEVEL_MAINTENANCE_HEAD;
        }
        if ($total <= AssetMaintenanceCostEstimate::THRESHOLD_ADMIN_MAX) {
            return AssetMaintenanceCostEstimate::LEVEL_ADMIN;
        }

        return AssetMaintenanceCostEstimate::LEVEL_PRINCIPAL;
    }

    public function canApproveLevel(User $user, string $level): bool
    {
        $hasRole = fn (array $slugs): bool => $user->roles()->whereIn('slug', $slugs)->exists();
        if (in_array($user->user_type, ['super_admin', 'tenant_admin'], true)) {
            return true;
        }
        $isAssetAdmin = in_array($user->user_type, ['admin'], true)
            || $hasRole(['super_admin', 'tenant_admin', 'school_admin', 'principal', 'vice_principal', 'admin']);
        if ($level === AssetMaintenanceCostEstimate::LEVEL_PRINCIPAL) {
            return in_array($user->user_type, ['admin'], true)
                || $hasRole(['principal', 'super_admin', 'tenant_admin']);
        }
        if ($level === AssetMaintenanceCostEstimate::LEVEL_ADMIN) {
            return $isAssetAdmin
                || $hasRole(['school_admin', 'admin', 'principal', 'vice_principal']);
        }
        $canManageAssets = $isAssetAdmin
            || in_array($user->user_type, ['staff', 'teacher', 'accountant', 'hr_manager', 'librarian'], true)
            || $hasRole(['accountant', 'accounts_officer', 'store_keeper', 'librarian', 'lab_assistant', 'it_admin', 'teacher', 'staff']);

        return $canManageAssets
            && ($isAssetAdmin || $hasRole(['maintenance_head', 'store_keeper', 'it_admin']));
    }

    protected function notifyEstimateSubmitted(string $tenantId, AssetMaintenanceCostEstimate $estimate, AssetMaintenanceRequest $request): void
    {
        $event = $estimate->is_reapproval ? 'asset.maintenance_cost_reapproval_required' : 'asset.maintenance_cost_approval_required';
        $asset = $request->relationLoaded('asset') ? $request->asset : Asset::where('tenant_id', $tenantId)->find($request->asset_id);
        $variables = [
            'asset_name' => $asset?->name_en ?? '',
            'asset_code' => $asset?->asset_code ?? '',
            'request_number' => $request->request_number,
            'estimate_number' => $estimate->estimate_number,
            'estimated_total' => number_format((float) $estimate->estimated_total, 2, '.', ''),
            'required_approval_level' => AssetMaintenanceCostEstimate::APPROVAL_LEVELS[$estimate->required_approval_level] ?? $estimate->required_approval_level,
            'message' => ($estimate->is_reapproval ? 'Re-approval required for cost estimate ' : 'Cost estimate submitted for approval: ').$estimate->estimate_number.'.',
            'school_name' => $this->schoolCodeForTenant($tenantId),
            'date' => now()->toDateString(),
        ];
        try {
            app(NotificationEngine::class)->trigger($tenantId, $event, $variables);
        } catch (\Throwable) {
            // Notification failures must never block cost workflows.
        }
    }

    protected function notifyEstimateApproved(string $tenantId, AssetMaintenanceCostEstimate $estimate): void
    {
        $request = $estimate->relationLoaded('request') ? $estimate->request : AssetMaintenanceRequest::where('tenant_id', $tenantId)->find($estimate->request_id);
        $asset = $request && $request->relationLoaded('asset') ? $request->asset : ($request ? Asset::where('tenant_id', $tenantId)->find($request->asset_id) : null);
        $variables = [
            'asset_name' => $asset?->name_en ?? '',
            'asset_code' => $asset?->asset_code ?? '',
            'request_number' => $request?->request_number ?? '',
            'estimate_number' => $estimate->estimate_number,
            'estimated_total' => number_format((float) $estimate->estimated_total, 2, '.', ''),
            'required_approval_level' => AssetMaintenanceCostEstimate::APPROVAL_LEVELS[$estimate->required_approval_level] ?? $estimate->required_approval_level,
            'message' => 'Cost estimate '.$estimate->estimate_number.' approved.',
            'school_name' => $this->schoolCodeForTenant($tenantId),
            'date' => now()->toDateString(),
        ];
        try {
            $context = $estimate->submitted_by ? ['user_ids' => [$estimate->submitted_by]] : [];
            app(NotificationEngine::class)->trigger($tenantId, 'asset.maintenance_cost_approved', $variables, $context);
        } catch (\Throwable) {
            // Notification failures must never block cost workflows.
        }
    }

    protected function notifyReapprovalRequired(string $tenantId, AssetMaintenanceCostEstimate $estimate, AssetMaintenanceCostRecord $record): void
    {
        $request = $estimate->relationLoaded('request') ? $estimate->request : AssetMaintenanceRequest::where('tenant_id', $tenantId)->find($estimate->request_id);
        $asset = $request && $request->relationLoaded('asset') ? $request->asset : ($request ? Asset::where('tenant_id', $tenantId)->find($request->asset_id) : null);
        $variables = [
            'asset_name' => $asset?->name_en ?? '',
            'asset_code' => $asset?->asset_code ?? '',
            'request_number' => $request?->request_number ?? '',
            'estimate_number' => $estimate->estimate_number,
            'estimated_total' => number_format((float) $estimate->estimated_total, 2, '.', ''),
            'actual_total' => number_format((float) $record->total_cost, 2, '.', ''),
            'required_approval_level' => AssetMaintenanceCostEstimate::APPROVAL_LEVELS[$estimate->required_approval_level] ?? $estimate->required_approval_level,
            'message' => 'Re-approval required: actual cost '.$record->cost_number.' exceeds the approved estimate.',
            'school_name' => $this->schoolCodeForTenant($tenantId),
            'date' => now()->toDateString(),
        ];
        try {
            app(NotificationEngine::class)->trigger($tenantId, 'asset.maintenance_cost_reapproval_required', $variables);
        } catch (\Throwable) {
            // Notification failures must never block cost workflows.
        }
    }
}
