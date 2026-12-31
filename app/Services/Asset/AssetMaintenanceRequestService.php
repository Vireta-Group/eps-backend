<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetAllocation;
use App\Models\AssetCategory;
use App\Models\AssetDowntimeRecord;
use App\Models\AssetMaintenanceAssignmentRule;
use App\Models\AssetMaintenanceCostRecord;
use App\Models\AssetMaintenanceRequest;
use App\Models\AssetMaintenanceUpdate;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Asset\Concerns\AssetHelpers;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssetMaintenanceRequestService
{
    use AssetHelpers;

    public function __construct(protected AssetMaintenanceScheduleService $schedules)
    {
    }

    public function meta(string $tenantId): array
    {
        $base = AssetMaintenanceRequest::where('tenant_id', $tenantId);
        $statusCounts = (clone $base)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $urgencyCounts = (clone $base)->selectRaw('urgency_level, COUNT(*) as total')->groupBy('urgency_level')->pluck('total', 'urgency_level');

        return [
            'feature' => 'Asset Maintenance Requests & Work Orders',
            'request_types' => $this->keyOptions(AssetMaintenanceRequest::REQUEST_TYPES),
            'sources' => $this->keyOptions(AssetMaintenanceRequest::SOURCES),
            'issue_types' => $this->keyOptions(AssetMaintenanceRequest::ISSUE_TYPES),
            'urgencies' => $this->keyOptions(AssetMaintenanceRequest::URGENCIES),
            'statuses' => $this->keyOptions(AssetMaintenanceRequest::STATUSES),
            'status_flow' => AssetMaintenanceRequest::STATUS_FLOW,
            'transitions' => collect(AssetMaintenanceRequest::TRANSITIONS)->map(fn ($next) => $next)->all(),
            'assignment_types' => $this->keyOptions(AssetMaintenanceRequest::ASSIGNMENT_TYPES),
            'priorities' => $this->keyOptions(AssetMaintenanceRequest::PRIORITIES),
            'sla_hours' => AssetMaintenanceRequest::SLA_HOURS,
            'stats' => [
                'total' => (int) (clone $base)->count(),
                'open' => (int) (clone $base)->whereNotIn('status', [AssetMaintenanceRequest::STATUS_CLOSED])->count(),
                'repair_requests' => (int) (clone $base)->where('request_type', AssetMaintenanceRequest::REQUEST_TYPE_REPAIR)->count(),
                'preventive_work_orders' => (int) (clone $base)->where('request_type', AssetMaintenanceRequest::REQUEST_TYPE_PREVENTIVE)->count(),
                'sla_breached' => (int) (clone $base)->where('sla_breached', true)->count(),
                'open_auto_assigned' => (int) (clone $base)->where('auto_assigned', true)->whereNotIn('status', [AssetMaintenanceRequest::STATUS_CLOSED])->count(),
                'auto_assign_rules' => AssetMaintenanceAssignmentRule::where('tenant_id', $tenantId)->where('is_active', true)->count(),
                'status_counts' => $statusCounts,
                'urgency_counts' => $urgencyCounts,
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->with([
                'asset:id,asset_code,name_en,location,status,category_id',
                'asset.category:id,name_en,code',
                'requestedBy:id,name_en,name_bn,username,email,user_type',
                'assignedUser:id,name_en,name_bn,username,email,user_type',
                'assignedVendor:id,code,name,phone,email',
                'schedule:id,schedule_number,task_name,frequency',
                'costRecord:id,request_id,cost_number,total_cost,status,payment_method,payment_date',
            ]);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('request_number', 'ilike', "%{$search}%")
                    ->orWhere('issue_description', 'ilike', "%{$search}%")
                    ->orWhere('requester_name', 'ilike', "%{$search}%")
                    ->orWhere('assigned_name', 'ilike', "%{$search}%")
                    ->orWhere('asset_location', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($assetQuery) use ($search) {
                        $assetQuery->where('name_en', 'ilike', "%{$search}%")
                            ->orWhere('asset_code', 'ilike', "%{$search}%")
                            ->orWhere('barcode_value', 'ilike', "%{$search}%")
                            ->orWhere('qr_code_value', 'ilike', "%{$search}%");
                    });
            });
        }
        foreach (['status', 'urgency_level', 'priority', 'request_type', 'source', 'assignment_type', 'issue_type', 'asset_id', 'assigned_user_id', 'assigned_vendor_id', 'schedule_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, (string) $filters[$field]);
            }
        }
        if (array_key_exists('sla_breached', $filters) && $filters['sla_breached'] !== null && $filters['sla_breached'] !== '') {
            $query->where('sla_breached', filter_var($filters['sla_breached'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('request_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('request_date', '<=', (string) $filters['date_to']);
        }

        $paginator = $query->orderByRaw('CASE WHEN status IN (\'completed\',\'verified\',\'closed\') THEN 1 ELSE 0 END')
            ->orderByDesc('request_date')
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $paginator->getCollection()->transform(fn (AssetMaintenanceRequest $request) => $this->payload($request));

        return $paginator;
    }

    public function create(string $tenantId, array $data, User $actor): array
    {
        $asset = $this->findAsset($tenantId, (string) ($data['asset_id'] ?? ''));
        $issueType = $this->assetCleanString($data['issue_type'] ?? null);
        if ($issueType === null || ! isset(AssetMaintenanceRequest::ISSUE_TYPES[$issueType]) || $issueType === AssetMaintenanceRequest::ISSUE_PREVENTIVE) {
            $this->fail('issue_type', 'Issue type is invalid.');
        }
        $issueDescription = $this->assetCleanString($data['issue_description'] ?? null);
        if ($issueDescription === null) {
            $this->fail('issue_description', 'Issue description is required.');
        }
        $photos = $this->normalizeAssetEvidence($data['photos'] ?? null);
        if ($photos === []) {
            $this->fail('photos', 'At least one issue photo is required.');
        }
        $urgency = $this->assetCleanString($data['urgency_level'] ?? null) ?? AssetMaintenanceRequest::URGENCY_NORMAL;
        if (! isset(AssetMaintenanceRequest::URGENCIES[$urgency])) {
            $this->fail('urgency_level', 'Urgency level is invalid.');
        }
        $requestDate = isset($data['request_date']) && $data['request_date'] ? Carbon::parse($data['request_date'])->toDateString() : now()->toDateString();
        $requesterName = $this->assetCleanString($data['requester_name'] ?? null) ?? $this->assetUserName($actor);
        $location = $this->assetCleanString($data['asset_location'] ?? null) ?? $this->assetCleanString($asset->location);
        $slaHours = array_key_exists('sla_hours', $data) && $data['sla_hours'] !== null && $data['sla_hours'] !== ''
            ? (int) $data['sla_hours']
            : (AssetMaintenanceRequest::SLA_HOURS[$urgency] ?? 168);
        $slaHours = max(0, min(8760, $slaHours));
        $requestedAt = now();
        $slaDueAt = $requestedAt->copy()->addHours($slaHours);
        $isEmergency = (bool) ($data['is_emergency_repair'] ?? ($urgency === AssetMaintenanceRequest::URGENCY_EMERGENCY));

        $request = DB::transaction(function () use (
            $tenantId,
            $asset,
            $issueType,
            $issueDescription,
            $photos,
            $urgency,
            $requestDate,
            $requesterName,
            $location,
            $slaHours,
            $requestedAt,
            $slaDueAt,
            $isEmergency,
            $data,
            $actor
        ) {
            $this->lockTenant($tenantId);
            $rule = $this->findAutoAssignRule($tenantId, $asset);
            $hasAssignment = $rule !== null;
            $status = $hasAssignment ? AssetMaintenanceRequest::STATUS_ASSIGNED : AssetMaintenanceRequest::STATUS_SUBMITTED;
            $requestNumber = $this->nextMaintenanceRequestNumber($tenantId);
            $assignedName = null;
            $assignedUserId = null;
            $assignedVendorId = null;
            $assignmentType = null;
            if ($rule) {
                $assignmentType = $rule->assignment_type;
                $assignedUserId = $rule->assigned_user_id;
                $assignedVendorId = $rule->assigned_vendor_id;
                $assignedName = $rule->assigned_name;
                if (! $assignedName && $assignedUserId) {
                    $assignedName = $this->assetUserName(User::where('tenant_id', $tenantId)->find($assignedUserId));
                }
                if (! $assignedName && $assignedVendorId) {
                    $assignedName = Vendor::where('tenant_id', $tenantId)->find($assignedVendorId)?->name;
                }
            }

            $request = AssetMaintenanceRequest::create([
                'tenant_id' => $tenantId,
                'asset_id' => $asset->id,
                'return_request_id' => null,
                'schedule_id' => null,
                'request_number' => $requestNumber,
                'request_type' => AssetMaintenanceRequest::REQUEST_TYPE_REPAIR,
                'source' => AssetMaintenanceRequest::SOURCE_MANUAL,
                'issue_type' => $issueType,
                'issue_description' => $issueDescription,
                'urgency_level' => $urgency,
                'priority' => $urgency === AssetMaintenanceRequest::URGENCY_EMERGENCY ? AssetMaintenanceRequest::PRIORITY_CRITICAL : AssetMaintenanceRequest::PRIORITY_NORMAL,
                'status' => $status,
                'request_date' => $requestDate,
                'requested_at' => $requestedAt,
                'requested_by' => $actor->id,
                'requester_name' => $requesterName,
                'asset_location' => $location,
                'photos' => $photos,
                'notes' => $this->assetCleanString($data['notes'] ?? null),
                'auto_created' => false,
                'sla_hours' => $slaHours,
                'sla_due_at' => $slaDueAt,
                'assignment_type' => $assignmentType,
                'assigned_user_id' => $assignedUserId,
                'assigned_vendor_id' => $assignedVendorId,
                'assigned_name' => $assignedName,
                'assigned_at' => $hasAssignment ? now() : null,
                'assigned_by' => $hasAssignment ? $actor->id : null,
                'auto_assigned' => $hasAssignment,
                'assignment_rule_id' => $rule?->id,
                'is_emergency_repair' => $isEmergency,
                'is_warranty_work' => (bool) ($data['is_warranty_work'] ?? false),
                'warranty_reference' => $this->assetCleanString($data['warranty_reference'] ?? null),
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            AssetMaintenanceUpdate::create([
                'tenant_id' => $tenantId,
                'request_id' => $request->id,
                'update_type' => AssetMaintenanceUpdate::TYPE_STATUS_CHANGE,
                'from_status' => null,
                'to_status' => $status,
                'comment' => $hasAssignment
                    ? 'Repair request submitted and auto-assigned by rule '.($rule?->rule_name ?? '')
                    : 'Repair request submitted.',
                'photos' => $photos,
                'created_by' => $actor->id,
            ]);

            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_request_created', 'asset_maintenance_request', $request->id, null, [
                'asset_id' => $asset->id,
                'request_number' => $request->request_number,
                'issue_type' => $request->issue_type,
                'urgency_level' => $request->urgency_level,
                'status' => $request->status,
                'photos_count' => count($photos),
                'sla_hours' => $request->sla_hours,
                'sla_due_at' => $request->sla_due_at?->toIso8601String(),
            ]);
            if ($hasAssignment) {
                $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_request_assigned', 'asset_maintenance_request', $request->id, null, [
                    'assignment_type' => $request->assignment_type,
                    'assigned_name' => $request->assigned_name,
                    'auto_assigned' => true,
                    'assignment_rule_id' => $rule?->id,
                ]);
            }

            return $request;
        });

        $request->load($this->detailRelations());
        $this->notifySubmitted($tenantId, $request);
        if ($request->status === AssetMaintenanceRequest::STATUS_ASSIGNED) {
            $this->notifyAssigned($tenantId, $request);
        }

        return $this->detailPayload($request);
    }

    public function show(string $tenantId, string $id): array
    {
        $request = $this->findAssetMaintenanceRequest($tenantId, $id);
        $request->load($this->detailRelations());

        return $this->detailPayload($request);
    }

    public function assign(string $tenantId, string $id, array $data, User $actor): array
    {
        $request = $this->findAssetMaintenanceRequest($tenantId, $id);
        if (in_array($request->status, AssetMaintenanceRequest::DONE_STATUSES, true)) {
            $this->fail('status', 'Completed, verified or closed requests cannot be reassigned.');
        }
        $assignmentType = $this->assetCleanString($data['assignment_type'] ?? null);
        if ($assignmentType === null || ! isset(AssetMaintenanceRequest::ASSIGNMENT_TYPES[$assignmentType])) {
            $this->fail('assignment_type', 'Assignment type must be internal_staff or external_vendor.');
        }
        $assignedUserId = $data['assigned_user_id'] ?? null;
        $assignedVendorId = $data['assigned_vendor_id'] ?? null;
        $assignedName = null;
        if ($assignmentType === AssetMaintenanceRequest::ASSIGNMENT_INTERNAL) {
            $assignedVendorId = null;
            if (! $assignedUserId || ! Str::isUuid((string) $assignedUserId)) {
                $this->fail('assigned_user_id', 'Internal assignment requires a valid staff user.');
            }
            $user = User::where('tenant_id', $tenantId)->find($assignedUserId);
            if (! $user) {
                $this->fail('assigned_user_id', 'Assigned staff not found.');
            }
            $assignedName = $this->assetUserName($user);
        } else {
            $assignedUserId = null;
            if (! $assignedVendorId || ! Str::isUuid((string) $assignedVendorId)) {
                $this->fail('assigned_vendor_id', 'External assignment requires a valid vendor.');
            }
            $vendor = Vendor::where('tenant_id', $tenantId)->find($assignedVendorId);
            if (! $vendor) {
                $this->fail('assigned_vendor_id', 'Assigned vendor not found.');
            }
            $assignedName = $this->assetCleanString($vendor->name);
        }

        $request = DB::transaction(function () use ($tenantId, $request, $assignmentType, $assignedUserId, $assignedVendorId, $assignedName, $data, $actor) {
            $this->lockTenant($tenantId);
            $locked = AssetMaintenanceRequest::where('tenant_id', $tenantId)->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $oldStatus = $locked->status;
            $newStatus = $oldStatus === AssetMaintenanceRequest::STATUS_SUBMITTED
                ? AssetMaintenanceRequest::STATUS_ASSIGNED
                : $oldStatus;
            $updates = [
                'assignment_type' => $assignmentType,
                'assigned_user_id' => $assignedUserId,
                'assigned_vendor_id' => $assignedVendorId,
                'assigned_name' => $assignedName,
                'assigned_at' => now(),
                'assigned_by' => $actor->id,
                'auto_assigned' => false,
                'assignment_rule_id' => null,
                'status' => $newStatus,
                'updated_by' => $actor->id,
            ];
            if ($locked->sla_due_at === null) {
                $base = $locked->requested_at ?? $locked->created_at ?? now();
                $sla = $this->maintenanceSlaFor($locked->urgency_level, $base);
                $updates['sla_hours'] = $sla['hours'];
                $updates['sla_due_at'] = $sla['due_at'];
            }
            $locked->update($updates);

            AssetMaintenanceUpdate::create([
                'tenant_id' => $tenantId,
                'request_id' => $locked->id,
                'update_type' => AssetMaintenanceUpdate::TYPE_STATUS_CHANGE,
                'from_status' => $oldStatus,
                'to_status' => $newStatus,
                'comment' => $this->assetCleanString($data['comment'] ?? null)
                    ?? 'Assigned to '.($assignedName ?? 'maintenance team').'.',
                'created_by' => $actor->id,
            ]);

            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_request_assigned', 'asset_maintenance_request', $locked->id, [
                'status' => $oldStatus,
                'assigned_name' => $request->assigned_name,
            ], [
                'status' => $newStatus,
                'assignment_type' => $assignmentType,
                'assigned_user_id' => $assignedUserId,
                'assigned_vendor_id' => $assignedVendorId,
                'assigned_name' => $assignedName,
            ]);

            return $locked->fresh();
        });

        $request->load($this->detailRelations());
        $this->notifyAssigned($tenantId, $request);

        return $this->detailPayload($request);
    }

    public function updateStatus(string $tenantId, string $id, array $data, User $actor): array
    {
        $request = $this->findAssetMaintenanceRequest($tenantId, $id);
        $newStatus = $this->assetCleanString($data['status'] ?? null);
        if ($newStatus === null || ! isset(AssetMaintenanceRequest::STATUSES[$newStatus])) {
            $this->fail('status', 'Status is invalid.');
        }

        $oldStatus = $request->status;
        $allowed = AssetMaintenanceRequest::TRANSITIONS[$oldStatus] ?? [];
        if (! in_array($newStatus, $allowed, true)) {
            $allowedLabels = array_map(fn ($s) => AssetMaintenanceRequest::STATUSES[$s] ?? $s, $allowed);
            $this->fail('status', 'Invalid status transition from '.AssetMaintenanceRequest::STATUSES[$oldStatus].' to '.AssetMaintenanceRequest::STATUSES[$newStatus].'. Allowed next: '.(count($allowedLabels) ? implode(', ', $allowedLabels) : 'none').'.');
        }
        $comment = $this->assetCleanString($data['comment'] ?? null);
        $photos = $this->normalizeAssetEvidence($data['photos'] ?? null);

        $updated = DB::transaction(function () use ($tenantId, $request, $newStatus, $oldStatus, $comment, $photos, $data, $actor) {
            $this->lockTenant($tenantId);
            $locked = AssetMaintenanceRequest::where('tenant_id', $tenantId)->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $now = now();
            $updates = [
                'status' => $newStatus,
                'updated_by' => $actor->id,
            ];
            if ($newStatus === AssetMaintenanceRequest::STATUS_IN_PROGRESS) {
                $updates['started_at'] = $locked->started_at ?? $now;
            }
            if ($newStatus === AssetMaintenanceRequest::STATUS_COMPLETED) {
                $updates['completed_at'] = $now;
                if (array_key_exists('completion_notes', $data)) {
                    $updates['completion_notes'] = $this->assetCleanString($data['completion_notes']);
                }
            }
            if ($newStatus === AssetMaintenanceRequest::STATUS_VERIFIED) {
                $updates['verified_at'] = $now;
                $updates['verified_by'] = $actor->id;
                if (array_key_exists('verification_notes', $data)) {
                    $updates['verification_notes'] = $this->assetCleanString($data['verification_notes']);
                }
            }
            if ($newStatus === AssetMaintenanceRequest::STATUS_CLOSED) {
                $updates['closed_at'] = $now;
                $updates['closed_by'] = $actor->id;
            }
            $locked->update($updates);

            if ($photos !== []) {
                $existingPhotos = is_array($locked->photos) ? $locked->photos : [];
                $locked->update(['photos' => array_values(array_merge($existingPhotos, $photos))]);
            }

            AssetMaintenanceUpdate::create([
                'tenant_id' => $tenantId,
                'request_id' => $locked->id,
                'update_type' => AssetMaintenanceUpdate::TYPE_STATUS_CHANGE,
                'from_status' => $oldStatus,
                'to_status' => $newStatus,
                'comment' => $comment,
                'photos' => $photos === [] ? null : $photos,
                'created_by' => $actor->id,
            ]);

            $asset = Asset::where('tenant_id', $tenantId)->find($locked->asset_id);
            if ($asset) {
                if ($newStatus === AssetMaintenanceRequest::STATUS_IN_PROGRESS) {
                    $this->openDowntime($tenantId, $locked, $asset, $actor);
                    if (! in_array($asset->status, [Asset::STATUS_DISPOSED, Asset::STATUS_LOST_STOLEN], true)) {
                        $asset->update([
                            'status' => Asset::STATUS_UNDER_REPAIR,
                            'updated_by' => $actor->id,
                        ]);
                    }
                }
                if (in_array($newStatus, [AssetMaintenanceRequest::STATUS_PENDING_PARTS, AssetMaintenanceRequest::STATUS_IN_PROGRESS], true)) {
                    $openDowntime = AssetDowntimeRecord::where('tenant_id', $tenantId)
                        ->where('request_id', $locked->id)
                        ->where('status', AssetDowntimeRecord::STATUS_OPEN)
                        ->exists();
                    if (! $openDowntime && $locked->started_at !== null) {
                        $this->openDowntime($tenantId, $locked, $asset, $actor);
                    }
                }
                if ($newStatus === AssetMaintenanceRequest::STATUS_COMPLETED) {
                    $this->closeDowntime($tenantId, $locked, $asset, $actor);
                    if (in_array($asset->status, [Asset::STATUS_UNDER_REPAIR, Asset::STATUS_MAINTENANCE_QUEUE], true)) {
                        $hasActiveAllocation = AssetAllocation::where('tenant_id', $tenantId)
                            ->where('asset_id', $asset->id)
                            ->where('status', AssetAllocation::STATUS_ACTIVE)
                            ->exists();
                        $asset->update([
                            'status' => $hasActiveAllocation ? Asset::STATUS_IN_USE : Asset::STATUS_IDLE,
                            'updated_by' => $actor->id,
                        ]);
                    }
                }
            }
            if ($newStatus === AssetMaintenanceRequest::STATUS_COMPLETED && $locked->schedule_id) {
                $this->schedules->completeScheduleForRequest($locked, $now);
            }

            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_request_status_changed', 'asset_maintenance_request', $locked->id, [
                'status' => $oldStatus,
            ], [
                'status' => $newStatus,
                'comment' => $comment,
                'photos_count' => count($photos),
            ]);

            return $locked->fresh();
        });

        $updated->load($this->detailRelations());
        $this->notifyStatusChange($tenantId, $updated, $oldStatus, $comment);

        return $this->detailPayload($updated);
    }

    public function addComment(string $tenantId, string $id, array $data, User $actor): array
    {
        $request = $this->findAssetMaintenanceRequest($tenantId, $id);
        $comment = $this->assetCleanString($data['comment'] ?? null);
        if ($comment === null) {
            $this->fail('comment', 'Comment is required.');
        }
        $photos = $this->normalizeAssetEvidence($data['photos'] ?? null);

        $update = DB::transaction(function () use ($tenantId, $request, $comment, $photos, $actor) {
            $this->lockTenant($tenantId);
            $update = AssetMaintenanceUpdate::create([
                'tenant_id' => $tenantId,
                'request_id' => $request->id,
                'update_type' => AssetMaintenanceUpdate::TYPE_COMMENT,
                'comment' => $comment,
                'photos' => $photos === [] ? null : $photos,
                'created_by' => $actor->id,
            ]);
            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_request_comment_added', 'asset_maintenance_request', $request->id, null, [
                'update_id' => $update->id,
                'comment' => $comment,
            ]);

            return $update;
        });

        $request->load($this->detailRelations());

        return [
            'update' => $this->updatePayload($update->load('createdBy')),
            'request' => $this->detailPayload($request),
        ];
    }

    public function addProgressPhotos(string $tenantId, string $id, array $data, User $actor): array
    {
        $request = $this->findAssetMaintenanceRequest($tenantId, $id);
        $photos = $this->normalizeAssetEvidence($data['photos'] ?? null);
        if ($photos === []) {
            $this->fail('photos', 'At least one progress photo is required.');
        }
        $comment = $this->assetCleanString($data['comment'] ?? null);

        $update = DB::transaction(function () use ($tenantId, $request, $photos, $comment, $actor) {
            $this->lockTenant($tenantId);
            $locked = AssetMaintenanceRequest::where('tenant_id', $tenantId)->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $update = AssetMaintenanceUpdate::create([
                'tenant_id' => $tenantId,
                'request_id' => $locked->id,
                'update_type' => AssetMaintenanceUpdate::TYPE_PROGRESS_PHOTO,
                'comment' => $comment,
                'photos' => $photos,
                'created_by' => $actor->id,
            ]);
            $existingPhotos = is_array($locked->photos) ? $locked->photos : [];
            $locked->update([
                'photos' => array_values(array_merge($existingPhotos, $photos)),
                'updated_by' => $actor->id,
            ]);
            $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_request_photo_added', 'asset_maintenance_request', $locked->id, null, [
                'update_id' => $update->id,
                'photos_count' => count($photos),
            ]);

            return $update;
        });

        $request->refresh()->load($this->detailRelations());

        return [
            'update' => $this->updatePayload($update->load('createdBy')),
            'request' => $this->detailPayload($request),
        ];
    }

    public function track(string $tenantId, string $requestNumber): array
    {
        $query = AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->with([
                'asset:id,asset_code,name_en,location,status',
                'requestedBy:id,name_en,username,email,user_type',
                'assignedUser:id,name_en,username,email,user_type',
                'assignedVendor:id,code,name',
                'updates' => fn ($q) => $q->orderBy('created_at'),
                'updates.createdBy:id,name_en,username',
                'downtimeRecords' => fn ($q) => $q->orderByDesc('downtime_start'),
            ]);
        if (Str::isUuid($requestNumber)) {
            $request = $query->whereKey($requestNumber)->first();
        } else {
            $request = $query->where('request_number', $requestNumber)->first();
        }
        if (! $request) {
            abort(404);
        }

        $payload = $this->payload($request);
        $payload['timeline'] = $request->updates->map(fn (AssetMaintenanceUpdate $u) => $this->updatePayload($u))->values()->all();
        $payload['status_flow'] = AssetMaintenanceRequest::STATUS_FLOW;
        $payload['status_flow_steps'] = array_map(function ($status) use ($request) {
            $completedAt = match ($status) {
                AssetMaintenanceRequest::STATUS_SUBMITTED => $request->requested_at ?? $request->created_at,
                AssetMaintenanceRequest::STATUS_ASSIGNED => $request->assigned_at,
                AssetMaintenanceRequest::STATUS_IN_PROGRESS => $request->started_at,
                AssetMaintenanceRequest::STATUS_COMPLETED => $request->completed_at,
                AssetMaintenanceRequest::STATUS_VERIFIED => $request->verified_at,
                AssetMaintenanceRequest::STATUS_CLOSED => $request->closed_at,
                default => null,
            };
            $history = $request->updates->firstWhere('to_status', $status);
            $historyAt = $history?->created_at;

            return [
                'status' => $status,
                'label' => AssetMaintenanceRequest::STATUSES[$status] ?? $status,
                'is_current' => $request->status === $status,
                'reached' => $historyAt !== null || $completedAt !== null || $request->status === $status,
                'reached_at' => ($historyAt ?? $completedAt)?->toIso8601String(),
            ];
        }, AssetMaintenanceRequest::STATUS_FLOW);
        $payload['downtime_records'] = $request->downtimeRecords->map(fn (AssetDowntimeRecord $d) => $this->downtimePayload($d))->values()->all();

        return $payload;
    }

    public function processSlaBreaches(string $tenantId, ?string $now = null): array
    {
        $at = $now ? Carbon::parse($now) : now();
        $summary = ['breached_count' => 0, 'items' => []];

        $ids = AssetMaintenanceRequest::where('tenant_id', $tenantId)
            ->whereNotNull('sla_due_at')
            ->where('sla_due_at', '<', $at)
            ->where('sla_breached', false)
            ->whereNotIn('status', AssetMaintenanceRequest::DONE_STATUSES)
            ->orderBy('sla_due_at')
            ->pluck('id')
            ->all();

        foreach ($ids as $id) {
            $outcome = DB::transaction(function () use ($tenantId, $id, $at) {
                $this->lockTenant($tenantId);
                $request = AssetMaintenanceRequest::where('tenant_id', $tenantId)->whereKey($id)->lockForUpdate()->first();
                if (! $request || $request->sla_breached || ! $request->sla_due_at || $request->sla_due_at->greaterThanOrEqualTo($at)) {
                    return null;
                }
                if (in_array($request->status, AssetMaintenanceRequest::DONE_STATUSES, true)) {
                    return null;
                }
                $request->update([
                    'sla_breached' => true,
                    'sla_breached_at' => $at,
                    'sla_escalated_at' => $at,
                    'updated_by' => null,
                ]);
                $this->assetLogAudit($tenantId, null, 'asset_maintenance_sla_escalated', 'asset_maintenance_request', $request->id, null, [
                    'request_number' => $request->request_number,
                    'urgency_level' => $request->urgency_level,
                    'sla_hours' => $request->sla_hours,
                    'sla_due_at' => $request->sla_due_at?->toIso8601String(),
                    'status' => $request->status,
                ]);
                $this->notifySlaBreached($tenantId, $request);

                return [
                    'request_id' => $request->id,
                    'request_number' => $request->request_number,
                    'asset_id' => $request->asset_id,
                    'urgency_level' => $request->urgency_level,
                    'status' => $request->status,
                    'sla_due_at' => $request->sla_due_at?->toIso8601String(),
                ];
            });
            if ($outcome !== null) {
                $summary['breached_count']++;
                $summary['items'][] = $outcome;
            }
        }

        return $summary;
    }

    protected function openDowntime(string $tenantId, AssetMaintenanceRequest $request, Asset $asset, User $actor): void
    {
        $exists = AssetDowntimeRecord::where('tenant_id', $tenantId)
            ->where('request_id', $request->id)
            ->where('status', AssetDowntimeRecord::STATUS_OPEN)
            ->exists();
        if ($exists) {
            return;
        }
        $record = AssetDowntimeRecord::create([
            'tenant_id' => $tenantId,
            'asset_id' => $asset->id,
            'request_id' => $request->id,
            'downtime_start' => now(),
            'reason' => $request->request_number.' - '.($request->issue_description ?? 'Maintenance repair'),
            'status' => AssetDowntimeRecord::STATUS_OPEN,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
        $this->assetLogAudit($tenantId, $actor, 'asset_downtime_recorded', 'asset_downtime_record', $record->id, null, [
            'asset_id' => $asset->id,
            'request_id' => $request->id,
            'downtime_start' => $record->downtime_start?->toIso8601String(),
        ]);
    }

    protected function closeDowntime(string $tenantId, AssetMaintenanceRequest $request, Asset $asset, User $actor): void
    {
        $records = AssetDowntimeRecord::where('tenant_id', $tenantId)
            ->where('request_id', $request->id)
            ->where('status', AssetDowntimeRecord::STATUS_OPEN)
            ->get();
        foreach ($records as $record) {
            $end = now();
            $hours = round(max(0, $record->downtime_start->diffInMinutes($end) / 60), 2);
            $record->update([
                'downtime_end' => $end,
                'downtime_hours' => $hours,
                'status' => AssetDowntimeRecord::STATUS_CLOSED,
                'updated_by' => $actor->id,
            ]);
            $this->assetLogAudit($tenantId, $actor, 'asset_downtime_recorded', 'asset_downtime_record', $record->id, [
                'status' => AssetDowntimeRecord::STATUS_OPEN,
            ], [
                'asset_id' => $asset->id,
                'request_id' => $request->id,
                'status' => AssetDowntimeRecord::STATUS_CLOSED,
                'downtime_hours' => $hours,
            ]);
        }
    }

    protected function findAutoAssignRule(string $tenantId, Asset $asset): ?AssetMaintenanceAssignmentRule
    {
        $ids = [];
        if ($asset->category_id) {
            $categoryIds = $this->categoryAndDescendantIds($tenantId, $asset->category_id);
            $ancestorIds = [];
            $current = AssetCategory::where('tenant_id', $tenantId)->find($asset->category_id);
            $guard = 0;
            while ($current && $guard < 20) {
                $ancestorIds[] = $current->id;
                if (! $current->parent_id) {
                    break;
                }
                $current = AssetCategory::where('tenant_id', $tenantId)->find($current->parent_id);
                $guard++;
            }
            $ids = array_values(array_unique(array_merge($ancestorIds, $categoryIds)));
        }

        return AssetMaintenanceAssignmentRule::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($q) use ($ids) {
                $q->whereNull('asset_category_id');
                if ($ids !== []) {
                    $q->orWhereIn('asset_category_id', $ids);
                }
            })
            ->orderByDesc('priority')
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->first();
    }

    protected function detailRelations(): array
    {
        return [
            'asset' => fn ($q) => $q->with('category:id,name_en,code'),
            'requestedBy:id,name_en,name_bn,username,email,user_type',
            'assignedUser:id,name_en,name_bn,username,email,user_type',
            'assignedVendor:id,code,name,phone,email',
            'assignedBy:id,name_en,username',
            'assignmentRule:id,rule_name,assignment_type,priority',
            'schedule:id,schedule_number,task_name,frequency,priority,next_due_date,last_completed_date',
            'updates' => fn ($q) => $q->orderBy('created_at'),
            'updates.createdBy:id,name_en,name_bn,username',
            'estimates' => fn ($q) => $q->orderByDesc('created_at'),
            'estimates.approvals' => fn ($q) => $q->orderByDesc('created_at'),
            'estimates.submittedBy:id,name_en,username',
            'estimates.approvedBy:id,name_en,username',
            'costRecord.parts',
            'costRecord.internalStaff:id,name_en,username',
            'costRecord.externalVendor:id,code,name',
            'certificates' => fn ($q) => $q->orderByDesc('issued_date'),
            'downtimeRecords' => fn ($q) => $q->orderByDesc('downtime_start'),
        ];
    }

    public function payload(AssetMaintenanceRequest $request): array
    {
        $asset = $request->relationLoaded('asset') ? $request->asset : null;
        $category = $asset && $asset->relationLoaded('category') ? $asset->category : null;
        $requestedBy = $request->relationLoaded('requestedBy') ? $request->requestedBy : null;
        $assignedUser = $request->relationLoaded('assignedUser') ? $request->assignedUser : null;
        $assignedVendor = $request->relationLoaded('assignedVendor') ? $request->assignedVendor : null;
        $schedule = $request->relationLoaded('schedule') ? $request->schedule : null;
        $cost = $request->relationLoaded('costRecord') ? $request->costRecord : null;
        $isDone = in_array($request->status, AssetMaintenanceRequest::DONE_STATUSES, true)
            && in_array($request->status, [AssetMaintenanceRequest::STATUS_CLOSED], true);
        $deadline = $request->sla_due_at;
        $slaOverdue = $deadline !== null
            && ! in_array($request->status, [AssetMaintenanceRequest::STATUS_COMPLETED, AssetMaintenanceRequest::STATUS_VERIFIED, AssetMaintenanceRequest::STATUS_CLOSED], true)
            && $deadline->lt(now());
        $slaStatus = match (true) {
            $deadline === null => 'not_set',
            $request->sla_breached || $slaOverdue => 'breached',
            in_array($request->status, [AssetMaintenanceRequest::STATUS_COMPLETED, AssetMaintenanceRequest::STATUS_VERIFIED, AssetMaintenanceRequest::STATUS_CLOSED], true) => 'met',
            default => 'within_sla',
        };

        return [
            'id' => $request->id,
            'request_number' => $request->request_number,
            'request_type' => $request->request_type,
            'request_type_label' => AssetMaintenanceRequest::REQUEST_TYPES[$request->request_type] ?? $request->request_type,
            'source' => $request->source,
            'source_label' => AssetMaintenanceRequest::SOURCES[$request->source] ?? $request->source,
            'asset_id' => $request->asset_id,
            'asset_code' => $asset?->asset_code,
            'asset_name' => $asset?->name_en,
            'asset_location' => $request->asset_location,
            'asset_status' => $asset?->status,
            'category_id' => $asset?->category_id,
            'category_name' => $category?->name_en,
            'issue_type' => $request->issue_type,
            'issue_type_label' => AssetMaintenanceRequest::ISSUE_TYPES[$request->issue_type] ?? $request->issue_type,
            'issue_description' => $request->issue_description,
            'urgency_level' => $request->urgency_level,
            'urgency_label' => AssetMaintenanceRequest::URGENCIES[$request->urgency_level] ?? $request->urgency_level,
            'priority' => $request->priority,
            'priority_label' => AssetMaintenanceRequest::PRIORITIES[$request->priority] ?? $request->priority,
            'status' => $request->status,
            'status_label' => AssetMaintenanceRequest::STATUSES[$request->status] ?? $request->status,
            'allowed_next_statuses' => array_map(fn ($s) => ['value' => $s, 'label' => AssetMaintenanceRequest::STATUSES[$s] ?? $s], AssetMaintenanceRequest::TRANSITIONS[$request->status] ?? []),
            'request_date' => $request->request_date?->toDateString(),
            'requested_at' => $request->requested_at?->toIso8601String(),
            'requested_by' => $request->requested_by,
            'requester_name' => $request->requester_name ?? ($requestedBy ? $this->assetUserName($requestedBy) : null),
            'requester' => $requestedBy ? [
                'id' => $requestedBy->id,
                'name' => $this->assetUserName($requestedBy),
                'email' => $requestedBy->email,
                'user_type' => $requestedBy->user_type,
            ] : null,
            'photos' => $request->photos ?? [],
            'photos_count' => is_array($request->photos) ? count($request->photos) : 0,
            'notes' => $request->notes,
            'auto_created' => (bool) $request->auto_created,
            'is_emergency_repair' => (bool) $request->is_emergency_repair,
            'is_warranty_work' => (bool) $request->is_warranty_work,
            'warranty_reference' => $request->warranty_reference,
            'sla_hours' => $request->sla_hours,
            'sla_due_at' => $request->sla_due_at?->toIso8601String(),
            'sla_breached' => (bool) $request->sla_breached,
            'sla_breached_at' => $request->sla_breached_at?->toIso8601String(),
            'sla_escalated_at' => $request->sla_escalated_at?->toIso8601String(),
            'sla_status' => $slaStatus,
            'is_sla_overdue' => $slaOverdue,
            'assignment_type' => $request->assignment_type,
            'assignment_type_label' => AssetMaintenanceRequest::ASSIGNMENT_TYPES[$request->assignment_type] ?? $request->assignment_type,
            'assigned_user_id' => $request->assigned_user_id,
            'assigned_vendor_id' => $request->assigned_vendor_id,
            'assigned_name' => $request->assigned_name ?? ($assignedUser ? $this->assetUserName($assignedUser) : ($assignedVendor?->name)),
            'assigned_to' => $assignedUser ? [
                'id' => $assignedUser->id,
                'name' => $this->assetUserName($assignedUser),
                'email' => $assignedUser->email,
                'user_type' => $assignedUser->user_type,
            ] : ($assignedVendor ? [
                'id' => $assignedVendor->id,
                'code' => $assignedVendor->code,
                'name' => $assignedVendor->name,
                'phone' => $assignedVendor->phone,
                'email' => $assignedVendor->email,
            ] : null),
            'assigned_at' => $request->assigned_at?->toIso8601String(),
            'assigned_by' => $request->assigned_by,
            'auto_assigned' => (bool) $request->auto_assigned,
            'assignment_rule_id' => $request->assignment_rule_id,
            'assignment_rule' => $request->relationLoaded('assignmentRule') && $request->assignmentRule ? [
                'id' => $request->assignmentRule->id,
                'rule_name' => $request->assignmentRule->rule_name,
                'assignment_type' => $request->assignmentRule->assignment_type,
            ] : null,
            'schedule_id' => $request->schedule_id,
            'schedule' => $schedule ? [
                'id' => $schedule->id,
                'schedule_number' => $schedule->schedule_number,
                'task_name' => $schedule->task_name,
                'frequency' => $schedule->frequency,
                'next_due_date' => $schedule->next_due_date?->toDateString(),
                'last_completed_date' => $schedule->last_completed_date?->toDateString(),
            ] : null,
            'requested_at_time' => $request->requested_at?->toDateTimeString(),
            'started_at' => $request->started_at?->toIso8601String(),
            'completed_at' => $request->completed_at?->toIso8601String(),
            'verified_at' => $request->verified_at?->toIso8601String(),
            'closed_at' => $request->closed_at?->toIso8601String(),
            'verified_by' => $request->verified_by,
            'closed_by' => $request->closed_by,
            'completion_notes' => $request->completion_notes,
            'verification_notes' => $request->verification_notes,
            'cost_summary' => $cost ? [
                'id' => $cost->id,
                'cost_number' => $cost->cost_number,
                'total_cost' => (float) $cost->total_cost,
                'status' => $cost->status,
                'payment_method' => $cost->payment_method,
                'payment_date' => $cost->payment_date?->toDateString(),
                'accounting_voucher_id' => $cost->accounting_voucher_id,
            ] : null,
            'created_at' => $request->created_at?->toIso8601String(),
            'updated_at' => $request->updated_at?->toIso8601String(),
        ];
    }

    public function detailPayload(AssetMaintenanceRequest $request): array
    {
        $payload = $this->payload($request);
        $payload['updates'] = $request->relationLoaded('updates')
            ? $request->updates->map(fn (AssetMaintenanceUpdate $u) => $this->updatePayload($u))->values()->all()
            : [];
        $payload['estimates'] = $request->relationLoaded('estimates')
            ? $request->estimates->map(fn ($e) => [
                'id' => $e->id,
                'estimate_number' => $e->estimate_number,
                'labor_cost' => (float) $e->labor_cost,
                'parts_cost' => (float) $e->parts_cost,
                'transportation_cost' => (float) $e->transportation_cost,
                'other_cost' => (float) $e->other_cost,
                'estimated_total' => (float) $e->estimated_total,
                'status' => $e->status,
                'status_label' => \App\Models\AssetMaintenanceCostEstimate::STATUSES[$e->status] ?? $e->status,
                'required_approval_level' => $e->required_approval_level,
                'required_approval_level_label' => \App\Models\AssetMaintenanceCostEstimate::APPROVAL_LEVELS[$e->required_approval_level] ?? $e->required_approval_level,
                'is_emergency_post_approval' => (bool) $e->is_emergency_post_approval,
                'is_reapproval' => (bool) $e->is_reapproval,
                'previous_estimate_id' => $e->previous_estimate_id,
                'submitted_by' => $e->submitted_by,
                'submitted_at' => $e->submitted_at?->toIso8601String(),
                'approved_by' => $e->approved_by,
                'approved_at' => $e->approved_at?->toIso8601String(),
                'rejection_reason' => $e->rejection_reason,
                'notes' => $e->notes,
                'approvals' => $e->relationLoaded('approvals') ? $e->approvals->map(fn ($a) => [
                    'id' => $a->id,
                    'approval_level' => $a->approval_level,
                    'amount' => (float) $a->amount,
                    'status' => $a->status,
                    'is_reapproval' => (bool) $a->is_reapproval,
                    'approved_by' => $a->approved_by,
                    'approved_at' => $a->approved_at?->toIso8601String(),
                    'comments' => $a->comments,
                ])->values()->all() : [],
            ])->values()->all()
            : [];
        $payload['cost_record'] = null;
        if ($request->relationLoaded('costRecord') && $request->costRecord) {
            $cost = $request->costRecord;
            $payload['cost_record'] = [
                'id' => $cost->id,
                'cost_number' => $cost->cost_number,
                'estimate_id' => $cost->estimate_id,
                'labor_type' => $cost->labor_type,
                'labor_cost' => (float) $cost->labor_cost,
                'internal_staff_user_id' => $cost->internal_staff_user_id,
                'internal_hours' => (float) $cost->internal_hours,
                'internal_hourly_rate' => (float) $cost->internal_hourly_rate,
                'external_vendor_id' => $cost->external_vendor_id,
                'vendor_name' => $cost->vendor_name,
                'vendor_invoice_number' => $cost->vendor_invoice_number,
                'vendor_invoice_amount' => (float) $cost->vendor_invoice_amount,
                'parts_cost' => (float) $cost->parts_cost,
                'transportation_cost' => (float) $cost->transportation_cost,
                'other_cost' => (float) $cost->other_cost,
                'total_cost' => (float) $cost->total_cost,
                'invoice_file_path' => $cost->invoice_file_path,
                'payment_method' => $cost->payment_method,
                'payment_method_label' => AssetMaintenanceCostRecord::PAYMENT_METHODS[$cost->payment_method] ?? $cost->payment_method,
                'payment_date' => $cost->payment_date?->toDateString(),
                'department_id' => $cost->department_id,
                'cost_center' => $cost->cost_center,
                'status' => $cost->status,
                'status_label' => AssetMaintenanceCostRecord::STATUSES[$cost->status] ?? $cost->status,
                'accounting_voucher_id' => $cost->accounting_voucher_id,
                'posted_at' => $cost->posted_at?->toIso8601String(),
                'posted_by' => $cost->posted_by,
                'notes' => $cost->notes,
                'parts' => $cost->relationLoaded('parts') ? $cost->parts->map(fn ($p) => [
                    'id' => $p->id,
                    'part_name' => $p->part_name,
                    'description' => $p->description,
                    'part_number' => $p->part_number,
                    'quantity' => (float) $p->quantity,
                    'unit_price' => (float) $p->unit_price,
                    'total_price' => (float) $p->total_price,
                    'supplier_name' => $p->supplier_name,
                    'supplier_vendor_id' => $p->supplier_vendor_id,
                ])->values()->all() : [],
            ];
        }
        $payload['certificates'] = $request->relationLoaded('certificates')
            ? $request->certificates->map(fn ($c) => [
                'id' => $c->id,
                'certificate_number' => $c->certificate_number,
                'certificate_type' => $c->certificate_type,
                'certificate_type_label' => \App\Models\AssetMaintenanceCertificate::TYPES[$c->certificate_type] ?? $c->certificate_type,
                'title' => $c->title,
                'vendor_name' => $c->vendor_name,
                'issued_date' => $c->issued_date?->toDateString(),
                'expiry_date' => $c->expiry_date?->toDateString(),
                'certificate_file_path' => $c->certificate_file_path,
            ])->values()->all()
            : [];
        $payload['downtime_records'] = $request->relationLoaded('downtimeRecords')
            ? $request->downtimeRecords->map(fn (AssetDowntimeRecord $d) => $this->downtimePayload($d))->values()->all()
            : [];

        return $payload;
    }

    public function updatePayload(AssetMaintenanceUpdate $update): array
    {
        $creator = $update->relationLoaded('createdBy') ? $update->createdBy : null;

        return [
            'id' => $update->id,
            'request_id' => $update->request_id,
            'update_type' => $update->update_type,
            'update_type_label' => AssetMaintenanceUpdate::TYPES[$update->update_type] ?? $update->update_type,
            'from_status' => $update->from_status,
            'from_status_label' => $update->from_status ? (AssetMaintenanceRequest::STATUSES[$update->from_status] ?? $update->from_status) : null,
            'to_status' => $update->to_status,
            'to_status_label' => $update->to_status ? (AssetMaintenanceRequest::STATUSES[$update->to_status] ?? $update->to_status) : null,
            'comment' => $update->comment,
            'photos' => $update->photos ?? [],
            'created_by' => $update->created_by,
            'created_by_name' => $creator ? $this->assetUserName($creator) : null,
            'created_at' => $update->created_at?->toIso8601String(),
        ];
    }

    public function downtimePayload(AssetDowntimeRecord $record): array
    {
        $hours = $record->downtime_hours !== null
            ? (float) $record->downtime_hours
            : ($record->status === AssetDowntimeRecord::STATUS_OPEN && $record->downtime_start
                ? round(max(0, $record->downtime_start->diffInMinutes(now()) / 60), 2)
                : null);

        return [
            'id' => $record->id,
            'asset_id' => $record->asset_id,
            'request_id' => $record->request_id,
            'downtime_start' => $record->downtime_start?->toIso8601String(),
            'downtime_end' => $record->downtime_end?->toIso8601String(),
            'downtime_hours' => $hours,
            'reason' => $record->reason,
            'status' => $record->status,
            'status_label' => AssetDowntimeRecord::STATUSES[$record->status] ?? $record->status,
            'notes' => $record->notes,
        ];
    }

    protected function notificationVariables(AssetMaintenanceRequest $request, array $extra = []): array
    {
        $asset = $request->relationLoaded('asset') ? $request->asset : Asset::where('tenant_id', $request->tenant_id)->find($request->asset_id);
        $assetName = $asset?->name_en ?? '';
        $assetCode = $asset?->asset_code ?? '';
        $assignedName = $request->assigned_name;
        if (! $assignedName && $request->assigned_user_id) {
            $assignedName = $this->assetUserName(User::where('tenant_id', $request->tenant_id)->find($request->assigned_user_id));
        }
        if (! $assignedName && $request->assigned_vendor_id) {
            $assignedName = Vendor::where('tenant_id', $request->tenant_id)->find($request->assigned_vendor_id)?->name;
        }

        return array_merge([
            'asset_name' => $assetName,
            'asset_code' => $assetCode,
            'request_number' => $request->request_number,
            'issue_type' => AssetMaintenanceRequest::ISSUE_TYPES[$request->issue_type] ?? $request->issue_type,
            'issue_type_label' => AssetMaintenanceRequest::ISSUE_TYPES[$request->issue_type] ?? $request->issue_type,
            'issue_description' => $request->issue_description,
            'urgency_level' => AssetMaintenanceRequest::URGENCIES[$request->urgency_level] ?? $request->urgency_level,
            'urgency_label' => AssetMaintenanceRequest::URGENCIES[$request->urgency_level] ?? $request->urgency_level,
            'priority' => AssetMaintenanceRequest::PRIORITIES[$request->priority] ?? $request->priority,
            'status' => $request->status,
            'status_label' => AssetMaintenanceRequest::STATUSES[$request->status] ?? $request->status,
            'asset_location' => $request->asset_location,
            'requester_name' => $request->requester_name,
            'request_date' => $request->request_date?->toDateString(),
            'assigned_to' => $assignedName ?? 'Maintenance Team',
            'assignment_type' => $request->assignment_type,
            'assignment_type_label' => AssetMaintenanceRequest::ASSIGNMENT_TYPES[$request->assignment_type] ?? $request->assignment_type,
            'sla_hours' => $request->sla_hours,
            'sla_due_at' => $request->sla_due_at?->toIso8601String(),
            'school_name' => $this->schoolCodeForTenant($request->tenant_id),
            'date' => now()->toDateString(),
        ], $extra);
    }

    protected function notifySubmitted(string $tenantId, AssetMaintenanceRequest $request): void
    {
        try {
            $variables = $this->notificationVariables($request, [
                'message' => 'New maintenance request '.$request->request_number.' submitted for '.($request->asset?->asset_code ?? 'asset').'.',
            ]);
            app(NotificationEngine::class)->trigger($tenantId, 'asset.maintenance_request_submitted', $variables);
        } catch (\Throwable) {
            // Notification failures must never block maintenance operations.
        }
    }

    protected function notifyAssigned(string $tenantId, AssetMaintenanceRequest $request): void
    {
        try {
            $variables = $this->notificationVariables($request, [
                'message' => 'Maintenance request '.$request->request_number.' has been assigned to you.',
            ]);
            $context = $request->assigned_user_id ? ['user_ids' => [$request->assigned_user_id]] : [];
            app(NotificationEngine::class)->trigger($tenantId, 'asset.maintenance_request_assigned', $variables, $context);
        } catch (\Throwable) {
            // Notification failures must never block maintenance operations.
        }
    }

    protected function notifyStatusChange(string $tenantId, AssetMaintenanceRequest $request, string $oldStatus, ?string $comment): void
    {
        $variables = $this->notificationVariables($request, [
            'previous_status' => $oldStatus,
            'previous_status_label' => AssetMaintenanceRequest::STATUSES[$oldStatus] ?? $oldStatus,
            'comment' => $comment ?? '',
            'message' => 'Maintenance request '.$request->request_number.' status changed from '
                .(AssetMaintenanceRequest::STATUSES[$oldStatus] ?? $oldStatus).' to '
                .(AssetMaintenanceRequest::STATUSES[$request->status] ?? $request->status).'.',
        ]);
        try {
            if ($request->requested_by) {
                app(NotificationEngine::class)->trigger($tenantId, 'asset.maintenance_status_update', $variables, [
                    'user_ids' => [$request->requested_by],
                ]);
            }
        } catch (\Throwable) {
            // Notification failures must never block maintenance operations.
        }
        try {
            app(NotificationEngine::class)->trigger($tenantId, 'asset.maintenance_management_update', $variables);
        } catch (\Throwable) {
            // Notification failures must never block maintenance operations.
        }
    }

    protected function notifySlaBreached(string $tenantId, AssetMaintenanceRequest $request): void
    {
        try {
            $asset = Asset::where('tenant_id', $tenantId)->find($request->asset_id);
            $variables = $this->notificationVariables($request, [
                'message' => 'SLA breach escalation: maintenance request '.$request->request_number.' for '
                    .($asset?->asset_code ?? 'asset').' has exceeded its '.($request->urgency_level).' SLA.',
            ]);
            app(NotificationEngine::class)->trigger($tenantId, 'asset.maintenance_sla_breached', $variables);
        } catch (\Throwable) {
            // Notification failures must never block SLA escalation.
        }
    }
}
