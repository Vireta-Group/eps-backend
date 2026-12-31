<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetAllocation;
use App\Models\AssetMaintenanceRequest;
use App\Models\AssetReturnRequest;
use App\Models\User;
use App\Services\Asset\Concerns\AssetHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssetReturnService
{
    use AssetHelpers;

    public function meta(string $tenantId): array
    {
        $conditionCounts = AssetReturnRequest::where('tenant_id', $tenantId)
            ->selectRaw('condition_at_return, COUNT(*) as count')
            ->groupBy('condition_at_return')
            ->pluck('count', 'condition_at_return')
            ->map(fn ($count) => (int) $count)
            ->all();

        $chargeCounts = AssetReturnRequest::where('tenant_id', $tenantId)
            ->selectRaw('charge_process_status, COUNT(*) as count')
            ->groupBy('charge_process_status')
            ->pluck('count', 'charge_process_status')
            ->map(fn ($count) => (int) $count)
            ->all();

        $damageReturns = 0;
        foreach (AssetReturnRequest::RETURN_CONDITIONS as $key => $label) {
            if ($key !== AssetReturnRequest::CONDITION_GOOD) {
                $damageReturns += $conditionCounts[$key] ?? 0;
            }
        }

        return [
            'feature' => 'Asset Return',
            'return_conditions' => $this->keyOptions(AssetReturnRequest::RETURN_CONDITIONS),
            'damage_assessments' => $this->keyOptions(AssetReturnRequest::DAMAGE_ASSESSMENTS),
            'responsible_types' => $this->keyOptions(AssetReturnRequest::RESPONSIBLE_TYPES),
            'charge_process_types' => $this->keyOptions(AssetReturnRequest::CHARGE_PROCESS_TYPES),
            'charge_process_statuses' => $this->keyOptions(AssetReturnRequest::CHARGE_PROCESS_STATUSES),
            'post_return_statuses' => $this->keyOptions(AssetReturnRequest::POST_RETURN_STATUSES),
            'stats' => [
                'total_returns' => AssetReturnRequest::where('tenant_id', $tenantId)->count(),
                'damage_returns' => $damageReturns,
                'pending_charge_count' => $chargeCounts[AssetReturnRequest::CHARGE_STATUS_PENDING] ?? 0,
                'processed_charge_count' => $chargeCounts[AssetReturnRequest::CHARGE_STATUS_PROCESSED] ?? 0,
                'total_damage_charge' => round((float) AssetReturnRequest::where('tenant_id', $tenantId)->sum('damage_charge'), 2),
                'total_pending_charge' => round((float) AssetReturnRequest::where('tenant_id', $tenantId)
                    ->where('charge_process_status', AssetReturnRequest::CHARGE_STATUS_PENDING)
                    ->sum('damage_charge'), 2),
                'auto_maintenance_request_count' => AssetMaintenanceRequest::where('tenant_id', $tenantId)
                    ->where('auto_created', true)
                    ->count(),
                'condition_counts' => $conditionCounts,
                'charge_status_counts' => $chargeCounts,
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AssetReturnRequest::where('tenant_id', $tenantId)
            ->with($this->returnRelations());

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('return_number', 'ilike', "%{$search}%")
                    ->orWhere('returned_by_name', 'ilike', "%{$search}%")
                    ->orWhere('received_by_name', 'ilike', "%{$search}%")
                    ->orWhere('damage_description', 'ilike', "%{$search}%")
                    ->orWhere('notes', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($assetQuery) use ($search) {
                        $assetQuery->where('name_en', 'ilike', "%{$search}%")
                            ->orWhere('asset_code', 'ilike', "%{$search}%")
                            ->orWhere('category_asset_code', 'ilike', "%{$search}%");
                    });
            });
        }
        if (! empty($filters['condition_at_return'])) {
            $query->where('condition_at_return', (string) $filters['condition_at_return']);
        }
        if (! empty($filters['damage_assessment'])) {
            $query->where('damage_assessment', (string) $filters['damage_assessment']);
        }
        if (! empty($filters['charge_process_status'])) {
            $query->where('charge_process_status', (string) $filters['charge_process_status']);
        }
        if (! empty($filters['charge_process_type'])) {
            $query->where('charge_process_type', (string) $filters['charge_process_type']);
        }
        if (! empty($filters['post_return_status'])) {
            $query->where('post_return_status', (string) $filters['post_return_status']);
        }
        if (! empty($filters['asset_id'])) {
            $query->where('asset_id', (string) $filters['asset_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->where('return_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->where('return_date', '<=', (string) $filters['date_to']);
        }

        return $query
            ->orderByDesc('return_date')
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    public function create(string $tenantId, array $data, User $actor): array
    {
        return DB::transaction(function () use ($tenantId, $data, $actor) {
            $this->lockTenant($tenantId);
            $foundAsset = $this->findAsset($tenantId, (string) $data['asset_id']);
            $asset = Asset::where('tenant_id', $tenantId)->where('id', $foundAsset->id)->lockForUpdate()->first();
            if (! $asset) {
                abort(404);
            }

            if (! empty($data['allocation_id'])) {
                $foundAllocation = $this->findAssetAllocation($tenantId, (string) $data['allocation_id']);
                if ($foundAllocation->asset_id !== $asset->id) {
                    $this->fail('allocation_id', 'Selected allocation does not belong to this asset.');
                }
                if ($foundAllocation->status !== AssetAllocation::STATUS_ACTIVE) {
                    $this->fail('allocation_id', 'Selected allocation is not active.');
                }
                $allocation = AssetAllocation::where('tenant_id', $tenantId)
                    ->where('id', $foundAllocation->id)
                    ->lockForUpdate()
                    ->first();
                if (! $allocation) {
                    abort(404);
                }
            } else {
                $allocation = AssetAllocation::where('tenant_id', $tenantId)
                    ->where('asset_id', $asset->id)
                    ->where('status', AssetAllocation::STATUS_ACTIVE)
                    ->lockForUpdate()
                    ->first();
                if (! $allocation) {
                    $this->fail('asset_id', 'No active allocation found for this asset.');
                }
            }

            $returnDate = ! empty($data['return_date'])
                ? Carbon::parse((string) $data['return_date'])->toDateString()
                : now()->toDateString();
            if ($allocation->allocation_date && $returnDate < $allocation->allocation_date->toDateString()) {
                $this->fail('return_date', 'Return date cannot be before allocation date.');
            }

            $conditionReturn = (string) $data['condition_at_return'];
            if (! array_key_exists($conditionReturn, AssetReturnRequest::RETURN_CONDITIONS)) {
                $this->fail('condition_at_return', 'Invalid condition at return.');
            }
            $isGood = $conditionReturn === AssetReturnRequest::CONDITION_GOOD;

            $assessment = isset($data['damage_assessment']) && $data['damage_assessment'] !== ''
                ? (string) $data['damage_assessment']
                : $this->deriveDamageAssessment($conditionReturn);
            if (! array_key_exists($assessment, AssetReturnRequest::DAMAGE_ASSESSMENTS)) {
                $this->fail('damage_assessment', 'Invalid damage assessment.');
            }
            if (! $isGood && $assessment === AssetReturnRequest::ASSESSMENT_NO_DAMAGE) {
                $this->fail('damage_assessment', 'Damage assessment cannot be no damage when the returned condition is damaged or non-functional.');
            }
            $actualDamage = $assessment === AssetReturnRequest::ASSESSMENT_ACTUAL_DAMAGE;

            $damageDescription = $this->assetCleanString($data['damage_description'] ?? null);
            if (! $isGood && $damageDescription === null) {
                $this->fail('damage_description', 'Damage description is required when the asset is returned damaged or non-functional.');
            }
            $damagePhotos = $this->normalizeAssetEvidence($data['damage_photos'] ?? []);

            $repairCost = isset($data['repair_cost_estimate'])
                ? round((float) $data['repair_cost_estimate'], 2)
                : 0.0;
            $damageCharge = isset($data['damage_charge'])
                ? round((float) $data['damage_charge'], 2)
                : 0.0;
            if ($repairCost < 0 || $damageCharge < 0) {
                $this->fail('damage_charge', 'Damage cost and charge cannot be negative.');
            }

            $responsibleType = $this->assetCleanString($data['responsible_person_type'] ?? null);
            $responsibleId = $this->assetCleanString($data['responsible_person_id'] ?? null);
            $responsibleName = $this->assetCleanString($data['responsible_person_name'] ?? null);
            $requiresResponsible = $actualDamage || $damageCharge > 0;
            if ($requiresResponsible && $responsibleType === null) {
                if ($allocation->person_type === AssetReturnRequest::RESPONSIBLE_STUDENT) {
                    $responsibleType = AssetReturnRequest::RESPONSIBLE_STUDENT;
                } elseif (in_array($allocation->person_type, ['teacher', 'staff'], true)) {
                    $responsibleType = AssetReturnRequest::RESPONSIBLE_STAFF;
                } elseif ($allocation->person_type === 'department') {
                    $responsibleType = AssetReturnRequest::RESPONSIBLE_OTHER;
                }
                if ($responsibleType !== null) {
                    $responsibleId = $responsibleId ?? $allocation->person_id;
                    $responsibleName = $responsibleName ?? $allocation->person_name;
                }
            }
            if ($responsibleType !== null && ! array_key_exists($responsibleType, AssetReturnRequest::RESPONSIBLE_TYPES)) {
                $this->fail('responsible_person_type', 'Invalid responsible person type.');
            }
            if ($requiresResponsible && $responsibleType === null) {
                $this->fail('responsible_person_type', 'Responsible person is required when damage is assessed as actual damage or a damage charge applies.');
            }
            if ($responsibleType !== null && $responsibleName === null) {
                $responsibleName = $allocation->person_name ?? $allocation->recipient_name;
            }

            $chargeType = AssetReturnRequest::CHARGE_NONE;
            $chargeStatus = AssetReturnRequest::CHARGE_STATUS_NOT_APPLICABLE;
            if ($damageCharge > 0) {
                $chargeType = $this->deriveChargeProcessType($responsibleType);
                $chargeStatus = AssetReturnRequest::CHARGE_STATUS_PENDING;
            }

            $postReturnStatus = $this->derivePostReturnStatus($conditionReturn);
            $maintenanceRequired = ! $isGood;

            $returnedBy = $actor;
            if (! empty($data['returned_by'])) {
                $user = $this->resolveUser($tenantId, $data['returned_by']);
                if (! $user) {
                    $this->fail('returned_by', 'Returned by user was not found.');
                }
                $returnedBy = $user;
            }
            $receivedBy = $actor;
            if (! empty($data['received_by'])) {
                $user = $this->resolveUser($tenantId, $data['received_by']);
                if (! $user) {
                    $this->fail('received_by', 'Received by user was not found.');
                }
                $receivedBy = $user;
            }
            $returnedByName = $this->assetCleanString($data['returned_by_name'] ?? null) ?? $this->assetUserName($returnedBy);
            $receivedByName = $this->assetCleanString($data['received_by_name'] ?? null) ?? $this->assetUserName($receivedBy);
            $placeBeforeReturn = $this->assetAllocationPlace($allocation);

            $returnRequest = AssetReturnRequest::create([
                'tenant_id' => $tenantId,
                'allocation_id' => $allocation->id,
                'asset_id' => $asset->id,
                'return_number' => $this->nextReturnNumber($tenantId),
                'return_date' => $returnDate,
                'returned_by' => $returnedBy->id,
                'returned_by_name' => $returnedByName,
                'received_by' => $receivedBy->id,
                'received_by_name' => $receivedByName,
                'allocation_condition' => $allocation->condition_at_allocation,
                'condition_at_return' => $conditionReturn,
                'condition_degraded' => ! $isGood || $assessment !== AssetReturnRequest::ASSESSMENT_NO_DAMAGE,
                'damage_assessment' => $assessment,
                'damage_description' => $damageDescription,
                'damage_photos' => $damagePhotos,
                'notes' => $this->assetCleanString($data['notes'] ?? null),
                'responsible_person_type' => $responsibleType,
                'responsible_person_id' => $responsibleId,
                'responsible_person_name' => $responsibleName,
                'repair_cost_estimate' => $repairCost,
                'damage_charge' => $damageCharge,
                'charge_process_type' => $chargeType,
                'charge_process_status' => $chargeStatus,
                'charge_reference' => $this->assetCleanString($data['charge_reference'] ?? null),
                'charge_notes' => $this->assetCleanString($data['charge_notes'] ?? null),
                'charge_processed_at' => null,
                'charge_processed_by' => null,
                'post_return_status' => $postReturnStatus,
                'maintenance_required' => $maintenanceRequired,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $allocation->update([
                'status' => AssetAllocation::STATUS_RETURNED,
                'returned_at' => now(),
                'updated_by' => $actor->id,
            ]);

            $asset->update([
                'status' => $postReturnStatus,
                'location' => null,
                'updated_by' => $actor->id,
            ]);

            $maintenanceRequest = null;
            if ($maintenanceRequired) {
                $maintenanceUrgency = $this->deriveUrgency($conditionReturn);
                $maintenanceSla = $this->maintenanceSlaFor($maintenanceUrgency);
                $maintenanceRequest = AssetMaintenanceRequest::create([
                    'tenant_id' => $tenantId,
                    'asset_id' => $asset->id,
                    'return_request_id' => $returnRequest->id,
                    'request_number' => $this->nextMaintenanceRequestNumber($tenantId),
                    'request_type' => AssetMaintenanceRequest::REQUEST_TYPE_REPAIR,
                    'source' => $conditionReturn === AssetReturnRequest::CONDITION_NON_FUNCTIONAL
                        ? AssetMaintenanceRequest::SOURCE_RETURN_NON_FUNCTIONAL
                        : AssetMaintenanceRequest::SOURCE_RETURN_DAMAGE,
                    'issue_type' => $conditionReturn,
                    'issue_description' => $damageDescription,
                    'urgency_level' => $maintenanceUrgency,
                    'priority' => $maintenanceUrgency === AssetMaintenanceRequest::URGENCY_EMERGENCY
                        ? AssetMaintenanceRequest::PRIORITY_CRITICAL
                        : AssetMaintenanceRequest::PRIORITY_NORMAL,
                    'status' => AssetMaintenanceRequest::STATUS_SUBMITTED,
                    'requested_at' => now(),
                    'requester_name' => $this->assetUserName($actor),
                    'sla_hours' => $maintenanceSla['hours'],
                    'sla_due_at' => $maintenanceSla['due_at'],
                    'request_date' => $returnDate,
                    'requested_by' => $actor->id,
                    'asset_location' => $placeBeforeReturn,
                    'photos' => $damagePhotos,
                    'notes' => 'Auto-created from asset return '.$returnRequest->return_number,
                    'auto_created' => true,
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);

                $this->assetLogAudit($tenantId, $actor, 'asset_maintenance_request_created', 'asset_maintenance_request', $maintenanceRequest->id, null, [
                    'asset_id' => $asset->id,
                    'return_request_id' => $returnRequest->id,
                    'request_number' => $maintenanceRequest->request_number,
                    'source' => $maintenanceRequest->source,
                    'urgency_level' => $maintenanceRequest->urgency_level,
                ]);
            }

            $this->assetLogAudit($tenantId, $actor, 'asset_returned', 'asset_return_request', $returnRequest->id, null, [
                'asset_id' => $asset->id,
                'allocation_id' => $allocation->id,
                'return_number' => $returnRequest->return_number,
                'condition_at_return' => $conditionReturn,
                'damage_assessment' => $assessment,
                'post_return_status' => $postReturnStatus,
                'damage_charge' => $damageCharge,
                'maintenance_request_id' => $maintenanceRequest?->id,
            ]);

            return $this->payload($returnRequest->fresh(), true);
        });
    }

    public function show(string $tenantId, string $id): array
    {
        $returnRequest = $this->findAssetReturnRequest($tenantId, $id);

        return $this->payload($returnRequest, true);
    }

    public function processCharge(string $tenantId, string $id, array $data, User $actor): array
    {
        $existing = $this->findAssetReturnRequest($tenantId, $id);

        return DB::transaction(function () use ($tenantId, $existing, $data, $actor) {
            $returnRequest = AssetReturnRequest::where('tenant_id', $tenantId)
                ->where('id', $existing->id)
                ->lockForUpdate()
                ->first();
            if (! $returnRequest) {
                abort(404);
            }
            if ($returnRequest->charge_process_type === AssetReturnRequest::CHARGE_NONE
                || $returnRequest->charge_process_status === AssetReturnRequest::CHARGE_STATUS_NOT_APPLICABLE) {
                $this->fail('charge_process_status', 'No damage charge is applicable for this return.');
            }
            if ($returnRequest->charge_process_status === AssetReturnRequest::CHARGE_STATUS_PROCESSED) {
                $this->fail('charge_process_status', 'Damage charge has already been processed.');
            }

            $returnRequest->update([
                'charge_process_status' => AssetReturnRequest::CHARGE_STATUS_PROCESSED,
                'charge_reference' => $this->assetCleanString($data['charge_reference'] ?? null) ?? $returnRequest->charge_reference,
                'charge_notes' => $this->assetCleanString($data['charge_notes'] ?? null) ?? $returnRequest->charge_notes,
                'charge_processed_at' => now(),
                'charge_processed_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->assetLogAudit($tenantId, $actor, 'asset_damage_charge_processed', 'asset_return_request', $returnRequest->id, [
                'charge_process_status' => AssetReturnRequest::CHARGE_STATUS_PENDING,
            ], [
                'charge_process_status' => AssetReturnRequest::CHARGE_STATUS_PROCESSED,
                'charge_process_type' => $returnRequest->charge_process_type,
                'damage_charge' => round((float) $returnRequest->damage_charge, 2),
                'charge_reference' => $returnRequest->charge_reference,
            ]);

            return $this->payload($returnRequest->fresh(), true);
        });
    }

    protected function deriveDamageAssessment(string $conditionAtReturn): string
    {
        if ($conditionAtReturn === AssetReturnRequest::CONDITION_GOOD) {
            return AssetReturnRequest::ASSESSMENT_NO_DAMAGE;
        }
        if ($conditionAtReturn === AssetReturnRequest::CONDITION_MINOR_DAMAGE) {
            return AssetReturnRequest::ASSESSMENT_NORMAL_WEAR;
        }

        return AssetReturnRequest::ASSESSMENT_ACTUAL_DAMAGE;
    }

    protected function deriveChargeProcessType(?string $responsibleType): string
    {
        if ($responsibleType === AssetReturnRequest::RESPONSIBLE_STAFF) {
            return AssetReturnRequest::CHARGE_SALARY_DEDUCTION;
        }
        if ($responsibleType === AssetReturnRequest::RESPONSIBLE_STUDENT) {
            return AssetReturnRequest::CHARGE_STUDENT_FINE;
        }

        return AssetReturnRequest::CHARGE_MANUAL;
    }

    protected function derivePostReturnStatus(string $conditionAtReturn): string
    {
        if ($conditionAtReturn === AssetReturnRequest::CONDITION_GOOD) {
            return AssetReturnRequest::POST_STATUS_IDLE;
        }
        if ($conditionAtReturn === AssetReturnRequest::CONDITION_NON_FUNCTIONAL) {
            return AssetReturnRequest::POST_STATUS_MAINTENANCE_QUEUE;
        }

        return AssetReturnRequest::POST_STATUS_UNDER_REPAIR;
    }

    protected function deriveUrgency(string $conditionAtReturn): string
    {
        if ($conditionAtReturn === AssetReturnRequest::CONDITION_NON_FUNCTIONAL) {
            return AssetMaintenanceRequest::URGENCY_CRITICAL;
        }
        if ($conditionAtReturn === AssetReturnRequest::CONDITION_MAJOR_DAMAGE) {
            return AssetMaintenanceRequest::URGENCY_URGENT;
        }

        return AssetMaintenanceRequest::URGENCY_NORMAL;
    }

    protected function resolveUser(string $tenantId, mixed $userId): ?User
    {
        $userId = $this->assetCleanString($userId);
        if ($userId === null || ! Str::isUuid($userId)) {
            return null;
        }

        return User::where('tenant_id', $tenantId)->find($userId);
    }

    protected function returnRelations(): array
    {
        return [
            'asset:id,asset_code,category_asset_code,name_en,name_bn,category_id,status,location,purchase_price,serial_number,model_number',
            'allocation:id,asset_id,allocation_type,location_type,location_name,location_floor,person_type,person_id,person_name,department_id,recipient_user_id,recipient_name,allocation_date,condition_at_allocation,purpose,status',
            'returnedBy:id,name_en,name_bn,email',
            'receivedBy:id,name_en,name_bn,email',
            'chargeProcessedBy:id,name_en,name_bn,email',
            'maintenanceRequest',
        ];
    }

    protected function payload(AssetReturnRequest $returnRequest, bool $detail = false): array
    {
        $returnRequest->loadMissing($this->returnRelations());
        $asset = $returnRequest->asset;
        $allocation = $returnRequest->allocation;
        $maintenance = $returnRequest->maintenanceRequest;

        $data = [
            'id' => $returnRequest->id,
            'return_number' => $returnRequest->return_number,
            'allocation_id' => $returnRequest->allocation_id,
            'allocation' => $allocation ? [
                'id' => $allocation->id,
                'allocation_type' => $allocation->allocation_type,
                'location_type' => $allocation->location_type,
                'location_name' => $allocation->location_name,
                'person_type' => $allocation->person_type,
                'person_id' => $allocation->person_id,
                'person_name' => $allocation->person_name,
                'recipient_name' => $allocation->recipient_name,
                'location_or_person' => $this->assetAllocationPlace($allocation),
                'allocation_date' => $allocation->allocation_date?->toDateString(),
                'condition_at_allocation' => $allocation->condition_at_allocation,
                'purpose' => $allocation->purpose,
            ] : null,
            'asset_id' => $returnRequest->asset_id,
            'asset' => $asset ? [
                'id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'category_asset_code' => $asset->category_asset_code,
                'name_en' => $asset->name_en,
                'name_bn' => $asset->name_bn,
                'status' => $asset->status,
                'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                'location' => $asset->location,
            ] : null,
            'return_date' => $returnRequest->return_date?->toDateString(),
            'returned_by' => $returnRequest->returned_by,
            'returned_by_name' => $returnRequest->returned_by_name ?? $this->assetUserName($returnRequest->returnedBy),
            'received_by' => $returnRequest->received_by,
            'received_by_name' => $returnRequest->received_by_name ?? $this->assetUserName($returnRequest->receivedBy),
            'allocation_condition' => $returnRequest->allocation_condition,
            'allocation_condition_label' => AssetAllocation::CONDITIONS[$returnRequest->allocation_condition] ?? $returnRequest->allocation_condition,
            'condition_at_return' => $returnRequest->condition_at_return,
            'condition_at_return_label' => AssetReturnRequest::RETURN_CONDITIONS[$returnRequest->condition_at_return] ?? $returnRequest->condition_at_return,
            'condition_degraded' => (bool) $returnRequest->condition_degraded,
            'damage_assessment' => $returnRequest->damage_assessment,
            'damage_assessment_label' => $returnRequest->damage_assessment
                ? (AssetReturnRequest::DAMAGE_ASSESSMENTS[$returnRequest->damage_assessment] ?? $returnRequest->damage_assessment)
                : null,
            'damage_description' => $returnRequest->damage_description,
            'damage_photos' => $returnRequest->damage_photos ?? [],
            'notes' => $returnRequest->notes,
            'responsible_person_type' => $returnRequest->responsible_person_type,
            'responsible_person_type_label' => $returnRequest->responsible_person_type
                ? (AssetReturnRequest::RESPONSIBLE_TYPES[$returnRequest->responsible_person_type] ?? $returnRequest->responsible_person_type)
                : null,
            'responsible_person_id' => $returnRequest->responsible_person_id,
            'responsible_person_name' => $returnRequest->responsible_person_name,
            'repair_cost_estimate' => round((float) $returnRequest->repair_cost_estimate, 2),
            'damage_charge' => round((float) $returnRequest->damage_charge, 2),
            'charge_process_type' => $returnRequest->charge_process_type,
            'charge_process_type_label' => AssetReturnRequest::CHARGE_PROCESS_TYPES[$returnRequest->charge_process_type] ?? $returnRequest->charge_process_type,
            'charge_process_status' => $returnRequest->charge_process_status,
            'charge_process_status_label' => AssetReturnRequest::CHARGE_PROCESS_STATUSES[$returnRequest->charge_process_status] ?? $returnRequest->charge_process_status,
            'charge_reference' => $returnRequest->charge_reference,
            'charge_notes' => $returnRequest->charge_notes,
            'charge_processed_at' => $returnRequest->charge_processed_at?->toIso8601String(),
            'charge_processed_by' => $returnRequest->charge_processed_by,
            'charge_processed_by_name' => $this->assetUserName($returnRequest->chargeProcessedBy),
            'post_return_status' => $returnRequest->post_return_status,
            'post_return_status_label' => AssetReturnRequest::POST_RETURN_STATUSES[$returnRequest->post_return_status] ?? $returnRequest->post_return_status,
            'maintenance_required' => (bool) $returnRequest->maintenance_required,
            'maintenance_request' => $maintenance ? [
                'id' => $maintenance->id,
                'request_number' => $maintenance->request_number,
                'source' => $maintenance->source,
                'issue_type' => $maintenance->issue_type,
                'issue_description' => $maintenance->issue_description,
                'urgency_level' => $maintenance->urgency_level,
                'status' => $maintenance->status,
                'request_date' => $maintenance->request_date?->toDateString(),
                'auto_created' => (bool) $maintenance->auto_created,
            ] : null,
            'created_at' => $returnRequest->created_at?->toIso8601String(),
            'updated_at' => $returnRequest->updated_at?->toIso8601String(),
        ];

        if ($detail) {
            $data['process_charge_url'] = $returnRequest->charge_process_status === AssetReturnRequest::CHARGE_STATUS_PENDING
                ? '/api/asset-management/returns/'.$returnRequest->id.'/process-charge'
                : null;
        }

        return $data;
    }
}
