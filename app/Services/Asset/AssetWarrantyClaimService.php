<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetWarrantyClaim;
use App\Models\AssetWarrantyClaimHistory;
use App\Models\User;
use App\Services\Asset\Concerns\AssetHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AssetWarrantyClaimService
{
    use AssetHelpers;

    public function meta(string $tenantId): array
    {
        $counts = AssetWarrantyClaim::where('tenant_id', $tenantId)
            ->selectRaw('claim_status, COUNT(*) as count')
            ->groupBy('claim_status')
            ->pluck('count', 'claim_status')
            ->map(fn ($count) => (int) $count)
            ->all();

        return [
            'feature' => 'Asset Warranty Claims',
            'statuses' => $this->keyOptions(AssetWarrantyClaim::STATUSES),
            'open_statuses' => AssetWarrantyClaim::OPEN_STATUSES,
            'stats' => [
                'total_claims' => AssetWarrantyClaim::where('tenant_id', $tenantId)->count(),
                'open_claims' => AssetWarrantyClaim::where('tenant_id', $tenantId)
                    ->whereIn('claim_status', AssetWarrantyClaim::OPEN_STATUSES)
                    ->count(),
                'repair_under_warranty_claims' => AssetWarrantyClaim::where('tenant_id', $tenantId)
                    ->where('repair_under_warranty', true)
                    ->count(),
                'status_counts' => $counts,
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AssetWarrantyClaim::where('tenant_id', $tenantId)
            ->with(['asset:id,asset_code,name_en,status,location,tenant_id']);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search, $tenantId) {
                $q->where('claim_number', 'ilike', "%{$search}%")
                    ->orWhere('issue_description', 'ilike', "%{$search}%")
                    ->orWhere('resolution', 'ilike', "%{$search}%")
                    ->orWhereHas('asset', function ($aq) use ($search, $tenantId) {
                        $aq->where('tenant_id', $tenantId)
                            ->where(function ($inner) use ($search) {
                                $inner->where('asset_code', 'ilike', "%{$search}%")
                                    ->orWhere('name_en', 'ilike', "%{$search}%")
                                    ->orWhere('asset_tag_number', 'ilike', "%{$search}%");
                            });
                    });
            });
        }
        if (! empty($filters['claim_status'])) {
            $query->where('claim_status', $filters['claim_status']);
        }
        if (! empty($filters['asset_id'])) {
            $query->where('asset_id', $filters['asset_id']);
        }
        if (isset($filters['repair_under_warranty']) && $filters['repair_under_warranty'] !== '' && $filters['repair_under_warranty'] !== null) {
            $query->where('repair_under_warranty', filter_var($filters['repair_under_warranty'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('claim_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('claim_date', '<=', $filters['date_to']);
        }

        return $query->orderByDesc('claim_date')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AssetWarrantyClaim $claim) => $this->payload($claim, false));
    }

    public function assetClaims(string $tenantId, string $assetId): array
    {
        $asset = $this->findAsset($tenantId, $assetId);

        return [
            'asset_id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'asset_name' => $asset->name_en,
            'claims' => AssetWarrantyClaim::where('tenant_id', $tenantId)
                ->where('asset_id', $asset->id)
                ->orderByDesc('claim_date')
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (AssetWarrantyClaim $claim) => $this->payload($claim, false))
                ->values()
                ->all(),
        ];
    }

    public function show(string $tenantId, string $claimId): array
    {
        $claim = $this->findWarrantyClaim($tenantId, $claimId);
        $claim->load(['asset:id,asset_code,name_en,status,location,tenant_id', 'histories']);

        return $this->payload($claim, true);
    }

    public function create(string $tenantId, string $assetId, array $data, User $actor): array
    {
        $asset = $this->findAsset($tenantId, $assetId);
        $issue = trim((string) ($data['issue_description'] ?? ''));
        if ($issue === '') {
            $this->fail('issue_description', 'Issue description is required.');
        }
        $status = $data['claim_status'] ?? AssetWarrantyClaim::STATUS_PENDING;
        if (! array_key_exists($status, AssetWarrantyClaim::STATUSES)) {
            $this->fail('claim_status', 'Invalid claim status.');
        }
        $claimDate = ! empty($data['claim_date'])
            ? Carbon::parse($data['claim_date'])->toDateString()
            : now()->toDateString();
        $repairUnderWarranty = filter_var($data['repair_under_warranty'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $documents = $this->normalizeDocuments($data['documents'] ?? null);
        $notes = $this->cleanString($data['notes'] ?? null);
        $resolvedAt = in_array($status, [AssetWarrantyClaim::STATUS_COMPLETED, AssetWarrantyClaim::STATUS_REJECTED], true)
            ? now()
            : null;

        $claim = DB::transaction(function () use (
            $tenantId,
            $asset,
            $actor,
            $issue,
            $status,
            $claimDate,
            $repairUnderWarranty,
            $documents,
            $notes,
            $resolvedAt
        ) {
            $this->lockTenant($tenantId);
            $claimNumber = $this->nextClaimNumber($tenantId);
            $claim = AssetWarrantyClaim::create([
                'tenant_id' => $tenantId,
                'asset_id' => $asset->id,
                'claim_number' => $claimNumber,
                'claim_date' => $claimDate,
                'issue_description' => $issue,
                'claim_status' => $status,
                'repair_under_warranty' => $repairUnderWarranty,
                'resolution' => $this->cleanString($data['resolution'] ?? null),
                'resolved_at' => $resolvedAt,
                'documents' => $documents,
                'notes' => $notes,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            AssetWarrantyClaimHistory::create([
                'tenant_id' => $tenantId,
                'claim_id' => $claim->id,
                'asset_id' => $asset->id,
                'action' => AssetWarrantyClaimHistory::ACTION_CREATED,
                'old_status' => null,
                'new_status' => $status,
                'repair_under_warranty' => $repairUnderWarranty,
                'notes' => 'Claim '.$claimNumber.' created.',
                'documents' => $documents,
                'created_by' => $actor->id,
            ]);

            return $claim;
        });

        $this->assetLogAudit($tenantId, $actor, 'asset_warranty_claim_created', 'asset_warranty_claim', $claim->id, null, [
            'asset_id' => $asset->id,
            'claim_number' => $claim->claim_number,
            'claim_status' => $claim->claim_status,
            'repair_under_warranty' => $repairUnderWarranty,
        ]);

        return $this->show($tenantId, $claim->id);
    }

    public function update(string $tenantId, string $claimId, array $data, User $actor): array
    {
        $claim = $this->findWarrantyClaim($tenantId, $claimId);
        $old = [
            'claim_status' => $claim->claim_status,
            'repair_under_warranty' => (bool) $claim->repair_under_warranty,
            'resolution' => $claim->resolution,
            'resolved_at' => $claim->resolved_at?->toIso8601String(),
            'documents' => $claim->documents ?? [],
            'notes' => $claim->notes,
            'issue_description' => $claim->issue_description,
        ];
        $updates = [];

        foreach (['issue_description', 'resolution', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $this->cleanString($data[$field]);
                if ($field === 'issue_description' && $value === null) {
                    $this->fail('issue_description', 'Issue description is required.');
                }
                $updates[$field] = $value;
            }
        }
        if (array_key_exists('claim_date', $data) && ! empty($data['claim_date'])) {
            $updates['claim_date'] = Carbon::parse($data['claim_date'])->toDateString();
        }
        if (array_key_exists('repair_under_warranty', $data)) {
            $updates['repair_under_warranty'] = filter_var($data['repair_under_warranty'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('documents', $data)) {
            $updates['documents'] = $this->normalizeDocuments($data['documents']);
        }
        $newStatus = $claim->claim_status;
        if (array_key_exists('claim_status', $data)) {
            if (! array_key_exists($data['claim_status'], AssetWarrantyClaim::STATUSES)) {
                $this->fail('claim_status', 'Invalid claim status.');
            }
            $newStatus = $data['claim_status'];
            $updates['claim_status'] = $newStatus;
            if (in_array($newStatus, [AssetWarrantyClaim::STATUS_COMPLETED, AssetWarrantyClaim::STATUS_REJECTED], true)) {
                $updates['resolved_at'] = $claim->resolved_at ?: now();
            } elseif (in_array($newStatus, AssetWarrantyClaim::OPEN_STATUSES, true)) {
                $updates['resolved_at'] = null;
            }
        }
        if (array_key_exists('resolved_at', $data)) {
            $updates['resolved_at'] = ! empty($data['resolved_at']) ? Carbon::parse($data['resolved_at']) : null;
        }
        $updates['updated_by'] = $actor->id;

        DB::transaction(function () use ($tenantId, $claim, $updates, $newStatus, $old, $actor) {
            $claim->update($updates);
            $oldStatus = $old['claim_status'];
            $oldRepair = $old['repair_under_warranty'];
            $newRepair = array_key_exists('repair_under_warranty', $updates) ? (bool) $updates['repair_under_warranty'] : $oldRepair;

            if ($oldStatus !== $newStatus) {
                $isResolved = in_array($newStatus, [AssetWarrantyClaim::STATUS_COMPLETED, AssetWarrantyClaim::STATUS_REJECTED], true);
                AssetWarrantyClaimHistory::create([
                    'tenant_id' => $tenantId,
                    'claim_id' => $claim->id,
                    'asset_id' => $claim->asset_id,
                    'action' => $isResolved
                        ? AssetWarrantyClaimHistory::ACTION_RESOLVED
                        : AssetWarrantyClaimHistory::ACTION_STATUS_CHANGED,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'repair_under_warranty' => $newRepair,
                    'notes' => $this->cleanString($updates['resolution'] ?? $claim->resolution) ?: 'Status changed from '.$oldStatus.' to '.$newStatus.'.',
                    'created_by' => $actor->id,
                ]);
            }
            if ($oldRepair !== $newRepair) {
                AssetWarrantyClaimHistory::create([
                    'tenant_id' => $tenantId,
                    'claim_id' => $claim->id,
                    'asset_id' => $claim->asset_id,
                    'action' => AssetWarrantyClaimHistory::ACTION_REPAIR_MARKED,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'repair_under_warranty' => $newRepair,
                    'notes' => $newRepair ? 'Marked as repair under warranty.' : 'Unmarked repair under warranty.',
                    'created_by' => $actor->id,
                ]);
            }
            if ($oldStatus === $newStatus && $oldRepair === $newRepair && (
                $old['resolution'] !== $claim->resolution
                || $old['notes'] !== $claim->notes
                || ($old['documents'] ?? []) !== ($claim->documents ?? [])
                || $old['issue_description'] !== $claim->issue_description
            )) {
                AssetWarrantyClaimHistory::create([
                    'tenant_id' => $tenantId,
                    'claim_id' => $claim->id,
                    'asset_id' => $claim->asset_id,
                    'action' => AssetWarrantyClaimHistory::ACTION_UPDATED,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'repair_under_warranty' => $newRepair,
                    'notes' => 'Claim details updated.',
                    'created_by' => $actor->id,
                ]);
            }
        });

        $claim = $claim->fresh();
        $this->assetLogAudit($tenantId, $actor, 'asset_warranty_claim_updated', 'asset_warranty_claim', $claim->id, $old, [
            'claim_status' => $claim->claim_status,
            'repair_under_warranty' => (bool) $claim->repair_under_warranty,
            'resolution' => $claim->resolution,
            'resolved_at' => $claim->resolved_at?->toIso8601String(),
            'notes' => $claim->notes,
            'issue_description' => $claim->issue_description,
        ]);

        return $this->show($tenantId, $claim->id);
    }

    protected function payload(AssetWarrantyClaim $claim, bool $detail): array
    {
        $data = [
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
            'created_at' => $claim->created_at?->toIso8601String(),
        ];
        if ($claim->relationLoaded('asset') && $claim->asset) {
            $data['asset'] = [
                'id' => $claim->asset->id,
                'asset_code' => $claim->asset->asset_code,
                'name_en' => $claim->asset->name_en,
                'status' => $claim->asset->status,
                'location' => $claim->asset->location,
            ];
        }
        if ($detail) {
            $data['history'] = $claim->relationLoaded('histories')
                ? $claim->histories->map(fn (AssetWarrantyClaimHistory $h) => [
                    'id' => $h->id,
                    'action' => $h->action,
                    'action_label' => AssetWarrantyClaimHistory::ACTIONS[$h->action] ?? $h->action,
                    'old_status' => $h->old_status,
                    'new_status' => $h->new_status,
                    'repair_under_warranty' => $h->repair_under_warranty,
                    'notes' => $h->notes,
                    'documents' => $h->documents ?? [],
                    'created_by' => $h->created_by,
                    'created_at' => $h->created_at?->toIso8601String(),
                ])->values()->all()
                : [];
        }

        return $data;
    }

    protected function normalizeDocuments(mixed $documents): ?array
    {
        if ($documents === null || $documents === '' || $documents === []) {
            return null;
        }
        if (! is_array($documents)) {
            return [trim((string) $documents)];
        }

        $normalized = [];
        foreach ($documents as $item) {
            if ($item === null || $item === '') {
                continue;
            }
            if (is_array($item)) {
                $normalized[] = $item;
            } else {
                $normalized[] = trim((string) $item);
            }
        }

        return $normalized !== [] ? $normalized : null;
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
