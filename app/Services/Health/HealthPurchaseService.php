<?php

namespace App\Services\Health;

use App\Models\HealthLowStockAlert;
use App\Models\HealthMedicine;
use App\Models\HealthMedicineBatch;
use App\Models\HealthMedicineSupplier;
use App\Models\HealthPurchaseRequest;
use App\Models\HealthPurchaseRequestItem;
use App\Models\User;
use App\Services\Health\Concerns\HealthInventoryHelpers;
use Illuminate\Support\Facades\DB;

class HealthPurchaseService
{
    use HealthInventoryHelpers;

    /**
     * Auto-calculated reorder quantity for a medicine.
     */
    public function calculateReorderQuantity(HealthMedicine $medicine, float $availableStock): float
    {
        $reorder = (float) ($medicine->reorder_quantity ?? 0);
        if ($reorder > 0) {
            return round($reorder, 2);
        }
        $maxLevel = (float) ($medicine->max_stock_level ?? 0);
        $minLevel = (float) ($medicine->min_stock_level ?? 0);
        if ($maxLevel > 0) {
            $suggested = $maxLevel - $availableStock;
        } else {
            $suggested = max($minLevel * 2, $minLevel + 1) - $availableStock;
        }

        return round(max($suggested, $minLevel, 1), 2);
    }

    /**
     * Latest unit price for a medicine (latest batch price preferred).
     */
    protected function latestUnitPrice(HealthMedicine $medicine): ?float
    {
        $batch = HealthMedicineBatch::where('tenant_id', $medicine->tenant_id)
            ->where('medicine_id', $medicine->id)
            ->whereNotNull('unit_price')
            ->orderByDesc('purchase_date')
            ->orderByDesc('created_at')
            ->first();
        if ($batch && $batch->unit_price !== null) {
            return (float) $batch->unit_price;
        }

        return null;
    }

    /**
     * Low-stock purchase suggestions with auto-calculated reorder quantity,
     * preferred supplier and estimated cost.
     */
    public function suggestions(string $tenantId, array $filters = []): array
    {
        $setting = $this->inventorySettings($tenantId);
        $query = HealthMedicine::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with(['batches', 'preferredSupplier']);
        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (! empty($filters['medicine_id'])) {
            $query->where('id', $filters['medicine_id']);
        }
        if (array_key_exists('is_critical', $filters) && $filters['is_critical'] !== null && $filters['is_critical'] !== '') {
            $query->where('is_critical', filter_var($filters['is_critical'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('medicine_code', 'ilike', '%'.$search.'%')
                    ->orWhere('name', 'ilike', '%'.$search.'%')
                    ->orWhere('generic_name', 'ilike', '%'.$search.'%')
                    ->orWhere('brand_name', 'ilike', '%'.$search.'%');
            });
        }

        $medicines = $query->orderBy('name')->get();
        $items = [];
        foreach ($medicines as $medicine) {
            $metrics = $this->inventoryStockMetrics($medicine, $setting);
            $level = $metrics['low_stock_alert_level'];
            $includeOutOfStock = array_key_exists('include_out_of_stock', $filters)
                ? filter_var($filters['include_out_of_stock'], FILTER_VALIDATE_BOOLEAN)
                : true;
            if ($level === null && ! ($includeOutOfStock && $metrics['stock_status'] === 'out_of_stock')) {
                continue;
            }
            $available = (float) $metrics['available_stock'];
            $minLevel = (float) ($medicine->min_stock_level ?? 0);
            $reorderQty = $this->calculateReorderQuantity($medicine, $available);
            $unitCost = $this->latestUnitPrice($medicine);
            $estimatedCost = $unitCost !== null ? round($reorderQty * $unitCost, 2) : null;
            $isCritical = (bool) $medicine->is_critical;
            $priority = $isCritical || $level === 'red' || $metrics['stock_status'] === 'out_of_stock'
                ? 'urgent'
                : ($level === 'orange' ? 'high' : 'normal');

            $items[] = [
                'medicine_id' => $medicine->id,
                'medicine_code' => $medicine->medicine_code,
                'medicine_name' => $medicine->name,
                'generic_name' => $medicine->generic_name,
                'brand_name' => $medicine->brand_name,
                'strength' => $medicine->strength,
                'category' => $medicine->category,
                'category_label' => HealthMedicine::CATEGORIES[$medicine->category] ?? $medicine->category,
                'dosage_form' => $medicine->dosage_form,
                'unit' => $medicine->unit,
                'is_critical' => $isCritical,
                'current_stock' => $available,
                'min_stock_level' => $minLevel,
                'max_stock_level' => (float) ($medicine->max_stock_level ?? 0),
                'low_stock_alert_level' => $level,
                'low_stock_alert_label' => $level !== null ? (HealthLowStockAlert::ALERT_LEVELS[$level] ?? $level) : 'Out of Stock',
                'reorder_quantity' => $reorderQty,
                'suggested_reorder_quantity' => $reorderQty,
                'preferred_supplier_id' => $medicine->preferred_supplier_id,
                'preferred_supplier_name' => $medicine->preferredSupplier?->name,
                'estimated_unit_cost' => $unitCost,
                'estimated_cost' => $estimatedCost,
                'priority' => $priority,
            ];
        }

        usort($items, function ($a, $b) {
            $order = ['urgent' => 1, 'high' => 2, 'normal' => 3];

            return ($order[$a['priority']] ?? 9) <=> ($order[$b['priority']] ?? 9);
        });

        $supplierIds = array_values(array_unique(array_filter(array_column($items, 'preferred_supplier_id'))));
        $suppliers = [];
        if ($supplierIds) {
            $suppliers = HealthMedicineSupplier::where('tenant_id', $tenantId)
                ->whereIn('id', $supplierIds)
                ->where('is_active', true)
                ->get()
                ->map(fn (HealthMedicineSupplier $supplier) => [
                    'id' => $supplier->id,
                    'supplier_code' => $supplier->supplier_code,
                    'name' => $supplier->name,
                    'contact_person' => $supplier->contact_person,
                    'phone' => $supplier->phone,
                    'email' => $supplier->email,
                ])
                ->values()
                ->all();
        }

        if (! empty($filters['priority'])) {
            $items = array_values(array_filter($items, fn ($item) => $item['priority'] === $filters['priority']));
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_suggestions' => count($items),
                'urgent' => count(array_filter($items, fn ($item) => $item['priority'] === 'urgent')),
                'high' => count(array_filter($items, fn ($item) => $item['priority'] === 'high')),
                'normal' => count(array_filter($items, fn ($item) => $item['priority'] === 'normal')),
                'total_estimated_cost' => round(array_sum(array_map(fn ($item) => (float) ($item['estimated_cost'] ?? 0), $items)), 2),
            ],
            'suppliers' => $suppliers,
            'suggestions' => $items,
        ];
    }

    public function requestPayload(HealthPurchaseRequest $request, bool $detail = false): array
    {
        $request->loadMissing(['items.medicine', 'items.preferredSupplier', 'requester', 'approver', 'createdBy']);
        $data = $request->toArray();
        $data['status_label'] = HealthPurchaseRequest::STATUSES[$request->status] ?? $request->status;
        $data['priority_label'] = HealthPurchaseRequest::PRIORITIES[$request->priority] ?? $request->priority;
        $data['requested_by_name'] = $this->healthDisplayName($request->requester);
        $data['approved_by_name'] = $this->healthDisplayName($request->approver);
        $data['created_by_name'] = $this->healthDisplayName($request->createdBy);
        $data['is_sent_to_procurement'] = $request->sent_to_procurement_at !== null;
        $data['items'] = $request->items->map(function (HealthPurchaseRequestItem $item) {
            $itemData = $item->toArray();
            $itemData['medicine_code'] = $item->medicine?->medicine_code;
            $itemData['unit'] = $item->medicine?->unit;
            $itemData['medicine_strength'] = $item->medicine?->strength;
            $itemData['preferred_supplier_name'] = $item->preferredSupplier?->name ?: $item->preferred_supplier_name;

            return $itemData;
        })->values()->all();
        $data['items_count'] = count($data['items']);

        return $data;
    }

    public function listRequests(string $tenantId, array $filters = [], int $perPage = 25): \Illuminate\Pagination\LengthAwarePaginator
    {
        $query = HealthPurchaseRequest::where('tenant_id', $tenantId)
            ->with(['items.medicine', 'items.preferredSupplier', 'requester', 'approver', 'createdBy']);
        foreach (['status', 'priority'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('request_date', '>=', \Carbon\Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('request_date', '<=', \Carbon\Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('request_code', 'ilike', '%'.$search.'%')
                    ->orWhere('procurement_reference', 'ilike', '%'.$search.'%')
                    ->orWhere('notes', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthPurchaseRequest $purchaseRequest) => $this->requestPayload($purchaseRequest));

        return $paginator;
    }

    public function showRequest(string $tenantId, string $id): array
    {
        return $this->requestPayload($this->findHealthPurchaseRequest($tenantId, $id), true);
    }

    public function createRequest(string $tenantId, array $data, User $actor): array
    {
        $rawItems = $data['items'] ?? [];
        if (! is_array($rawItems) || count($rawItems) === 0) {
            $this->fail('items', 'At least one medicine item is required to create a purchase request.');
        }
        $setting = $this->inventorySettings($tenantId);
        $prepared = [];
        foreach ($rawItems as $index => $row) {
            $medicine = isset($row['medicine_id']) ? $this->findHealthMedicine($tenantId, (string) $row['medicine_id']) : null;
            if (! $medicine) {
                $this->fail("items.$index.medicine_id", 'A valid medicine is required for each purchase request item.');
            }
            if (! $medicine->is_active) {
                $this->fail("items.$index.medicine_id", 'Medicine '.$medicine->name.' is inactive.');
            }
            $metrics = $this->inventoryStockMetrics($medicine, $setting);
            $available = (float) $metrics['available_stock'];
            $minLevel = (float) ($medicine->min_stock_level ?? 0);
            $reorderQty = isset($row['reorder_quantity']) && $row['reorder_quantity'] !== null && $row['reorder_quantity'] !== ''
                ? (float) $row['reorder_quantity']
                : $this->calculateReorderQuantity($medicine, $available);
            if ($reorderQty <= 0) {
                $this->fail("items.$index.reorder_quantity", 'Reorder quantity must be greater than zero.');
            }
            $supplier = null;
            if (! empty($row['preferred_supplier_id'])) {
                $supplier = $this->findHealthSupplier($tenantId, (string) $row['preferred_supplier_id']);
            } elseif ($medicine->preferred_supplier_id) {
                $supplier = HealthMedicineSupplier::where('tenant_id', $tenantId)->find($medicine->preferred_supplier_id);
            }
            $unitCost = array_key_exists('estimated_unit_cost', $row) && $row['estimated_unit_cost'] !== null && $row['estimated_unit_cost'] !== ''
                ? (float) $row['estimated_unit_cost']
                : $this->latestUnitPrice($medicine);
            $estimatedCost = array_key_exists('estimated_cost', $row) && $row['estimated_cost'] !== null && $row['estimated_cost'] !== ''
                ? (float) $row['estimated_cost']
                : ($unitCost !== null ? round($unitCost * $reorderQty, 2) : null);
            $prepared[] = [
                'tenant_id' => $tenantId,
                'medicine_id' => $medicine->id,
                'medicine_name' => $medicine->name,
                'current_stock' => round($available, 2),
                'min_stock_level' => $minLevel,
                'reorder_quantity' => round($reorderQty, 2),
                'preferred_supplier_id' => $supplier?->id,
                'preferred_supplier_name' => $supplier?->name ?? ($row['preferred_supplier_name'] ?? null),
                'estimated_unit_cost' => $unitCost,
                'estimated_cost' => $estimatedCost,
                'notes' => $row['notes'] ?? null,
            ];
        }
        $totalEstimated = round(array_sum(array_map(fn ($item) => (float) ($item['estimated_cost'] ?? 0), $prepared)), 2);

        return DB::transaction(function () use ($tenantId, $data, $actor, $prepared, $totalEstimated) {
            $purchaseRequest = HealthPurchaseRequest::create([
                'tenant_id' => $tenantId,
                'request_code' => $this->nextNumber(HealthPurchaseRequest::class, $tenantId, 'request_code', 'PRQ-'),
                'request_date' => ! empty($data['request_date']) ? \Carbon\Carbon::parse($data['request_date'])->toDateString() : now()->toDateString(),
                'priority' => $data['priority'] ?? 'normal',
                'status' => 'pending_approval',
                'total_estimated_cost' => $totalEstimated,
                'requested_by' => $actor->id,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            foreach ($prepared as $item) {
                $item['purchase_request_id'] = $purchaseRequest->id;
                HealthPurchaseRequestItem::create($item);
            }

            $notification = $this->notifyPurchaseRequest($purchaseRequest, 'submitted', ['school_admin', 'principal', 'vice_principal', 'accountant']);

            return $this->requestPayload($purchaseRequest->fresh(), true) + [
                'approval_notification' => $notification,
            ];
        });
    }

    public function approveRequest(string $tenantId, string $id, array $data, User $actor): array
    {
        $purchaseRequest = $this->findHealthPurchaseRequest($tenantId, $id);
        if ($purchaseRequest->status !== 'pending_approval') {
            $this->fail('status', 'Only purchase requests pending approval can be approved.');
        }
        $purchaseRequest->status = 'approved';
        $purchaseRequest->approved_by = $actor->id;
        $purchaseRequest->approved_at = now();
        $purchaseRequest->procurement_reference = ! empty($data['procurement_reference'])
            ? $data['procurement_reference']
            : 'PROC-'.preg_replace('/^PRQ-/', '', (string) $purchaseRequest->request_code);
        $purchaseRequest->sent_to_procurement_at = now();
        $purchaseRequest->updated_by = $actor->id;
        $purchaseRequest->save();

        $notification = $this->notifyPurchaseRequest($purchaseRequest->fresh(), 'approved', []);

        return $this->requestPayload($purchaseRequest->fresh(), true) + [
            'procurement_handoff' => [
                'module' => 'procurement',
                'reference' => $purchaseRequest->procurement_reference,
                'sent_at' => $purchaseRequest->sent_to_procurement_at?->toIso8601String(),
                'status' => 'sent_to_procurement',
            ],
            'approval_notification' => $notification,
        ];
    }

    public function rejectRequest(string $tenantId, string $id, array $data, User $actor): array
    {
        $purchaseRequest = $this->findHealthPurchaseRequest($tenantId, $id);
        if ($purchaseRequest->status !== 'pending_approval') {
            $this->fail('status', 'Only purchase requests pending approval can be rejected.');
        }
        $reason = trim((string) ($data['rejection_reason'] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('rejection_reason', 'A rejection reason is required.');
        }
        $purchaseRequest->status = 'rejected';
        $purchaseRequest->rejection_reason = $reason;
        $purchaseRequest->updated_by = $actor->id;
        $purchaseRequest->save();

        $notification = $this->notifyPurchaseRequest($purchaseRequest->fresh(), 'rejected', []);

        return $this->requestPayload($purchaseRequest->fresh(), true) + [
            'approval_notification' => $notification,
        ];
    }

    protected function notifyPurchaseRequest(HealthPurchaseRequest $purchaseRequest, string $action, array $roles): array
    {
        $tenantId = $purchaseRequest->tenant_id;
        $variables = [
            'request_code' => $purchaseRequest->request_code,
            'action' => $action,
            'status' => $purchaseRequest->status,
            'status_label' => HealthPurchaseRequest::STATUSES[$purchaseRequest->status] ?? $purchaseRequest->status,
            'priority' => $purchaseRequest->priority,
            'priority_label' => HealthPurchaseRequest::PRIORITIES[$purchaseRequest->priority] ?? $purchaseRequest->priority,
            'items_count' => (string) $purchaseRequest->items()->count(),
            'total_estimated_cost' => (string) $purchaseRequest->total_estimated_cost,
            'procurement_reference' => (string) ($purchaseRequest->procurement_reference ?? ''),
            'requested_by' => $this->healthDisplayName($purchaseRequest->requester) ?? '',
            'message' => 'Purchase request '.$purchaseRequest->request_code.' ('.($purchaseRequest->items()->count()).' items, estimated cost '.$purchaseRequest->total_estimated_cost.') is '.strtolower(HealthPurchaseRequest::STATUSES[$purchaseRequest->status] ?? $purchaseRequest->status).'.'
                .($purchaseRequest->procurement_reference ? ' Sent to procurement as '.$purchaseRequest->procurement_reference.'.' : ''),
            'school_name' => $this->healthSchoolName($tenantId),
            'date' => now()->format('d M Y'),
            'time' => now()->format('h:i A'),
            'subject' => 'Medicine Purchase Request '.ucfirst($action).': '.$purchaseRequest->request_code,
        ];
        $userIds = $roles
            ? $this->usersForRoles($tenantId, $roles)
            : array_values(array_filter([$purchaseRequest->requested_by, $purchaseRequest->created_by]));

        return $this->notifyHealthUsers($tenantId, 'health.inventory.purchase_request', $variables, $userIds);
    }
}
