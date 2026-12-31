<?php

namespace App\Services\Asset;

use App\Models\AccountingVoucher;
use App\Models\Asset;
use App\Models\AssetDisposal;
use App\Models\AssetDisposalApproval;
use App\Models\AssetDisposalCommittee;
use App\Models\User;
use App\Services\Accounting\AccountingLedgerService;
use App\Services\Asset\Concerns\AssetHelpers;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AssetDisposalService
{
    use AssetHelpers;

    public function __construct(protected AccountingLedgerService $ledger)
    {
    }

    public function meta(string $tenantId): array
    {
        $methodsByType = [];
        foreach (AssetDisposal::TYPE_METHODS as $type => $methods) {
            $methodsByType[$type] = collect($methods)->map(fn ($method) => [
                'value' => $method,
                'label' => AssetDisposal::METHODS[$method] ?? $method,
            ])->values()->all();
        }

        return [
            'feature' => 'Asset Disposal',
            'disposal_types' => $this->keyOptions(AssetDisposal::TYPES),
            'disposal_methods' => $this->keyOptions(AssetDisposal::METHODS),
            'methods_by_type' => $methodsByType,
            'reasons' => $this->keyOptions(AssetDisposal::REASONS),
            'statuses' => $this->keyOptions(AssetDisposal::STATUSES),
            'approval_levels' => $this->keyOptions(AssetDisposal::APPROVAL_LEVELS),
            'payment_methods' => $this->keyOptions(Asset::PAYMENT_METHODS),
            'donation_recipient_types' => $this->keyOptions(AssetDisposal::DONATION_RECIPIENT_TYPES),
            'transfer_destination_types' => $this->keyOptions(AssetDisposal::TRANSFER_DESTINATION_TYPES),
            'document_types' => $this->keyOptions(AssetDisposal::DOCUMENT_TYPES),
            'checklist' => collect(AssetDisposal::CHECKLIST_KEYS)->map(fn ($label, $key) => [
                'key' => $key,
                'label' => $label,
            ])->values()->all(),
            'gain_loss_types' => [
                ['value' => AssetDisposal::GAIN_LOSS_GAIN, 'label' => 'Gain'],
                ['value' => AssetDisposal::GAIN_LOSS_LOSS, 'label' => 'Loss'],
                ['value' => AssetDisposal::GAIN_LOSS_NONE, 'label' => 'No Gain/Loss'],
            ],
            'approval_thresholds' => [
                'low_max' => AssetDisposal::THRESHOLD_LOW_MAX,
                'medium_max' => AssetDisposal::THRESHOLD_MEDIUM_MAX,
                'low_level' => AssetDisposal::LEVEL_ADMIN,
                'medium_level' => AssetDisposal::LEVEL_PRINCIPAL,
                'high_level' => AssetDisposal::LEVEL_MANAGING_COMMITTEE,
                'description' => 'Book Value below 10,000: Admin; 10,000 to 50,000: Principal; above 50,000: Managing Committee.',
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AssetDisposal::where('asset_disposals.tenant_id', $tenantId)
            ->with([
                'asset:id,asset_code,name_en,status,category_id,location,purchase_date,purchase_price,current_book_value',
                'asset.category:id,name_en,code',
                'latestCommittee:id,disposal_id,committee_number,name,status',
            ]);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search, $tenantId) {
                $q->where('asset_disposals.disposal_number', 'ilike', "%{$search}%")
                    ->orWhere('asset_disposals.buyer_name', 'ilike', "%{$search}%")
                    ->orWhere('asset_disposals.donation_recipient_name', 'ilike', "%{$search}%")
                    ->orWhere('asset_disposals.scrap_dealer_name', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($assetQuery) use ($search, $tenantId) {
                        $assetQuery->where('tenant_id', $tenantId)
                            ->where(function ($inner) use ($search) {
                                $inner->where('asset_code', 'ilike', "%{$search}%")
                                    ->orWhere('name_en', 'ilike', "%{$search}%")
                                    ->orWhere('name_bn', 'ilike', "%{$search}%");
                            });
                    });
            });
        }
        if (! empty($filters['status'])) {
            $query->where('asset_disposals.status', (string) $filters['status']);
        }
        if (! empty($filters['disposal_type'])) {
            $query->where('asset_disposals.disposal_type', (string) $filters['disposal_type']);
        }
        if (! empty($filters['disposal_method'])) {
            $query->where('asset_disposals.disposal_method', (string) $filters['disposal_method']);
        }
        if (! empty($filters['reason'])) {
            $query->where('asset_disposals.reason', (string) $filters['reason']);
        }
        if (! empty($filters['approval_level'])) {
            $query->where('asset_disposals.approval_level', (string) $filters['approval_level']);
        }
        if (! empty($filters['asset_id'])) {
            $query->where('asset_disposals.asset_id', (string) $filters['asset_id']);
        }
        if (! empty($filters['category_id'])) {
            $categoryIds = $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id']);
            $query->whereHas('asset', fn ($q) => $q->where('tenant_id', $tenantId)->whereIn('category_id', $categoryIds));
        }
        if (! empty($filters['accounting_status'])) {
            $query->where('asset_disposals.accounting_status', (string) $filters['accounting_status']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('asset_disposals.disposal_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('asset_disposals.disposal_date', '<=', (string) $filters['date_to']);
        }

        $sortBy = (string) ($filters['sort_by'] ?? 'created_at');
        $allowedSort = ['created_at', 'updated_at', 'disposal_date', 'disposal_number', 'disposal_value', 'gain_loss_amount', 'status'];
        if (! in_array($sortBy, $allowedSort, true)) {
            $sortBy = 'created_at';
        }
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        return $query->orderBy('asset_disposals.'.$sortBy, $sortDir)
            ->orderByDesc('asset_disposals.id')
            ->paginate($perPage)
            ->through(fn (AssetDisposal $disposal) => $this->payload($disposal, false));
    }

    public function show(string $tenantId, string $id): array
    {
        $disposal = $this->findAssetDisposal($tenantId, $id);
        $disposal->load([
            'asset:id,asset_code,name_en,name_bn,status,category_id,location,department_id,purchase_date,purchase_price,accumulated_depreciation,current_book_value,serial_number,model_number',
            'asset.category:id,name_en,code',
            'approvals.decidedBy:id,name_en,username,email',
            'committees.members',
            'accountingVoucher.entries',
            'disposedBy:id,name_en,username,email',
            'approvedBy:id,name_en,username,email',
            'submittedBy:id,name_en,username,email',
            'createdBy:id,name_en,username,email',
        ]);

        return $this->payload($disposal, true);
    }

    public function create(string $tenantId, array $data, User $actor): array
    {
        $asset = $this->findAsset($tenantId, (string) ($data['asset_id'] ?? ''));
        if ($asset->status === Asset::STATUS_DISPOSED) {
            $this->fail('asset_id', 'This asset is already disposed.');
        }
        $openExists = AssetDisposal::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->whereIn('status', [
                AssetDisposal::STATUS_DRAFT,
                AssetDisposal::STATUS_PENDING_APPROVAL,
                AssetDisposal::STATUS_APPROVED,
                AssetDisposal::STATUS_DEFERRED,
                AssetDisposal::STATUS_ALTERNATIVE_RECOMMENDED,
            ])
            ->exists();
        if ($openExists) {
            $this->fail('asset_id', 'An active disposal request already exists for this asset.');
        }

        $snapshot = $this->snapshotForAsset($asset);
        $type = (string) ($data['disposal_type'] ?? '');
        $method = (string) ($data['disposal_method'] ?? '');
        $this->assertTypeAndMethod($type, $method);
        $reason = (string) ($data['reason'] ?? '');
        $this->assertReason($reason, $data['custom_reason'] ?? null);
        $disposalValue = $this->resolveDisposalValue($type, $data);
        [$gainLossType, $gainLossAmount] = $this->calculateGainLoss($disposalValue, $snapshot['current_book_value']);

        $disposal = DB::transaction(function () use ($tenantId, $asset, $snapshot, $type, $method, $reason, $disposalValue, $gainLossType, $gainLossAmount, $data, $actor) {
            $this->lockTenant($tenantId);
            $disposal = AssetDisposal::create([
                'tenant_id' => $tenantId,
                'asset_id' => $asset->id,
                'disposal_number' => $this->nextDisposalNumber($tenantId),
                'disposal_type' => $type,
                'disposal_method' => $method,
                'disposal_date' => Carbon::parse((string) $data['disposal_date'])->toDateString(),
                'reason' => $reason,
                'custom_reason' => $this->assetCleanString($data['custom_reason'] ?? null),
                'original_cost' => $snapshot['original_cost'],
                'accumulated_depreciation' => $snapshot['accumulated_depreciation'],
                'current_book_value' => $snapshot['current_book_value'],
                'estimated_value' => array_key_exists('estimated_value', $data) && $data['estimated_value'] !== null
                    ? round((float) $data['estimated_value'], 2)
                    : $snapshot['current_book_value'],
                'disposal_value' => $disposalValue,
                'scrap_value' => round(max(0, (float) ($data['scrap_value'] ?? 0)), 2),
                'gain_loss_amount' => $gainLossAmount,
                'gain_loss_type' => $gainLossType,
                'buyer_name' => $this->assetCleanString($data['buyer_name'] ?? null),
                'buyer_contact' => $this->assetCleanString($data['buyer_contact'] ?? null),
                'buyer_organization' => $this->assetCleanString($data['buyer_organization'] ?? null),
                'buyer_address' => $this->assetCleanString($data['buyer_address'] ?? null),
                'payment_method' => $this->assetCleanString($data['payment_method'] ?? null),
                'payment_date' => ! empty($data['payment_date']) ? Carbon::parse((string) $data['payment_date'])->toDateString() : null,
                'donation_recipient_name' => $this->assetCleanString($data['donation_recipient_name'] ?? null),
                'donation_recipient_type' => $this->assetCleanString($data['donation_recipient_type'] ?? null),
                'donation_recipient_contact' => $this->assetCleanString($data['donation_recipient_contact'] ?? null),
                'scrap_dealer_name' => $this->assetCleanString($data['scrap_dealer_name'] ?? null),
                'scrap_dealer_contact' => $this->assetCleanString($data['scrap_dealer_contact'] ?? null),
                'police_report_reference' => $this->assetCleanString($data['police_report_reference'] ?? null),
                'insurance_claim_reference' => $this->assetCleanString($data['insurance_claim_reference'] ?? null),
                'insurance_claim_amount' => array_key_exists('insurance_claim_amount', $data) && $data['insurance_claim_amount'] !== null
                    ? round((float) $data['insurance_claim_amount'], 2)
                    : null,
                'transfer_destination_type' => $this->assetCleanString($data['transfer_destination_type'] ?? null),
                'transfer_destination_name' => $this->assetCleanString($data['transfer_destination_name'] ?? null),
                'exchange_new_asset_description' => $this->assetCleanString($data['exchange_new_asset_description'] ?? null),
                'exchange_value' => array_key_exists('exchange_value', $data) && $data['exchange_value'] !== null
                    ? round((float) $data['exchange_value'], 2)
                    : null,
                'related_documents' => $this->normalizeDocuments($data['related_documents'] ?? null),
                'supporting_evidence' => $this->normalizeAssetEvidence($data['supporting_evidence'] ?? null),
                'disposed_by' => $this->validUserIdOrNull($tenantId, $data['disposed_by'] ?? null),
                'witness_user_id' => $this->validUserIdOrNull($tenantId, $data['witness_user_id'] ?? null),
                'witness_name' => $this->assetCleanString($data['witness_name'] ?? null),
                'witness_contact' => $this->assetCleanString($data['witness_contact'] ?? null),
                'remarks' => $this->assetCleanString($data['remarks'] ?? null),
                'asset_returned' => (bool) ($data['asset_returned'] ?? false),
                'data_wiped' => (bool) ($data['data_wiped'] ?? false),
                'license_deactivated' => (bool) ($data['license_deactivated'] ?? false),
                'insurance_cancelled' => (bool) ($data['insurance_cancelled'] ?? false),
                'registration_cancelled' => (bool) ($data['registration_cancelled'] ?? false),
                'photo_documentation' => (bool) ($data['photo_documentation'] ?? false),
                'valuation_done' => (bool) ($data['valuation_done'] ?? false),
                'approval_obtained' => (bool) ($data['approval_obtained'] ?? false),
                'status' => AssetDisposal::STATUS_DRAFT,
                'auto_post' => (bool) ($data['auto_post'] ?? true),
                'accounting_status' => AssetDisposal::ACCOUNTING_PENDING,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_created', 'asset_disposal', $disposal->id, null, [
                'disposal_number' => $disposal->disposal_number,
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'disposal_type' => $type,
                'disposal_method' => $method,
                'disposal_date' => $disposal->disposal_date?->toDateString(),
                'current_book_value' => (float) $disposal->current_book_value,
                'disposal_value' => (float) $disposal->disposal_value,
                'gain_loss_type' => $gainLossType,
                'gain_loss_amount' => (float) $gainLossAmount,
            ]);

            return $disposal;
        });

        if ((bool) ($data['submit_now'] ?? false)) {
            return $this->submit($tenantId, $disposal->id, $actor);
        }

        return $this->show($tenantId, $disposal->id);
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $disposal = $this->findAssetDisposal($tenantId, $id);
        if (! in_array($disposal->status, [
            AssetDisposal::STATUS_DRAFT,
            AssetDisposal::STATUS_DEFERRED,
            AssetDisposal::STATUS_ALTERNATIVE_RECOMMENDED,
        ], true)) {
            $this->fail('status', 'Only draft, deferred or alternative-recommended disposal requests can be updated.');
        }
        $old = $this->payload($disposal, false);
        $type = (string) ($data['disposal_type'] ?? $disposal->disposal_type);
        $method = (string) ($data['disposal_method'] ?? $disposal->disposal_method);
        $this->assertTypeAndMethod($type, $method);
        $reason = (string) ($data['reason'] ?? $disposal->reason);
        $customReason = array_key_exists('custom_reason', $data)
            ? $this->assetCleanString($data['custom_reason'])
            : $disposal->custom_reason;
        $this->assertReason($reason, $customReason);
        $source = array_merge([
            'disposal_value' => $disposal->disposal_value,
            'scrap_value' => $disposal->scrap_value,
            'exchange_value' => $disposal->exchange_value,
        ], $data);
        $source['disposal_type'] = $type;
        $disposalValue = $this->resolveDisposalValue($type, $source);
        [$gainLossType, $gainLossAmount] = $this->calculateGainLoss($disposalValue, (float) $disposal->current_book_value);

        DB::transaction(function () use ($tenantId, $disposal, $data, $type, $method, $reason, $customReason, $disposalValue, $gainLossType, $gainLossAmount, $actor, $old) {
            $this->lockTenant($tenantId);
            $payload = [
                'disposal_type' => $type,
                'disposal_method' => $method,
                'reason' => $reason,
                'custom_reason' => $customReason,
                'disposal_value' => $disposalValue,
                'scrap_value' => round(max(0, (float) ($data['scrap_value'] ?? $disposal->scrap_value)), 2),
                'gain_loss_type' => $gainLossType,
                'gain_loss_amount' => $gainLossAmount,
                'updated_by' => $actor->id,
            ];
            $stringFields = [
                'buyer_name', 'buyer_contact', 'buyer_organization', 'buyer_address', 'payment_method',
                'donation_recipient_name', 'donation_recipient_type', 'donation_recipient_contact',
                'scrap_dealer_name', 'scrap_dealer_contact', 'police_report_reference',
                'insurance_claim_reference', 'transfer_destination_type', 'transfer_destination_name',
                'exchange_new_asset_description', 'witness_name', 'witness_contact', 'remarks',
            ];
            foreach ($stringFields as $field) {
                if (array_key_exists($field, $data)) {
                    $payload[$field] = $this->assetCleanString($data[$field]);
                }
            }
            if (array_key_exists('disposal_date', $data) && $data['disposal_date'] !== null) {
                $payload['disposal_date'] = Carbon::parse((string) $data['disposal_date'])->toDateString();
            }
            if (array_key_exists('estimated_value', $data)) {
                $payload['estimated_value'] = $data['estimated_value'] !== null ? round((float) $data['estimated_value'], 2) : null;
            }
            if (array_key_exists('payment_date', $data)) {
                $payload['payment_date'] = ! empty($data['payment_date']) ? Carbon::parse((string) $data['payment_date'])->toDateString() : null;
            }
            if (array_key_exists('insurance_claim_amount', $data)) {
                $payload['insurance_claim_amount'] = $data['insurance_claim_amount'] !== null ? round((float) $data['insurance_claim_amount'], 2) : null;
            }
            if (array_key_exists('exchange_value', $data)) {
                $payload['exchange_value'] = $data['exchange_value'] !== null ? round((float) $data['exchange_value'], 2) : null;
            }
            if (array_key_exists('related_documents', $data)) {
                $payload['related_documents'] = $this->normalizeDocuments($data['related_documents']);
            }
            if (array_key_exists('supporting_evidence', $data)) {
                $payload['supporting_evidence'] = $this->normalizeAssetEvidence($data['supporting_evidence']);
            }
            if (array_key_exists('disposed_by', $data)) {
                $payload['disposed_by'] = $this->validUserIdOrNull($tenantId, $data['disposed_by']);
            }
            if (array_key_exists('witness_user_id', $data)) {
                $payload['witness_user_id'] = $this->validUserIdOrNull($tenantId, $data['witness_user_id']);
            }
            if (array_key_exists('auto_post', $data)) {
                $payload['auto_post'] = (bool) $data['auto_post'];
            }
            foreach (array_keys(AssetDisposal::CHECKLIST_KEYS) as $checklistKey) {
                if (array_key_exists($checklistKey, $data)) {
                    $payload[$checklistKey] = (bool) $data[$checklistKey];
                }
            }
            $disposal->update($payload);

            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_updated', 'asset_disposal', $disposal->id, [
                'disposal_type' => $old['disposal_type'] ?? null,
                'disposal_method' => $old['disposal_method'] ?? null,
                'disposal_value' => $old['disposal_value'] ?? null,
                'gain_loss_type' => $old['gain_loss_type'] ?? null,
                'gain_loss_amount' => $old['gain_loss_amount'] ?? null,
            ], [
                'disposal_number' => $disposal->disposal_number,
                'disposal_type' => $type,
                'disposal_method' => $method,
                'disposal_value' => $disposalValue,
                'gain_loss_type' => $gainLossType,
                'gain_loss_amount' => $gainLossAmount,
            ]);
        });

        return $this->show($tenantId, $disposal->id);
    }

    public function submit(string $tenantId, string $id, User $actor): array
    {
        $disposal = $this->findAssetDisposal($tenantId, $id);
        if (! in_array($disposal->status, [
            AssetDisposal::STATUS_DRAFT,
            AssetDisposal::STATUS_DEFERRED,
            AssetDisposal::STATUS_ALTERNATIVE_RECOMMENDED,
        ], true)) {
            $this->fail('status', 'Only draft, deferred or alternative-recommended requests can be submitted for approval.');
        }
        $asset = $this->findAsset($tenantId, $disposal->asset_id);
        if ($asset->status === Asset::STATUS_DISPOSED) {
            $this->fail('asset_id', 'This asset is already disposed.');
        }
        $this->assertTypeAndMethod($disposal->disposal_type, $disposal->disposal_method);
        $this->assertReason($disposal->reason, $disposal->custom_reason);
        $snapshot = $this->snapshotForAsset($asset);
        $disposalValue = $this->resolveDisposalValue($disposal->disposal_type, [
            'disposal_value' => $disposal->disposal_value,
            'scrap_value' => $disposal->scrap_value,
            'exchange_value' => $disposal->exchange_value,
        ]);
        [$gainLossType, $gainLossAmount] = $this->calculateGainLoss($disposalValue, $snapshot['current_book_value']);
        $level = $this->disposalApprovalLevelFor($snapshot['current_book_value']);
        $oldStatus = $disposal->status;

        DB::transaction(function () use ($tenantId, $disposal, $snapshot, $disposalValue, $gainLossType, $gainLossAmount, $level, $oldStatus, $actor) {
            $this->lockTenant($tenantId);
            $locked = AssetDisposal::where('tenant_id', $tenantId)->whereKey($disposal->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'original_cost' => $snapshot['original_cost'],
                'accumulated_depreciation' => $snapshot['accumulated_depreciation'],
                'current_book_value' => $snapshot['current_book_value'],
                'estimated_value' => $locked->estimated_value !== null ? $locked->estimated_value : $snapshot['current_book_value'],
                'disposal_value' => $disposalValue,
                'gain_loss_type' => $gainLossType,
                'gain_loss_amount' => $gainLossAmount,
                'approval_level' => $level,
                'status' => AssetDisposal::STATUS_PENDING_APPROVAL,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'approved_by' => null,
                'approved_at' => null,
                'rejection_reason' => null,
                'defer_review_date' => null,
                'alternative_action' => null,
                'updated_by' => $actor->id,
            ]);
            AssetDisposalApproval::where('tenant_id', $tenantId)
                ->where('disposal_id', $locked->id)
                ->where('decision', AssetDisposalApproval::DECISION_PENDING)
                ->delete();
            AssetDisposalApproval::create([
                'tenant_id' => $tenantId,
                'disposal_id' => $locked->id,
                'approval_level' => $level,
                'amount' => $snapshot['current_book_value'],
                'decision' => AssetDisposalApproval::DECISION_PENDING,
            ]);
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_submitted', 'asset_disposal', $locked->id, [
                'status' => $oldStatus,
            ], [
                'disposal_number' => $locked->disposal_number,
                'asset_id' => $locked->asset_id,
                'disposal_type' => $locked->disposal_type,
                'disposal_value' => $disposalValue,
                'current_book_value' => $snapshot['current_book_value'],
                'approval_level' => $level,
                'status' => AssetDisposal::STATUS_PENDING_APPROVAL,
            ]);
        });

        $disposal = $this->findAssetDisposal($tenantId, $id);
        $this->notifySubmitted($tenantId, $disposal, $actor);

        return $this->show($tenantId, $id);
    }

    public function decide(string $tenantId, string $id, array $data, User $actor): array
    {
        $disposal = $this->findAssetDisposal($tenantId, $id);
        if ($disposal->status !== AssetDisposal::STATUS_PENDING_APPROVAL) {
            $this->fail('status', 'Only pending approval disposal requests can be decided.');
        }
        $decision = strtolower(trim((string) ($data['decision'] ?? '')));
        if (! in_array($decision, ['approve', 'reject', 'defer', 'alternative'], true)) {
            $this->fail('decision', 'Decision must be approve, reject, defer or alternative.');
        }
        $level = (string) $disposal->approval_level;
        if (! $this->canDecide($actor, $level)) {
            $this->fail('approval', 'You are not authorized to approve this disposal level ('.(AssetDisposal::APPROVAL_LEVELS[$level] ?? $level).').');
        }
        $comments = $this->assetCleanString($data['comments'] ?? null) ?? $this->assetCleanString($data['rejection_reason'] ?? null);
        $reviewDate = ! empty($data['review_date']) ? Carbon::parse((string) $data['review_date'])->toDateString() : null;
        $alternativeAction = $this->assetCleanString($data['alternative_action'] ?? null) ?? $comments;
        if ($decision === 'reject' && $comments === null) {
            $this->fail('comments', 'Rejection reason is required.');
        }
        if ($decision === 'defer' && $reviewDate === null) {
            $this->fail('review_date', 'Defer review date is required.');
        }
        if ($decision === 'alternative' && $alternativeAction === null) {
            $this->fail('alternative_action', 'Alternative action recommendation is required.');
        }

        $oldStatus = $disposal->status;
        $newStatus = match ($decision) {
            'approve' => AssetDisposal::STATUS_APPROVED,
            'reject' => AssetDisposal::STATUS_REJECTED,
            'defer' => AssetDisposal::STATUS_DEFERRED,
            default => AssetDisposal::STATUS_ALTERNATIVE_RECOMMENDED,
        };
        $auditAction = match ($decision) {
            'approve' => 'asset_disposal_approved',
            'reject' => 'asset_disposal_rejected',
            'defer' => 'asset_disposal_deferred',
            default => 'asset_disposal_alternative_recommended',
        };

        DB::transaction(function () use ($tenantId, $disposal, $decision, $newStatus, $comments, $reviewDate, $alternativeAction, $auditAction, $oldStatus, $actor) {
            $this->lockTenant($tenantId);
            $locked = AssetDisposal::where('tenant_id', $tenantId)->whereKey($disposal->id)->lockForUpdate()->firstOrFail();
            $update = [
                'status' => $newStatus,
                'updated_by' => $actor->id,
            ];
            if ($decision === 'approve') {
                $update['approved_by'] = $actor->id;
                $update['approved_at'] = now();
                $update['rejection_reason'] = null;
            } elseif ($decision === 'reject') {
                $update['rejection_reason'] = $comments;
            } elseif ($decision === 'defer') {
                $update['defer_review_date'] = $reviewDate;
            } else {
                $update['alternative_action'] = $alternativeAction;
            }
            $locked->update($update);
            AssetDisposalApproval::where('tenant_id', $tenantId)
                ->where('disposal_id', $locked->id)
                ->where('decision', AssetDisposalApproval::DECISION_PENDING)
                ->update([
                    'decision' => $decision,
                    'comments' => $comments,
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                    'review_date' => $decision === 'defer' ? $reviewDate : null,
                    'alternative_action' => $decision === 'alternative' ? $alternativeAction : null,
                    'updated_at' => now(),
                ]);
            $this->assetLogAudit($tenantId, $actor, $auditAction, 'asset_disposal', $locked->id, [
                'status' => $oldStatus,
            ], [
                'disposal_number' => $locked->disposal_number,
                'approval_level' => $locked->approval_level,
                'decision' => $decision,
                'status' => $newStatus,
                'comments' => $comments,
                'review_date' => $reviewDate,
                'alternative_action' => $decision === 'alternative' ? $alternativeAction : null,
            ]);
        });

        $disposal = $this->findAssetDisposal($tenantId, $id);
        if (in_array($decision, ['approve', 'reject'], true)) {
            $this->notifyDecision($tenantId, $disposal, $decision);
        }

        return $this->show($tenantId, $id);
    }

    public function approvals(string $tenantId, string $id): array
    {
        $disposal = $this->findAssetDisposal($tenantId, $id);
        $rows = AssetDisposalApproval::where('tenant_id', $tenantId)
            ->where('disposal_id', $disposal->id)
            ->with('decidedBy:id,name_en,username,email')
            ->orderBy('created_at')
            ->get();

        return [
            'disposal_id' => $disposal->id,
            'disposal_number' => $disposal->disposal_number,
            'current_approval_level' => $disposal->approval_level,
            'current_approval_level_label' => $disposal->approval_level ? (AssetDisposal::APPROVAL_LEVELS[$disposal->approval_level] ?? $disposal->approval_level) : null,
            'status' => $disposal->status,
            'status_label' => AssetDisposal::STATUSES[$disposal->status] ?? $disposal->status,
            'approvals' => $rows->map(fn (AssetDisposalApproval $a) => [
                'id' => $a->id,
                'approval_level' => $a->approval_level,
                'approval_level_label' => AssetDisposal::APPROVAL_LEVELS[$a->approval_level] ?? $a->approval_level,
                'amount' => (float) $a->amount,
                'decision' => $a->decision,
                'decision_label' => AssetDisposalApproval::DECISIONS[$a->decision] ?? $a->decision,
                'comments' => $a->comments,
                'decided_by' => $a->decided_by,
                'decided_by_name' => $a->decidedBy ? $this->assetUserName($a->decidedBy) : null,
                'decided_at' => $a->decided_at?->toIso8601String(),
                'review_date' => $a->review_date?->toDateString(),
                'alternative_action' => $a->alternative_action,
                'created_at' => $a->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    public function updateChecklist(string $tenantId, string $id, array $data, User $actor): array
    {
        $disposal = $this->findAssetDisposal($tenantId, $id);
        if (in_array($disposal->status, [
            AssetDisposal::STATUS_DISPOSED,
            AssetDisposal::STATUS_REJECTED,
            AssetDisposal::STATUS_CANCELLED,
        ], true)) {
            $this->fail('status', 'Pre-disposal checklist cannot be changed for this disposal status.');
        }
        $oldChecklist = [];
        foreach (array_keys(AssetDisposal::CHECKLIST_KEYS) as $key) {
            $oldChecklist[$key] = (bool) $disposal->{$key};
        }
        $payload = ['updated_by' => $actor->id];
        foreach (array_keys(AssetDisposal::CHECKLIST_KEYS) as $key) {
            $payload[$key] = array_key_exists($key, $data) ? (bool) $data[$key] : (bool) $disposal->{$key};
        }
        $complete = ! in_array(false, $payload, true);
        if ($complete) {
            $payload['pre_disposal_completed_at'] = $disposal->pre_disposal_completed_at ?? now();
            $payload['checklist_completed_by'] = $disposal->checklist_completed_by ?? $actor->id;
        } else {
            $payload['pre_disposal_completed_at'] = null;
            $payload['checklist_completed_by'] = null;
        }

        DB::transaction(function () use ($tenantId, $disposal, $payload, $oldChecklist, $complete, $actor) {
            $this->lockTenant($tenantId);
            $disposal->update($payload);
            $newChecklist = [];
            foreach (array_keys(AssetDisposal::CHECKLIST_KEYS) as $key) {
                $newChecklist[$key] = (bool) $payload[$key];
            }
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_checklist_updated', 'asset_disposal', $disposal->id, [
                'checklist' => $oldChecklist,
                'complete' => $disposal->pre_disposal_completed_at !== null && ! in_array(false, $oldChecklist, true),
            ], [
                'disposal_number' => $disposal->disposal_number,
                'checklist' => $newChecklist,
                'complete' => $complete,
            ]);
        });

        return $this->show($tenantId, $id);
    }

    public function confirm(string $tenantId, string $id, array $data, User $actor): array
    {
        $disposal = $this->findAssetDisposal($tenantId, $id);
        if ($disposal->status !== AssetDisposal::STATUS_APPROVED) {
            $this->fail('status', 'Only approved disposal requests can be confirmed.');
        }
        if (! $this->disposalChecklistComplete($disposal)) {
            $this->fail('checklist', 'All pre-disposal checklist steps must be completed before disposal can be confirmed.');
        }
        $asset = $this->findAsset($tenantId, $disposal->asset_id);
        if ($asset->status === Asset::STATUS_DISPOSED) {
            $this->fail('asset_id', 'This asset is already disposed.');
        }

        $type = $disposal->disposal_type;
        $disposalValue = $this->resolveDisposalValue($type, [
            'disposal_value' => array_key_exists('disposal_value', $data) ? $data['disposal_value'] : $disposal->disposal_value,
            'scrap_value' => array_key_exists('scrap_value', $data) ? $data['scrap_value'] : $disposal->scrap_value,
            'exchange_value' => array_key_exists('exchange_value', $data) ? $data['exchange_value'] : $disposal->exchange_value,
        ]);
        $bookValue = round((float) $disposal->current_book_value, 2);
        [$gainLossType, $gainLossAmount] = $this->calculateGainLoss($disposalValue, $bookValue);
        $autoPost = array_key_exists('auto_post', $data) ? (bool) $data['auto_post'] : (bool) $disposal->auto_post;
        $disposedBy = $this->validUserIdOrNull($tenantId, $data['disposed_by'] ?? null) ?? $disposal->disposed_by ?? $actor->id;

        DB::transaction(function () use ($tenantId, $disposal, $asset, $data, $disposalValue, $gainLossType, $gainLossAmount, $autoPost, $disposedBy, $actor) {
            $this->lockTenant($tenantId);
            $lockedDisposal = AssetDisposal::where('tenant_id', $tenantId)->whereKey($disposal->id)->lockForUpdate()->firstOrFail();
            $lockedAsset = Asset::where('tenant_id', $tenantId)->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            if ($lockedAsset->status === Asset::STATUS_DISPOSED) {
                $this->fail('asset_id', 'This asset is already disposed.');
            }
            $update = [
                'disposal_value' => $disposalValue,
                'gain_loss_type' => $gainLossType,
                'gain_loss_amount' => $gainLossAmount,
                'disposed_by' => $disposedBy,
                'disposed_at' => now(),
                'status' => AssetDisposal::STATUS_DISPOSED,
                'auto_post' => $autoPost,
                'accounting_status' => AssetDisposal::ACCOUNTING_PENDING,
                'updated_by' => $actor->id,
            ];
            foreach (['payment_method', 'witness_name', 'witness_contact', 'remarks'] as $field) {
                if (array_key_exists($field, $data)) {
                    $update[$field] = $this->assetCleanString($data[$field]);
                }
            }
            foreach (['scrap_value', 'exchange_value'] as $field) {
                if (array_key_exists($field, $data) && $data[$field] !== null) {
                    $update[$field] = round((float) $data[$field], 2);
                }
            }
            if (array_key_exists('payment_date', $data)) {
                $update['payment_date'] = ! empty($data['payment_date']) ? Carbon::parse((string) $data['payment_date'])->toDateString() : null;
            }
            if (array_key_exists('witness_user_id', $data)) {
                $update['witness_user_id'] = $this->validUserIdOrNull($tenantId, $data['witness_user_id']);
            }
            if (array_key_exists('related_documents', $data)) {
                $update['related_documents'] = $this->normalizeDocuments($data['related_documents']);
            }
            $lockedDisposal->update($update);

            $oldAssetStatus = $lockedAsset->status;
            $lockedAsset->update([
                'status' => Asset::STATUS_DISPOSED,
                'disposal_date' => $lockedDisposal->disposal_date?->toDateString(),
                'disposal_method' => $lockedDisposal->disposal_method,
                'disposal_reference' => $lockedDisposal->disposal_number,
                'disposed_at' => now(),
                'updated_by' => $actor->id,
            ]);

            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_confirmed', 'asset_disposal', $lockedDisposal->id, [
                'asset_status' => $oldAssetStatus,
                'disposal_status' => AssetDisposal::STATUS_APPROVED,
            ], [
                'disposal_number' => $lockedDisposal->disposal_number,
                'asset_id' => $lockedAsset->id,
                'asset_code' => $lockedAsset->asset_code,
                'disposal_type' => $lockedDisposal->disposal_type,
                'disposal_method' => $lockedDisposal->disposal_method,
                'disposal_value' => $disposalValue,
                'gain_loss_type' => $gainLossType,
                'gain_loss_amount' => $gainLossAmount,
                'asset_status' => Asset::STATUS_DISPOSED,
                'disposal_status' => AssetDisposal::STATUS_DISPOSED,
                'registry_mark' => $lockedAsset->asset_code.' (Disposed)',
                'auto_post' => $autoPost,
            ]);
        });

        if ($autoPost) {
            return $this->postAccounting($tenantId, $disposal->id, [
                'voucher_date' => $data['voucher_date'] ?? null,
                'narration' => $data['narration'] ?? null,
            ], $actor);
        }

        return $this->show($tenantId, $id);
    }

    public function postAccounting(string $tenantId, string $id, array $data, User $actor): array
    {
        $disposal = $this->findAssetDisposal($tenantId, $id);
        if ($disposal->status !== AssetDisposal::STATUS_DISPOSED) {
            $this->fail('status', 'Disposal must be confirmed before posting to accounts.');
        }
        if ($disposal->accounting_status === AssetDisposal::ACCOUNTING_POSTED && $disposal->accounting_voucher_id) {
            return $this->show($tenantId, $id);
        }
        $asset = $this->findAsset($tenantId, $disposal->asset_id);
        $originalCost = round((float) $disposal->original_cost, 2);
        $accumulated = round(max(0, (float) $disposal->accumulated_depreciation), 2);
        if ($originalCost <= 0) {
            $this->fail('original_cost', 'Original asset cost must be greater than zero for accounting posting.');
        }
        if ($accumulated > $originalCost) {
            $accumulated = $originalCost;
        }
        $bookValue = round(max(0, $originalCost - $accumulated), 2);
        $proceeds = $this->accountingProceeds($disposal);
        [$gainLossType, $gainLossAmount] = $this->calculateGainLoss($proceeds, $bookValue);
        $voucherDate = ! empty($data['voucher_date'])
            ? Carbon::parse((string) $data['voucher_date'])->toDateString()
            : ($disposal->disposal_date?->toDateString() ?? now()->toDateString());
        $narration = $this->assetCleanString($data['narration'] ?? null)
            ?? 'Asset disposal '.$disposal->disposal_number.' - '.$asset->asset_code.' '.$asset->name_en;

        $assetCostAccount = $this->ledger->resolveAccount($tenantId, 'fixed_asset_cost', 'asset');
        $accumulatedAccount = $this->ledger->resolveAccount($tenantId, 'accumulated_depreciation', 'asset');
        $entries = [];

        if ($disposal->disposal_type === AssetDisposal::TYPE_DONATION) {
            $donationAccount = $this->ledger->resolveAccount($tenantId, 'donation_expense', 'expense');
            if ($accumulated > 0) {
                $entries[] = [
                    'account_id' => $accumulatedAccount->id,
                    'debit' => $accumulated,
                    'credit' => 0,
                    'description' => 'Accumulated depreciation on donated asset - '.$asset->asset_code,
                ];
            }
            if ($bookValue > 0) {
                $entries[] = [
                    'account_id' => $donationAccount->id,
                    'debit' => $bookValue,
                    'credit' => 0,
                    'description' => 'Donation expense - '.$asset->asset_code.' ('.$disposal->disposal_number.')',
                ];
            }
            $entries[] = [
                'account_id' => $assetCostAccount->id,
                'debit' => 0,
                'credit' => $originalCost,
                'description' => 'Asset cost removed on donation - '.$asset->asset_code,
            ];
        } else {
            $proceedsAccount = null;
            if ($proceeds > 0) {
                $proceedsAccount = $this->ledger->depositAccountFor($tenantId, $disposal->payment_method);
                $entries[] = [
                    'account_id' => $proceedsAccount->id,
                    'debit' => $proceeds,
                    'credit' => 0,
                    'description' => 'Disposal proceeds - '.$disposal->disposal_number.' ('.$asset->asset_code.')',
                ];
            }
            if ($accumulated > 0) {
                $entries[] = [
                    'account_id' => $accumulatedAccount->id,
                    'debit' => $accumulated,
                    'credit' => 0,
                    'description' => 'Accumulated depreciation removed - '.$asset->asset_code,
                ];
            }
            if ($gainLossType === AssetDisposal::GAIN_LOSS_LOSS && $gainLossAmount > 0) {
                $lossAccount = $this->ledger->resolveAccount($tenantId, 'loss_on_disposal', 'expense');
                $entries[] = [
                    'account_id' => $lossAccount->id,
                    'debit' => $gainLossAmount,
                    'credit' => 0,
                    'description' => 'Loss on disposal - '.$disposal->disposal_number,
                ];
            }
            $entries[] = [
                'account_id' => $assetCostAccount->id,
                'debit' => 0,
                'credit' => $originalCost,
                'description' => 'Asset cost removed - '.$asset->asset_code,
            ];
            if ($gainLossType === AssetDisposal::GAIN_LOSS_GAIN && $gainLossAmount > 0) {
                $gainAccount = $this->ledger->resolveAccount($tenantId, 'gain_on_disposal', 'income');
                $entries[] = [
                    'account_id' => $gainAccount->id,
                    'debit' => 0,
                    'credit' => $gainLossAmount,
                    'description' => 'Gain on disposal - '.$disposal->disposal_number,
                ];
            }
        }

        if (count($entries) < 2) {
            $this->fail('accounting', 'Disposal accounting entry requires at least two lines.');
        }
        $totalDebit = round(array_sum(array_map(fn ($e) => (float) $e['debit'], $entries)), 2);
        $totalCredit = round(array_sum(array_map(fn ($e) => (float) $e['credit'], $entries)), 2);
        if (abs($totalDebit - $totalCredit) > 0.01) {
            $this->fail('accounting', 'Disposal accounting entry is not balanced (debit '.$totalDebit.', credit '.$totalCredit.').');
        }
        $voucherType = ($proceeds > 0 && $disposal->disposal_type !== AssetDisposal::TYPE_DONATION)
            ? AccountingVoucher::TYPE_RECEIPT
            : AccountingVoucher::TYPE_JOURNAL;

        DB::transaction(function () use ($tenantId, $disposal, $asset, $entries, $voucherType, $voucherDate, $narration, $originalCost, $accumulated, $bookValue, $proceeds, $gainLossType, $gainLossAmount, $actor) {
            $this->lockTenant($tenantId);
            $locked = AssetDisposal::where('tenant_id', $tenantId)->whereKey($disposal->id)->lockForUpdate()->firstOrFail();
            if ($locked->accounting_status === AssetDisposal::ACCOUNTING_POSTED && $locked->accounting_voucher_id) {
                return;
            }
            $voucher = $this->ledger->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => $voucherType,
                'voucher_date' => $voucherDate,
                'narration' => $narration,
                'module' => 'asset_management',
                'reference_type' => 'asset_disposal',
                'reference_id' => $locked->id,
                'reference_action' => 'post_disposal',
                'created_by' => $actor->id,
                'entries' => $entries,
            ]);
            $locked->update([
                'original_cost' => $originalCost,
                'accumulated_depreciation' => $accumulated,
                'current_book_value' => $bookValue,
                'disposal_value' => $proceeds,
                'gain_loss_type' => $gainLossType,
                'gain_loss_amount' => $gainLossAmount,
                'accounting_status' => AssetDisposal::ACCOUNTING_POSTED,
                'accounting_voucher_id' => $voucher->id,
                'posted_at' => now(),
                'posted_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_accounting_posted', 'asset_disposal', $locked->id, [
                'accounting_status' => AssetDisposal::ACCOUNTING_PENDING,
            ], [
                'disposal_number' => $locked->disposal_number,
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'voucher_id' => $voucher->id,
                'voucher_number' => $voucher->voucher_number,
                'voucher_type' => $voucherType,
                'original_cost' => $originalCost,
                'accumulated_depreciation' => $accumulated,
                'net_book_value' => $bookValue,
                'disposal_value' => $proceeds,
                'gain_loss_type' => $gainLossType,
                'gain_loss_amount' => $gainLossAmount,
                'accounting_status' => AssetDisposal::ACCOUNTING_POSTED,
            ]);
        });

        return $this->show($tenantId, $id);
    }

    public function financialImpact(string $tenantId, string $id): array
    {
        $disposal = $this->findAssetDisposal($tenantId, $id);
        $disposal->load(['asset:id,asset_code,name_en,category_id,status', 'asset.category:id,name_en,code', 'accountingVoucher.entries']);

        $entries = [];
        if ($disposal->accountingVoucher) {
            foreach ($disposal->accountingVoucher->entries as $entry) {
                $entries[] = [
                    'account_id' => $entry->account_id,
                    'debit' => (float) $entry->debit,
                    'credit' => (float) $entry->credit,
                    'description' => $entry->description,
                ];
            }
        }
        $bookValue = round((float) $disposal->current_book_value, 2);
        $disposalValue = round((float) $disposal->disposal_value, 2);
        $gainLossAmount = round((float) $disposal->gain_loss_amount, 2);
        $gainLossType = $disposal->gain_loss_type;

        return [
            'disposal_id' => $disposal->id,
            'disposal_number' => $disposal->disposal_number,
            'asset_id' => $disposal->asset_id,
            'asset_code' => $disposal->asset?->asset_code,
            'asset_name' => $disposal->asset?->name_en,
            'category_name' => $disposal->asset?->category?->name_en,
            'disposal_type' => $disposal->disposal_type,
            'disposal_type_label' => AssetDisposal::TYPES[$disposal->disposal_type] ?? $disposal->disposal_type,
            'disposal_date' => $disposal->disposal_date?->toDateString(),
            'asset_value_removed' => [
                'original_cost' => round((float) $disposal->original_cost, 2),
                'accumulated_depreciation' => round((float) $disposal->accumulated_depreciation, 2),
                'net_book_value' => $bookValue,
            ],
            'disposal_value' => $disposalValue,
            'profit_and_loss_effect' => [
                'type' => $gainLossType,
                'label' => $gainLossType === AssetDisposal::GAIN_LOSS_GAIN ? 'Gain on Disposal' : ($gainLossType === AssetDisposal::GAIN_LOSS_LOSS ? 'Loss on Disposal' : 'No Gain/Loss'),
                'amount' => $gainLossAmount,
                'signed_amount' => $gainLossType === AssetDisposal::GAIN_LOSS_GAIN ? $gainLossAmount : ($gainLossType === AssetDisposal::GAIN_LOSS_LOSS ? -$gainLossAmount : 0.0),
            ],
            'tax_effect' => [
                'applicable' => false,
                'tax_amount' => 0.0,
                'notes' => 'No separate disposal tax rule is configured in Asset Management; tax effect may be recorded through the Accounts module if applicable.',
            ],
            'accounting' => [
                'status' => $disposal->accounting_status,
                'auto_post' => (bool) $disposal->auto_post,
                'voucher_id' => $disposal->accounting_voucher_id,
                'voucher_number' => $disposal->accountingVoucher?->voucher_number,
                'posted_at' => $disposal->posted_at?->toIso8601String(),
                'entries' => $entries,
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function summary(string $tenantId, array $filters = []): array
    {
        $year = isset($filters['year']) && $filters['year'] !== '' ? (int) $filters['year'] : (int) now()->year;
        $query = AssetDisposal::where('tenant_id', $tenantId)
            ->where('status', AssetDisposal::STATUS_DISPOSED);
        if (! empty($filters['date_from'])) {
            $query->whereDate('disposal_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('disposal_date', '<=', (string) $filters['date_to']);
        }
        if (empty($filters['date_from']) && empty($filters['date_to'])) {
            $query->whereRaw('EXTRACT(YEAR FROM disposal_date) = ?', [$year]);
        }

        $totalDisposed = (clone $query)->count();
        $totalOriginalCost = round((float) (clone $query)->sum('original_cost'), 2);
        $totalBookValue = round((float) (clone $query)->sum('current_book_value'), 2);
        $totalDisposalValue = round((float) (clone $query)->sum('disposal_value'), 2);
        $totalGain = round((float) (clone $query)->where('gain_loss_type', AssetDisposal::GAIN_LOSS_GAIN)->sum('gain_loss_amount'), 2);
        $totalLoss = round((float) (clone $query)->where('gain_loss_type', AssetDisposal::GAIN_LOSS_LOSS)->sum('gain_loss_amount'), 2);

        $byType = (clone $query)
            ->groupBy('disposal_type')
            ->selectRaw('disposal_type, COUNT(*) as count, COALESCE(SUM(current_book_value), 0) as book_value, COALESCE(SUM(disposal_value), 0) as disposal_value, COALESCE(SUM(gain_loss_amount), 0) as gain_loss_amount')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row) => [
                'disposal_type' => $row->disposal_type,
                'disposal_type_label' => AssetDisposal::TYPES[$row->disposal_type] ?? $row->disposal_type,
                'count' => (int) $row->count,
                'book_value' => round((float) $row->book_value, 2),
                'disposal_value' => round((float) $row->disposal_value, 2),
                'gain_loss_amount' => round((float) $row->gain_loss_amount, 2),
            ])->values()->all();

        $byCategory = DB::table('asset_disposals as d')
            ->join('assets as a', function ($join) use ($tenantId) {
                $join->on('a.id', '=', 'd.asset_id')->where('a.tenant_id', '=', $tenantId);
            })
            ->leftJoin('asset_categories as c', function ($join) use ($tenantId) {
                $join->on('c.id', '=', 'a.category_id')->where('c.tenant_id', '=', $tenantId);
            })
            ->where('d.tenant_id', $tenantId)
            ->where('d.status', AssetDisposal::STATUS_DISPOSED)
            ->when(! empty($filters['date_from']), fn ($q) => $q->whereDate('d.disposal_date', '>=', (string) $filters['date_from']))
            ->when(! empty($filters['date_to']), fn ($q) => $q->whereDate('d.disposal_date', '<=', (string) $filters['date_to']))
            ->when(empty($filters['date_from']) && empty($filters['date_to']), fn ($q) => $q->whereRaw('EXTRACT(YEAR FROM d.disposal_date) = ?', [$year]))
            ->groupBy('a.category_id', 'c.name_en', 'c.code')
            ->selectRaw('a.category_id, c.name_en as category_name, c.code as category_code, COUNT(d.id) as count, COALESCE(SUM(d.current_book_value), 0) as book_value, COALESCE(SUM(d.disposal_value), 0) as disposal_value, COALESCE(SUM(d.gain_loss_amount), 0) as gain_loss_amount')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row) => [
                'category_id' => $row->category_id,
                'category_name' => $row->category_name ?? 'Uncategorized',
                'category_code' => $row->category_code,
                'count' => (int) $row->count,
                'book_value' => round((float) $row->book_value, 2),
                'disposal_value' => round((float) $row->disposal_value, 2),
                'gain_loss_amount' => round((float) $row->gain_loss_amount, 2),
            ])->values()->all();

        $monthly = (clone $query)
            ->selectRaw('EXTRACT(MONTH FROM disposal_date) as month_no, COUNT(*) as count, COALESCE(SUM(current_book_value), 0) as book_value, COALESCE(SUM(disposal_value), 0) as disposal_value, COALESCE(SUM(gain_loss_amount), 0) as gain_loss_amount')
            ->groupByRaw('EXTRACT(MONTH FROM disposal_date)')
            ->orderBy('month_no')
            ->get()
            ->map(fn ($row) => [
                'month' => (int) $row->month_no,
                'count' => (int) $row->count,
                'book_value' => round((float) $row->book_value, 2),
                'disposal_value' => round((float) $row->disposal_value, 2),
                'gain_loss_amount' => round((float) $row->gain_loss_amount, 2),
            ])->values()->all();

        return [
            'filters' => [
                'year' => $year,
                'date_from' => $filters['date_from'] ?? null,
                'date_to' => $filters['date_to'] ?? null,
            ],
            'annual_summary' => [
                'total_disposed_assets' => $totalDisposed,
                'total_original_cost' => $totalOriginalCost,
                'total_book_value' => $totalBookValue,
                'total_disposal_value' => $totalDisposalValue,
                'total_gain' => $totalGain,
                'total_loss' => $totalLoss,
                'net_gain_loss' => round($totalGain - $totalLoss, 2),
            ],
            'financial_impact' => [
                'asset_value_removed' => $totalOriginalCost,
                'net_book_value_removed' => $totalBookValue,
                'disposal_value_received' => $totalDisposalValue,
                'profit_and_loss_effect' => round($totalGain - $totalLoss, 2),
                'tax_effect' => 0.0,
            ],
            'pending_requests' => AssetDisposal::where('tenant_id', $tenantId)
                ->whereIn('status', [AssetDisposal::STATUS_DRAFT, AssetDisposal::STATUS_PENDING_APPROVAL])
                ->count(),
            'by_type' => $byType,
            'by_category' => $byCategory,
            'monthly' => $monthly,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function payload(AssetDisposal $disposal, bool $detail = false): array
    {
        $asset = $disposal->relationLoaded('asset') ? $disposal->asset : null;
        $category = $asset && $asset->relationLoaded('category') ? $asset->category : null;
        $checklist = [];
        foreach (AssetDisposal::CHECKLIST_KEYS as $key => $label) {
            $checklist[$key] = [
                'label' => $label,
                'completed' => (bool) $disposal->{$key},
            ];
        }
        $payload = [
            'id' => $disposal->id,
            'disposal_number' => $disposal->disposal_number,
            'asset_id' => $disposal->asset_id,
            'asset_code' => $asset?->asset_code,
            'asset_name' => $asset?->name_en,
            'asset_name_bn' => $asset?->name_bn,
            'asset_status' => $asset?->status,
            'asset_location' => $asset?->location,
            'category_id' => $asset?->category_id,
            'category_name' => $category?->name_en,
            'category_code' => $category?->code,
            'disposal_type' => $disposal->disposal_type,
            'disposal_type_label' => AssetDisposal::TYPES[$disposal->disposal_type] ?? $disposal->disposal_type,
            'disposal_method' => $disposal->disposal_method,
            'disposal_method_label' => AssetDisposal::METHODS[$disposal->disposal_method] ?? $disposal->disposal_method,
            'disposal_date' => $disposal->disposal_date?->toDateString(),
            'reason' => $disposal->reason,
            'reason_label' => AssetDisposal::REASONS[$disposal->reason] ?? $disposal->reason,
            'custom_reason' => $disposal->custom_reason,
            'original_cost' => (float) $disposal->original_cost,
            'accumulated_depreciation' => (float) $disposal->accumulated_depreciation,
            'current_book_value' => (float) $disposal->current_book_value,
            'estimated_value' => $disposal->estimated_value !== null ? (float) $disposal->estimated_value : null,
            'disposal_value' => (float) $disposal->disposal_value,
            'scrap_value' => (float) $disposal->scrap_value,
            'gain_loss_amount' => (float) $disposal->gain_loss_amount,
            'gain_loss_type' => $disposal->gain_loss_type,
            'gain_loss_type_label' => $disposal->gain_loss_type === AssetDisposal::GAIN_LOSS_GAIN ? 'Gain' : ($disposal->gain_loss_type === AssetDisposal::GAIN_LOSS_LOSS ? 'Loss' : 'No Gain/Loss'),
            'buyer_name' => $disposal->buyer_name,
            'buyer_contact' => $disposal->buyer_contact,
            'buyer_organization' => $disposal->buyer_organization,
            'buyer_address' => $disposal->buyer_address,
            'payment_method' => $disposal->payment_method,
            'payment_method_label' => $disposal->payment_method ? (Asset::PAYMENT_METHODS[$disposal->payment_method] ?? $disposal->payment_method) : null,
            'payment_date' => $disposal->payment_date?->toDateString(),
            'donation_recipient_name' => $disposal->donation_recipient_name,
            'donation_recipient_type' => $disposal->donation_recipient_type,
            'donation_recipient_type_label' => $disposal->donation_recipient_type ? (AssetDisposal::DONATION_RECIPIENT_TYPES[$disposal->donation_recipient_type] ?? $disposal->donation_recipient_type) : null,
            'donation_recipient_contact' => $disposal->donation_recipient_contact,
            'scrap_dealer_name' => $disposal->scrap_dealer_name,
            'scrap_dealer_contact' => $disposal->scrap_dealer_contact,
            'police_report_reference' => $disposal->police_report_reference,
            'insurance_claim_reference' => $disposal->insurance_claim_reference,
            'insurance_claim_amount' => $disposal->insurance_claim_amount !== null ? (float) $disposal->insurance_claim_amount : null,
            'transfer_destination_type' => $disposal->transfer_destination_type,
            'transfer_destination_type_label' => $disposal->transfer_destination_type ? (AssetDisposal::TRANSFER_DESTINATION_TYPES[$disposal->transfer_destination_type] ?? $disposal->transfer_destination_type) : null,
            'transfer_destination_name' => $disposal->transfer_destination_name,
            'exchange_new_asset_description' => $disposal->exchange_new_asset_description,
            'exchange_value' => $disposal->exchange_value !== null ? (float) $disposal->exchange_value : null,
            'related_documents' => $disposal->related_documents ?? [],
            'supporting_evidence' => $disposal->supporting_evidence ?? [],
            'disposed_by' => $disposal->disposed_by,
            'disposed_by_name' => $disposal->relationLoaded('disposedBy') && $disposal->disposedBy ? $this->assetUserName($disposal->disposedBy) : null,
            'witness_user_id' => $disposal->witness_user_id,
            'witness_name' => $disposal->witness_name,
            'witness_contact' => $disposal->witness_contact,
            'remarks' => $disposal->remarks,
            'status' => $disposal->status,
            'status_label' => AssetDisposal::STATUSES[$disposal->status] ?? $disposal->status,
            'approval_level' => $disposal->approval_level,
            'approval_level_label' => $disposal->approval_level ? (AssetDisposal::APPROVAL_LEVELS[$disposal->approval_level] ?? $disposal->approval_level) : null,
            'submitted_by' => $disposal->submitted_by,
            'submitted_by_name' => $disposal->relationLoaded('submittedBy') && $disposal->submittedBy ? $this->assetUserName($disposal->submittedBy) : null,
            'submitted_at' => $disposal->submitted_at?->toIso8601String(),
            'approved_by' => $disposal->approved_by,
            'approved_by_name' => $disposal->relationLoaded('approvedBy') && $disposal->approvedBy ? $this->assetUserName($disposal->approvedBy) : null,
            'approved_at' => $disposal->approved_at?->toIso8601String(),
            'rejection_reason' => $disposal->rejection_reason,
            'defer_review_date' => $disposal->defer_review_date?->toDateString(),
            'alternative_action' => $disposal->alternative_action,
            'disposed_at' => $disposal->disposed_at?->toIso8601String(),
            'auto_post' => (bool) $disposal->auto_post,
            'accounting_status' => $disposal->accounting_status,
            'accounting_voucher_id' => $disposal->accounting_voucher_id,
            'posted_at' => $disposal->posted_at?->toIso8601String(),
            'posted_by' => $disposal->posted_by,
            'checklist' => $checklist,
            'checklist_complete' => $this->disposalChecklistComplete($disposal),
            'pre_disposal_completed_at' => $disposal->pre_disposal_completed_at?->toIso8601String(),
            'created_by' => $disposal->created_by,
            'created_at' => $disposal->created_at?->toIso8601String(),
            'updated_at' => $disposal->updated_at?->toIso8601String(),
        ];

        if ($detail) {
            $payload['approvals'] = $disposal->relationLoaded('approvals')
                ? $disposal->approvals->map(fn (AssetDisposalApproval $a) => [
                    'id' => $a->id,
                    'approval_level' => $a->approval_level,
                    'approval_level_label' => AssetDisposal::APPROVAL_LEVELS[$a->approval_level] ?? $a->approval_level,
                    'amount' => (float) $a->amount,
                    'decision' => $a->decision,
                    'decision_label' => AssetDisposalApproval::DECISIONS[$a->decision] ?? $a->decision,
                    'comments' => $a->comments,
                    'decided_by' => $a->decided_by,
                    'decided_by_name' => $a->decidedBy ? $this->assetUserName($a->decidedBy) : null,
                    'decided_at' => $a->decided_at?->toIso8601String(),
                    'review_date' => $a->review_date?->toDateString(),
                    'alternative_action' => $a->alternative_action,
                    'created_at' => $a->created_at?->toIso8601String(),
                ])->values()->all()
                : [];
            $payload['committees'] = $disposal->relationLoaded('committees')
                ? $disposal->committees->map(fn ($committee) => [
                    'id' => $committee->id,
                    'committee_number' => $committee->committee_number,
                    'name' => $committee->name,
                    'status' => $committee->status,
                    'meeting_scheduled_at' => $committee->meeting_scheduled_at?->toIso8601String(),
                    'members_count' => $committee->relationLoaded('members') ? $committee->members->count() : 0,
                ])->values()->all()
                : [];
            $payload['accounting_voucher'] = $disposal->relationLoaded('accountingVoucher') && $disposal->accountingVoucher ? [
                'id' => $disposal->accountingVoucher->id,
                'voucher_number' => $disposal->accountingVoucher->voucher_number,
                'voucher_type' => $disposal->accountingVoucher->voucher_type,
                'voucher_date' => $disposal->accountingVoucher->voucher_date?->toDateString(),
                'narration' => $disposal->accountingVoucher->narration,
                'entries' => $disposal->accountingVoucher->relationLoaded('entries')
                    ? $disposal->accountingVoucher->entries->map(fn ($e) => [
                        'account_id' => $e->account_id,
                        'debit' => (float) $e->debit,
                        'credit' => (float) $e->credit,
                        'description' => $e->description,
                    ])->values()->all()
                    : [],
            ] : null;
            if ($disposal->relationLoaded('asset') && $asset) {
                $payload['asset'] = [
                    'id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'name_en' => $asset->name_en,
                    'name_bn' => $asset->name_bn,
                    'status' => $asset->status,
                    'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                    'category_id' => $asset->category_id,
                    'category_name' => $category?->name_en,
                    'location' => $asset->location,
                    'purchase_date' => $asset->purchase_date?->toDateString(),
                    'purchase_price' => (float) $asset->purchase_price,
                    'accumulated_depreciation' => (float) $asset->accumulated_depreciation,
                    'current_book_value' => (float) $asset->current_book_value,
                    'disposal_date' => $asset->disposal_date?->toDateString(),
                    'disposal_method' => $asset->disposal_method,
                    'disposal_reference' => $asset->disposal_reference,
                    'disposed_at' => $asset->disposed_at?->toIso8601String(),
                ];
            }
        }

        return $payload;
    }

    protected function snapshotForAsset(Asset $asset): array
    {
        $originalCost = round((float) $asset->purchase_price, 2);
        $accumulated = round(max(0, (float) $asset->accumulated_depreciation), 2);
        if ($accumulated > $originalCost && $originalCost > 0) {
            $accumulated = $originalCost;
        }
        $bookValue = round((float) $asset->current_book_value, 2);
        if ($bookValue == 0.0 && $originalCost > 0 && $accumulated == 0.0) {
            $bookValue = $originalCost;
        }
        if ($originalCost > 0 && abs(($originalCost - $accumulated) - $bookValue) > 0.01) {
            $bookValue = round(max(0, $originalCost - $accumulated), 2);
        }

        return [
            'original_cost' => $originalCost,
            'accumulated_depreciation' => $accumulated,
            'current_book_value' => $bookValue,
        ];
    }

    protected function assertTypeAndMethod(string $type, string $method): void
    {
        if (! isset(AssetDisposal::TYPES[$type])) {
            $this->fail('disposal_type', 'Disposal type is invalid.');
        }
        if (! isset(AssetDisposal::METHODS[$method])) {
            $this->fail('disposal_method', 'Disposal method is invalid.');
        }
        if (! in_array($method, AssetDisposal::TYPE_METHODS[$type] ?? [], true)) {
            $this->fail('disposal_method', 'Selected disposal method does not belong to the selected disposal type.');
        }
    }

    protected function assertReason(string $reason, mixed $customReason): void
    {
        if (! isset(AssetDisposal::REASONS[$reason])) {
            $this->fail('reason', 'Disposal reason is invalid.');
        }
        if ($reason === AssetDisposal::REASON_CUSTOM && $this->assetCleanString($customReason) === null) {
            $this->fail('custom_reason', 'Custom reason is required when reason is custom.');
        }
    }

    protected function resolveDisposalValue(string $type, array $data): float
    {
        $value = round(max(0, (float) ($data['disposal_value'] ?? 0)), 2);
        if ($type === AssetDisposal::TYPE_SCRAP_WRITE_OFF) {
            $scrapValue = round(max(0, (float) ($data['scrap_value'] ?? 0)), 2);
            if ($value <= 0 && $scrapValue > 0) {
                $value = $scrapValue;
            }
        }
        if ($type === AssetDisposal::TYPE_EXCHANGE_TRADE_IN) {
            $exchangeValue = isset($data['exchange_value']) ? round(max(0, (float) $data['exchange_value']), 2) : 0.0;
            if ($exchangeValue > 0) {
                $value = $exchangeValue;
            }
        }
        if (in_array($type, [AssetDisposal::TYPE_DONATION, AssetDisposal::TYPE_TRANSFER], true) && $value < 0) {
            $value = 0.0;
        }

        return $value;
    }

    protected function calculateGainLoss(float $disposalValue, float $bookValue): array
    {
        $diff = round($disposalValue - $bookValue, 2);
        if ($diff > 0) {
            return [AssetDisposal::GAIN_LOSS_GAIN, $diff];
        }
        if ($diff < 0) {
            return [AssetDisposal::GAIN_LOSS_LOSS, abs($diff)];
        }

        return [AssetDisposal::GAIN_LOSS_NONE, 0.0];
    }

    protected function accountingProceeds(AssetDisposal $disposal): float
    {
        $value = round(max(0, (float) $disposal->disposal_value), 2);
        if ($disposal->disposal_type === AssetDisposal::TYPE_SCRAP_WRITE_OFF && $value <= 0) {
            $value = round(max(0, (float) $disposal->scrap_value), 2);
        }
        if ($disposal->disposal_type === AssetDisposal::TYPE_EXCHANGE_TRADE_IN && $disposal->exchange_value !== null) {
            $value = round(max(0, (float) $disposal->exchange_value), 2);
        }
        if ($disposal->disposal_type === AssetDisposal::TYPE_DONATION) {
            $value = 0.0;
        }

        return $value;
    }

    protected function normalizeDocuments(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $sub = [];
                foreach ($item as $subKey => $subItem) {
                    $clean = $this->assetCleanString(is_scalar($subItem) ? $subItem : null);
                    if ($clean !== null) {
                        $sub[$subKey] = mb_substr($clean, 0, 500);
                    }
                }
                if ($sub !== []) {
                    $result[$key] = $sub;
                }
            } else {
                $clean = $this->assetCleanString(is_scalar($item) ? $item : null);
                if ($clean !== null) {
                    if (is_string($key)) {
                        $result[$key] = mb_substr($clean, 0, 500);
                    } else {
                        $result[] = mb_substr($clean, 0, 500);
                    }
                }
            }
        }

        return $result;
    }

    protected function validUserIdOrNull(string $tenantId, mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $id = (string) $id;
        if (! \Illuminate\Support\Str::isUuid($id)) {
            $this->fail('user_id', 'Selected user is invalid.');
        }
        if (! User::where('tenant_id', $tenantId)->whereKey($id)->exists()) {
            $this->fail('user_id', 'Selected user not found.');
        }

        return $id;
    }

    protected function canDecide(User $user, string $level): bool
    {
        $hasRole = fn (array $slugs): bool => $user->roles()->whereIn('slug', $slugs)->exists();
        if (in_array($user->user_type, ['super_admin', 'tenant_admin'], true)) {
            return true;
        }
        $isAssetAdmin = in_array($user->user_type, ['admin'], true)
            || $hasRole(['super_admin', 'tenant_admin', 'school_admin', 'principal', 'vice_principal', 'admin']);
        if ($level === AssetDisposal::LEVEL_MANAGING_COMMITTEE) {
            return $hasRole(['managing_committee', 'management_committee', 'board_member', 'board_of_directors', 'trustee', 'super_admin', 'tenant_admin']);
        }
        if ($level === AssetDisposal::LEVEL_PRINCIPAL) {
            return in_array($user->user_type, ['admin'], true)
                || $hasRole(['principal', 'super_admin', 'tenant_admin']);
        }
        if ($level === AssetDisposal::LEVEL_ADMIN) {
            return $isAssetAdmin || $hasRole(['school_admin', 'admin', 'principal', 'vice_principal']);
        }

        return false;
    }

    protected function notifySubmitted(string $tenantId, AssetDisposal $disposal, User $actor): void
    {
        $asset = Asset::where('tenant_id', $tenantId)->find($disposal->asset_id);
        $variables = [
            'message' => 'Asset disposal request '.$disposal->disposal_number.' submitted for '.($disposal->approval_level ? (AssetDisposal::APPROVAL_LEVELS[$disposal->approval_level] ?? $disposal->approval_level) : 'approval').'.',
            'school_name' => $this->schoolCodeForTenant($tenantId),
            'date' => now()->toDateString(),
            'disposal_number' => $disposal->disposal_number,
            'asset_name' => $asset?->name_en ?? '',
            'asset_code' => $asset?->asset_code ?? '',
            'disposal_type' => $disposal->disposal_type,
            'disposal_type_label' => AssetDisposal::TYPES[$disposal->disposal_type] ?? $disposal->disposal_type,
            'disposal_method' => AssetDisposal::METHODS[$disposal->disposal_method] ?? $disposal->disposal_method,
            'disposal_date' => $disposal->disposal_date?->toDateString() ?? '',
            'current_book_value' => number_format((float) $disposal->current_book_value, 2, '.', ''),
            'estimated_value' => number_format((float) ($disposal->estimated_value ?? $disposal->current_book_value), 2, '.', ''),
            'approval_level' => AssetDisposal::APPROVAL_LEVELS[$disposal->approval_level] ?? (string) $disposal->approval_level,
            'submitted_by' => $this->assetUserName($actor) ?? '',
        ];
        try {
            app(NotificationEngine::class)->trigger($tenantId, 'asset.disposal_submitted', $variables);
        } catch (\Throwable) {
            // Notification failures must never block disposal workflows.
        }
    }

    protected function notifyDecision(string $tenantId, AssetDisposal $disposal, string $decision): void
    {
        $asset = Asset::where('tenant_id', $tenantId)->find($disposal->asset_id);
        $isApproved = $decision === 'approve';
        $event = $isApproved ? 'asset.disposal_approved' : 'asset.disposal_rejected';
        $variables = [
            'message' => 'Asset disposal request '.$disposal->disposal_number.' '.($isApproved ? 'approved' : 'rejected').'.',
            'school_name' => $this->schoolCodeForTenant($tenantId),
            'date' => now()->toDateString(),
            'disposal_number' => $disposal->disposal_number,
            'asset_name' => $asset?->name_en ?? '',
            'asset_code' => $asset?->asset_code ?? '',
            'disposal_type' => $disposal->disposal_type,
            'disposal_type_label' => AssetDisposal::TYPES[$disposal->disposal_type] ?? $disposal->disposal_type,
            'approval_level' => AssetDisposal::APPROVAL_LEVELS[$disposal->approval_level] ?? (string) $disposal->approval_level,
            'decision' => $decision,
            'comments' => $disposal->rejection_reason ?? '',
        ];
        try {
            $context = $disposal->submitted_by ? ['user_ids' => [$disposal->submitted_by]] : [];
            app(NotificationEngine::class)->trigger($tenantId, $event, $variables, $context);
        } catch (\Throwable) {
            // Notification failures must never block disposal workflows.
        }
    }
}
