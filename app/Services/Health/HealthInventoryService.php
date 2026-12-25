<?php

namespace App\Services\Health;

use App\Models\HealthDisposal;
use App\Models\HealthExpiryAlert;
use App\Models\HealthInventorySetting;
use App\Models\HealthLowStockAlert;
use App\Models\HealthMedicine;
use App\Models\HealthMedicineBatch;
use App\Models\HealthMedicineSupplier;
use App\Models\HealthPurchaseRequest;
use App\Models\HealthStockEntry;
use App\Models\HealthStockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Health\Concerns\HealthInventoryHelpers;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class HealthInventoryService
{
    use HealthInventoryHelpers;

    public const STOCK_STATUSES = [
        'ok' => 'OK',
        'low' => 'Low',
        'critical' => 'Critical',
        'expired' => 'Expired',
        'out_of_stock' => 'Out of Stock',
    ];

    public const NEAR_EXPIRY_ACTIONS = [
        'use_first' => 'Use First (Priority Dispensing)',
        'return_to_supplier' => 'Return to Supplier (Exchange)',
        'write_off' => 'Write-off (Disposal)',
    ];

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(string $tenantId): array
    {
        $setting = $this->inventorySettings($tenantId);

        return [
            'categories' => HealthMedicine::CATEGORIES,
            'dosage_forms' => HealthMedicine::DOSAGE_FORMS,
            'storage_requirements' => HealthMedicine::STORAGE_REQUIREMENTS,
            'quality_checks' => HealthMedicineBatch::QUALITY_CHECKS,
            'stock_statuses' => self::STOCK_STATUSES,
            'low_stock_alert_levels' => HealthLowStockAlert::ALERT_LEVELS,
            'expiry_alert_levels' => HealthExpiryAlert::ALERT_LEVELS,
            'disposal_methods' => HealthDisposal::METHODS,
            'accounts_statuses' => HealthDisposal::ACCOUNTS_STATUSES,
            'stock_entry_statuses' => HealthStockEntry::STATUSES,
            'movement_types' => HealthStockMovement::MOVEMENT_TYPES,
            'near_expiry_actions' => self::NEAR_EXPIRY_ACTIONS,
            'rotation_methods' => HealthInventorySetting::ROTATION_METHODS,
            'purchase_request_statuses' => HealthPurchaseRequest::STATUSES,
            'purchase_request_priorities' => HealthPurchaseRequest::PRIORITIES,
            'settings' => $this->inventorySettingsPayload($setting),
        ];
    }

    // ===== Settings =====

    public function showSettings(string $tenantId): array
    {
        return $this->inventorySettingsPayload($this->inventorySettings($tenantId));
    }

    public function updateSettings(string $tenantId, array $data, User $actor): array
    {
        $setting = $this->inventorySettings($tenantId);
        $fields = [
            'stock_entry_approval_threshold', 'rotation_method', 'expiry_alert_days',
            'low_stock_yellow_percent', 'low_stock_red_percent', 'dead_stock_days',
            'high_consumption_multiplier', 'auto_flag_expired', 'notify_roles', 'weekly_summary_day',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $setting->{$field} = $data[$field];
            }
        }
        if (isset($data['auto_flag_expired'])) {
            $setting->auto_flag_expired = (bool) $data['auto_flag_expired'];
        }
        $setting->updated_by = $actor->id;
        $setting->save();

        return $this->inventorySettingsPayload($setting->fresh());
    }

    // ===== Suppliers =====

    public function supplierPayload(HealthMedicineSupplier $supplier): array
    {
        $data = $supplier->toArray();
        $data['medicines_count'] = $supplier->medicines()->count();

        return $data;
    }

    public function listSuppliers(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthMedicineSupplier::where('tenant_id', $tenantId);
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('supplier_code', 'ilike', '%'.$search.'%')
                    ->orWhere('name', 'ilike', '%'.$search.'%')
                    ->orWhere('contact_person', 'ilike', '%'.$search.'%')
                    ->orWhere('phone', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderBy('name')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthMedicineSupplier $supplier) => $this->supplierPayload($supplier));

        return $paginator;
    }

    public function showSupplier(string $tenantId, string $id): array
    {
        return $this->supplierPayload($this->findHealthSupplier($tenantId, $id));
    }

    public function createSupplier(string $tenantId, array $data, User $actor): array
    {
        $supplier = HealthMedicineSupplier::create([
            'tenant_id' => $tenantId,
            'supplier_code' => $this->nextNumber(HealthMedicineSupplier::class, $tenantId, 'supplier_code', 'SUP-'),
            'name' => $data['name'],
            'contact_person' => $data['contact_person'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'address' => $data['address'] ?? null,
            'notes' => $data['notes'] ?? null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->supplierPayload($supplier->fresh());
    }

    public function updateSupplier(string $tenantId, string $id, array $data, User $actor): array
    {
        $supplier = $this->findHealthSupplier($tenantId, $id);
        foreach (['name', 'contact_person', 'phone', 'email', 'address', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $supplier->{$field} = $data[$field];
            }
        }
        if (array_key_exists('is_active', $data)) {
            $supplier->is_active = (bool) $data['is_active'];
        }
        $supplier->updated_by = $actor->id;
        $supplier->save();

        return $this->supplierPayload($supplier->fresh());
    }

    public function deleteSupplier(string $tenantId, string $id): array
    {
        $supplier = $this->findHealthSupplier($tenantId, $id);
        if ($supplier->stockEntries()->exists() || $supplier->medicines()->exists() || $supplier->purchaseRequestItems()->exists()) {
            $this->fail('supplier', 'Cannot delete a supplier that is linked to stock entries, medicines or purchase requests. Deactivate it instead.');
        }
        $supplier->delete();

        return ['deleted' => true, 'id' => $id];
    }

    // ===== Batch Payload =====

    public function batchPayload(HealthMedicineBatch $batch, ?HealthInventorySetting $setting = null): array
    {
        $batch->loadMissing(['medicine', 'receiver', 'supplier', 'stockEntry']);
        $setting = $setting ?: $this->inventorySettings($batch->tenant_id);
        $alertDays = $this->inventoryExpiryAlertDays($setting);
        $data = $batch->toArray();
        $data['medicine_name'] = $batch->medicine?->name;
        $data['medicine_code'] = $batch->medicine?->medicine_code;
        $data['medicine_strength'] = $batch->medicine?->strength;
        $data['medicine_category'] = $batch->medicine?->category;
        $data['unit'] = $batch->medicine?->unit;
        $data['received_by_name'] = $this->healthDisplayName($batch->receiver);
        $data['supplier_name'] = $batch->supplier?->name ?: $batch->supplier_name;
        $data['quality_check_label'] = HealthMedicineBatch::QUALITY_CHECKS[$batch->quality_check] ?? $batch->quality_check;
        $state = $this->inventoryExpiryState($batch->expiry_date, (float) $batch->current_quantity, $alertDays);
        $data += $state;
        $data['is_dispensed'] = $batch->priority_dispense;
        $data['is_expired'] = $state['is_expired'] || (bool) $batch->is_expired;
        $data['is_depleted'] = (float) $batch->current_quantity <= 0;
        $data['stock_value'] = round((float) $batch->current_quantity * (float) ($batch->unit_price ?? 0), 2);
        $data['available_actions'] = $state['status'] === 'depleted'
            ? []
            : array_keys(self::NEAR_EXPIRY_ACTIONS);

        return $data;
    }

    // ===== Stock Entries =====

    public function entryPayload(HealthStockEntry $entry, bool $detail = false): array
    {
        $entry->loadMissing(['medicine', 'supplier', 'receiver', 'submitter', 'approver', 'rejecter', 'batch']);
        $data = $entry->toArray();
        $data['status_label'] = HealthStockEntry::STATUSES[$entry->status] ?? $entry->status;
        $data['medicine_name'] = $entry->medicine?->name;
        $data['medicine_code'] = $entry->medicine?->medicine_code;
        $data['medicine_strength'] = $entry->medicine?->strength;
        $data['unit'] = $entry->medicine?->unit;
        $data['supplier_name'] = $entry->supplier?->name ?: $entry->supplier_name;
        $data['received_by_name'] = $this->healthDisplayName($entry->receiver);
        $data['submitted_by_name'] = $this->healthDisplayName($entry->submitter);
        $data['approved_by_name'] = $this->healthDisplayName($entry->approver);
        $data['rejected_by_name'] = $this->healthDisplayName($entry->rejecter);
        $data['quality_check_label'] = HealthMedicineBatch::QUALITY_CHECKS[$entry->quality_check] ?? $entry->quality_check;
        $data['requires_approval'] = $entry->status === 'pending_approval';

        if ($detail) {
            $data['batch'] = $entry->batch ? $this->batchPayload($entry->batch) : null;
        }

        return $data;
    }

    public function listStockEntries(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthStockEntry::where('tenant_id', $tenantId)
            ->with(['medicine', 'supplier', 'receiver', 'submitter', 'approver', 'rejecter', 'batch']);
        foreach (['status', 'medicine_id', 'supplier_id', 'quality_check'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('purchase_date', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('purchase_date', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('entry_code', 'ilike', '%'.$search.'%')
                    ->orWhere('batch_number', 'ilike', '%'.$search.'%')
                    ->orWhere('supplier_name', 'ilike', '%'.$search.'%')
                    ->orWhere('invoice_number', 'ilike', '%'.$search.'%')
                    ->orWhereHas('medicine', fn ($medicineQuery) => $medicineQuery->where('name', 'ilike', '%'.$search.'%'));
            });
        }
        $paginator = $query->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthStockEntry $entry) => $this->entryPayload($entry));

        return $paginator;
    }

    public function showStockEntry(string $tenantId, string $id): array
    {
        return $this->entryPayload($this->findHealthStockEntry($tenantId, $id), true);
    }

    public function createStockEntry(string $tenantId, array $data, User $actor): array
    {
        $medicine = $this->findHealthMedicine($tenantId, $data['medicine_id']);
        if (! $medicine->is_active) {
            $this->fail('medicine_id', 'Selected medicine is inactive.');
        }

        $supplier = null;
        if (! empty($data['supplier_id'])) {
            $supplier = $this->findHealthSupplier($tenantId, $data['supplier_id']);
        }
        $supplierName = $supplier?->name ?? ($data['supplier_name'] ?? null);

        $batchNumber = trim((string) $data['batch_number']);
        $duplicateBatch = HealthMedicineBatch::where('tenant_id', $tenantId)
            ->where('medicine_id', $medicine->id)
            ->where('batch_number', $batchNumber)
            ->exists();
        if ($duplicateBatch) {
            $this->fail('batch_number', 'This batch number is already registered for the selected medicine.');
        }
        $duplicatePending = HealthStockEntry::where('tenant_id', $tenantId)
            ->where('medicine_id', $medicine->id)
            ->where('batch_number', $batchNumber)
            ->where('status', 'pending_approval')
            ->exists();
        if ($duplicatePending) {
            $this->fail('batch_number', 'A stock entry with this batch number is already awaiting approval.');
        }

        $expiryDate = Carbon::parse($data['expiry_date'])->startOfDay();
        if ($expiryDate->lt(Carbon::today())) {
            $this->fail('expiry_date', 'Expired stock cannot be received. Expiry date must be today or later.');
        }
        if (! empty($data['manufacturing_date'])) {
            $manufacturing = Carbon::parse($data['manufacturing_date'])->startOfDay();
            if ($manufacturing->gt($expiryDate)) {
                $this->fail('manufacturing_date', 'Manufacturing date cannot be after the expiry date.');
            }
        }

        $quantity = (float) $data['received_quantity'];
        if ($quantity <= 0) {
            $this->fail('received_quantity', 'Received quantity must be greater than zero.');
        }
        $receivedBy = ! empty($data['received_by'])
            ? $this->findTenantUser($tenantId, $data['received_by'], 'received_by')
            : $actor;
        $unitPrice = array_key_exists('unit_price', $data) && $data['unit_price'] !== null ? (float) $data['unit_price'] : null;
        $totalCost = array_key_exists('total_cost', $data) && $data['total_cost'] !== null
            ? (float) $data['total_cost']
            : ($unitPrice !== null ? round($unitPrice * $quantity, 2) : null);
        $setting = $this->inventorySettings($tenantId);
        $threshold = (float) $setting->stock_entry_approval_threshold;
        $needsApproval = $totalCost !== null && $threshold > 0 && $totalCost > $threshold;

        return DB::transaction(function () use ($tenantId, $data, $actor, $medicine, $supplier, $supplierName, $batchNumber, $expiryDate, $quantity, $receivedBy, $unitPrice, $totalCost, $setting, $threshold, $needsApproval) {
            $entry = HealthStockEntry::create([
                'tenant_id' => $tenantId,
                'entry_code' => $this->nextNumber(HealthStockEntry::class, $tenantId, 'entry_code', 'STK-'),
                'medicine_id' => $medicine->id,
                'supplier_id' => $supplier?->id,
                'supplier_name' => $supplierName,
                'purchase_date' => ! empty($data['purchase_date']) ? Carbon::parse($data['purchase_date'])->toDateString() : now()->toDateString(),
                'received_quantity' => round($quantity, 2),
                'unit_price' => $unitPrice,
                'total_cost' => $totalCost !== null ? round($totalCost, 2) : null,
                'batch_number' => $batchNumber,
                'manufacturing_date' => ! empty($data['manufacturing_date']) ? Carbon::parse($data['manufacturing_date'])->toDateString() : null,
                'expiry_date' => $expiryDate->toDateString(),
                'invoice_number' => $data['invoice_number'] ?? null,
                'invoice_url' => $data['invoice_url'] ?? null,
                'received_by' => $receivedBy->id,
                'quality_check' => $data['quality_check'] ?? 'ok',
                'notes' => $data['notes'] ?? null,
                'status' => $needsApproval ? 'pending_approval' : 'approved',
                'submitted_by' => $actor->id,
                'approved_by' => $needsApproval ? null : $actor->id,
                'approved_at' => $needsApproval ? null : now(),
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $notification = null;
            if ($needsApproval) {
                $vars = [
                    'entry_code' => $entry->entry_code,
                    'medicine_name' => $medicine->name,
                    'quantity' => (string) $entry->received_quantity,
                    'unit' => $medicine->unit ?? 'pcs',
                    'unit_price' => (string) ($entry->unit_price ?? ''),
                    'total_cost' => (string) ($entry->total_cost ?? ''),
                    'threshold' => (string) $threshold,
                    'batch_number' => $entry->batch_number,
                    'expiry_date' => $expiryDate->format('d M Y'),
                    'supplier_name' => (string) ($supplierName ?? ''),
                    'requested_by' => $this->healthDisplayName($actor) ?? '',
                    'message' => 'Stock entry '.$entry->entry_code.' for '.$medicine->name.' ('.$entry->received_quantity.' '.($medicine->unit ?? 'pcs').', total cost '.($entry->total_cost ?? 0).') exceeds the approval threshold '.$threshold.' and needs approval.',
                    'school_name' => $this->healthSchoolName($tenantId),
                    'date' => now()->format('d M Y'),
                    'time' => now()->format('h:i A'),
                    'subject' => 'Stock Entry Approval Required: '.$entry->entry_code,
                ];
                $recipients = $this->usersForRoles($tenantId, ['school_admin', 'principal', 'vice_principal']);
                $notification = $this->notifyHealthUsers($tenantId, 'health.inventory.stock_entry_approval', $vars, $recipients);
            } else {
                $this->materializeStockEntry($entry, $medicine, $actor);
            }

            $payload = $this->entryPayload($entry->fresh(), true);

            return array_merge($payload, [
                'requires_approval' => $needsApproval,
                'approval_notification' => $notification,
            ]);
        });
    }

    protected function materializeStockEntry(HealthStockEntry $entry, HealthMedicine $medicine, User $actor): HealthMedicineBatch
    {
        $duplicateBatch = HealthMedicineBatch::where('tenant_id', $entry->tenant_id)
            ->where('medicine_id', $medicine->id)
            ->where('batch_number', $entry->batch_number)
            ->exists();
        if ($duplicateBatch) {
            $this->fail('batch_number', 'This batch number is already registered for the selected medicine.');
        }

        $batch = HealthMedicineBatch::create([
            'tenant_id' => $entry->tenant_id,
            'medicine_id' => $medicine->id,
            'batch_number' => $entry->batch_number,
            'supplier_name' => $entry->supplier_name,
            'supplier_id' => $entry->supplier_id,
            'stock_entry_id' => $entry->id,
            'purchase_date' => $entry->purchase_date?->format('Y-m-d'),
            'manufacturing_date' => $entry->manufacturing_date?->format('Y-m-d'),
            'expiry_date' => $entry->expiry_date?->format('Y-m-d'),
            'received_quantity' => $entry->received_quantity,
            'current_quantity' => $entry->received_quantity,
            'unit_price' => $entry->unit_price,
            'total_cost' => $entry->total_cost,
            'invoice_number' => $entry->invoice_number,
            'invoice_url' => $entry->invoice_url,
            'received_by' => $entry->received_by,
            'quality_check' => $entry->quality_check,
            'notes' => $entry->notes,
            'created_by' => $entry->created_by,
        ]);

        $entry->batch_id = $batch->id;
        $entry->save();

        $this->inventoryLogMovement(
            $entry->tenant_id,
            $medicine,
            $batch,
            'purchase',
            (float) $entry->received_quantity,
            0,
            $entry->unit_price !== null ? (float) $entry->unit_price : null,
            'stock_entry',
            $entry->id,
            $entry->entry_code,
            $actor->id,
            'Stock entry '.$entry->entry_code,
            $entry->purchase_date
        );

        $this->resolveLowStockAlertsForMedicine($entry->tenant_id, $medicine);

        return $batch;
    }

    public function approveStockEntry(string $tenantId, string $id, User $actor): array
    {
        $entry = $this->findHealthStockEntry($tenantId, $id);
        if ($entry->status !== 'pending_approval') {
            $this->fail('status', 'Only pending stock entries can be approved.');
        }
        $medicine = $this->findHealthMedicine($tenantId, $entry->medicine_id);

        return DB::transaction(function () use ($entry, $medicine, $actor) {
            $batch = $this->materializeStockEntry($entry, $medicine, $actor);
            $entry->status = 'approved';
            $entry->approved_by = $actor->id;
            $entry->approved_at = now();
            $entry->updated_by = $actor->id;
            $entry->save();

            return $this->entryPayload($entry->fresh(), true);
        });
    }

    public function rejectStockEntry(string $tenantId, string $id, array $data, User $actor): array
    {
        $entry = $this->findHealthStockEntry($tenantId, $id);
        if ($entry->status !== 'pending_approval') {
            $this->fail('status', 'Only pending stock entries can be rejected.');
        }
        $reason = trim((string) ($data['rejection_reason'] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('rejection_reason', 'A rejection reason is required.');
        }
        $entry->status = 'rejected';
        $entry->rejected_by = $actor->id;
        $entry->rejected_at = now();
        $entry->rejection_reason = $reason;
        $entry->updated_by = $actor->id;
        $entry->save();

        return $this->entryPayload($entry->fresh(), true);
    }

    // ===== Current Stock & Movements =====

    public function currentStock(string $tenantId, array $filters = []): array
    {
        $setting = $this->inventorySettings($tenantId);
        $alertDays = $this->inventoryExpiryAlertDays($setting);
        $query = HealthMedicine::where('tenant_id', $tenantId)->with(['batches', 'preferredSupplier']);
        foreach (['category', 'dosage_form', 'storage_requirement'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['medicine_id'])) {
            $query->where('id', $filters['medicine_id']);
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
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
                    ->orWhere('brand_name', 'ilike', '%'.$search.'%')
                    ->orWhere('strength', 'ilike', '%'.$search.'%');
            });
        }

        $medicines = $query->orderBy('name')->get();
        $allRows = $medicines->map(function (HealthMedicine $medicine) use ($setting) {
            $metrics = $this->inventoryStockMetrics($medicine, $setting);
            $data = $medicine->toArray();
            $data['category_label'] = HealthMedicine::CATEGORIES[$medicine->category] ?? $medicine->category;
            $data['dosage_form_label'] = HealthMedicine::DOSAGE_FORMS[$medicine->dosage_form] ?? $medicine->dosage_form;
            $data['storage_requirement_label'] = HealthMedicine::STORAGE_REQUIREMENTS[$medicine->storage_requirement] ?? $medicine->storage_requirement;
            $data['preferred_supplier_name'] = $medicine->preferredSupplier?->name;
            $data += $metrics;
            $data['batches_count'] = $medicine->batches->count();

            return $data;
        });

        $summary = [
            'total_medicines' => $allRows->count(),
            'ok' => $allRows->where('stock_status', 'ok')->count(),
            'low' => $allRows->where('stock_status', 'low')->count(),
            'critical' => $allRows->where('stock_status', 'critical')->count(),
            'expired' => $allRows->where('stock_status', 'expired')->count(),
            'out_of_stock' => $allRows->where('stock_status', 'out_of_stock')->count(),
            'yellow_alerts' => $allRows->where('low_stock_alert_level', 'yellow')->count(),
            'orange_alerts' => $allRows->where('low_stock_alert_level', 'orange')->count(),
            'red_alerts' => $allRows->where('low_stock_alert_level', 'red')->count(),
            'total_stock_value' => round((float) $allRows->sum('stock_value'), 2),
        ];

        $rows = $allRows;
        if (! empty($filters['stock_level'])) {
            $rows = $rows->where('stock_status', $filters['stock_level']);
        }
        if (! empty($filters['low_stock_level'])) {
            $rows = $rows->where('low_stock_alert_level', $filters['low_stock_level']);
        }
        if (! empty($filters['expiry_status'])) {
            $today = now()->toDateString();
            $rows = $rows->filter(function ($row) use ($filters, $today, $alertDays) {
                $nearest = $row['nearest_expiry'];
                $status = $filters['expiry_status'];
                if ($status === 'expired') {
                    return ($row['expired_stock'] ?? 0) > 0;
                }
                if ($nearest === null) {
                    return false;
                }
                $days = (int) Carbon::parse($today)->diffInDays(Carbon::parse($nearest), false);
                if ($status === 'expiring_90') {
                    return $days >= 0 && $days <= $alertDays['first_warning'];
                }
                if ($status === 'expiring_30') {
                    return $days >= 0 && $days <= $alertDays['critical'];
                }
                return true;
            });
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => $summary,
            'medicines' => $rows->values()->all(),
        ];
    }

    public function exportCurrentStock(string $tenantId, array $filters = []): array
    {
        $stock = $this->currentStock($tenantId, $filters);
        $headers = [
            'Code', 'Medicine', 'Generic', 'Brand', 'Category', 'Unit', 'Current Stock',
            'Available', 'Expired Stock', 'Min Level', 'Status', 'Low Alert', 'Nearest Expiry', 'Stock Value',
        ];
        $rows = array_map(fn ($item) => [
            $item['medicine_code'],
            $item['name'],
            $item['generic_name'],
            $item['brand_name'],
            $item['category_label'] ?? $item['category'],
            $item['unit'],
            $item['current_stock'],
            $item['available_stock'],
            $item['expired_stock'],
            $item['min_stock_level'],
            $item['stock_status_label'] ?? $item['stock_status'],
            $item['low_stock_alert_label'] ?? '',
            $item['nearest_expiry'] ?? '',
            $item['stock_value'],
        ], $stock['medicines']);

        return [
            'report_type' => 'current_stock',
            'generated_at' => $stock['generated_at'],
            'summary' => $stock['summary'],
            'headers' => $headers,
            'rows' => $rows,
            'total' => count($rows),
            'csv' => $this->healthRowsToCsv($headers, $rows),
            'print_html' => $this->healthRowsToHtml('Current Medicine Stock', $this->healthSchoolName($tenantId), $headers, $rows),
            'filename' => 'medicine-current-stock-'.now()->format('Ymd-His'),
        ];
    }

    public function movementPayload(HealthStockMovement $movement): array
    {
        $movement->loadMissing(['medicine', 'batch', 'createdBy']);
        $data = $movement->toArray();
        $data['movement_type_label'] = HealthStockMovement::MOVEMENT_TYPES[$movement->movement_type] ?? $movement->movement_type;
        $data['medicine_name'] = $movement->medicine?->name;
        $data['medicine_code'] = $movement->medicine?->medicine_code;
        $data['unit'] = $movement->medicine?->unit;
        $data['batch_number'] = $movement->batch?->batch_number;
        $data['created_by_name'] = $this->healthDisplayName($movement->createdBy);

        return $data;
    }

    public function listMovements(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthStockMovement::where('tenant_id', $tenantId)->with(['medicine', 'batch', 'createdBy']);
        foreach (['medicine_id', 'batch_id', 'movement_type', 'reference_type', 'reference_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('movement_date', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('movement_date', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('reference_code', 'ilike', '%'.$search.'%')
                    ->orWhere('notes', 'ilike', '%'.$search.'%')
                    ->orWhereHas('medicine', fn ($medicineQuery) => $medicineQuery->where('name', 'ilike', '%'.$search.'%'));
            });
        }
        $paginator = $query->orderByDesc('movement_date')->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthStockMovement $movement) => $this->movementPayload($movement));

        return $paginator;
    }

    // ===== Batch Suggestion (FEFO / FIFO) =====

    public function suggestBatches(string $tenantId, string $medicineIdentifier, float $quantity): array
    {
        if ($quantity <= 0) {
            $this->fail('quantity', 'Quantity must be greater than zero.');
        }
        if (str_contains($medicineIdentifier, '-')) {
            $medicine = HealthMedicine::where('tenant_id', $tenantId)->where('medicine_code', $medicineIdentifier)->first();
        } else {
            $medicine = null;
        }
        if (! $medicine && \Illuminate\Support\Str::isUuid($medicineIdentifier)) {
            $medicine = $this->findHealthMedicine($tenantId, $medicineIdentifier);
        }
        if (! $medicine) {
            $medicine = HealthMedicine::where('tenant_id', $tenantId)
                ->where(function ($where) use ($medicineIdentifier) {
                    $where->where('medicine_code', $medicineIdentifier)->orWhere('name', 'ilike', $medicineIdentifier);
                })
                ->first();
        }
        if (! $medicine) {
            $this->fail('medicine_id', 'Medicine not found.');
        }
        $setting = $this->inventorySettings($tenantId);
        $today = now()->toDateString();
        $query = HealthMedicineBatch::where('tenant_id', $tenantId)
            ->where('medicine_id', $medicine->id)
            ->where('current_quantity', '>', 0)
            ->whereDate('expiry_date', '>=', $today)
            ->where(function ($where) {
                $where->where('quality_check', 'ok')->orWhereNull('quality_check');
            });
        if (($setting->rotation_method ?? 'fefo') === 'fifo') {
            $query->orderByRaw('purchase_date IS NULL')->orderBy('purchase_date')->orderBy('created_at');
        } else {
            $query->orderByDesc('priority_dispense')->orderBy('expiry_date')->orderBy('created_at');
        }
        $batches = $query->get();
        $availableTotal = (float) $batches->sum(fn (HealthMedicineBatch $batch) => (float) $batch->current_quantity);
        $remaining = $quantity;
        $suggestions = [];
        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (float) $batch->current_quantity);
            if ($take <= 0) {
                continue;
            }
            $suggestions[] = [
                'batch_id' => $batch->id,
                'batch_number' => $batch->batch_number,
                'expiry_date' => $batch->expiry_date?->format('Y-m-d'),
                'available_quantity' => round((float) $batch->current_quantity, 2),
                'suggested_quantity' => round($take, 2),
                'unit_price' => $batch->unit_price,
                'priority_dispense' => (bool) $batch->priority_dispense,
                'expiry_state' => $this->inventoryExpiryState($batch->expiry_date, (float) $batch->current_quantity, $this->inventoryExpiryAlertDays($setting)),
            ];
            $remaining = round($remaining - $take, 2);
        }

        return [
            'medicine_id' => $medicine->id,
            'medicine_name' => $medicine->name,
            'medicine_code' => $medicine->medicine_code,
            'medicine_strength' => $medicine->strength,
            'unit' => $medicine->unit,
            'requested_quantity' => round($quantity, 2),
            'available_quantity' => round($availableTotal, 2),
            'rotation_method' => $setting->rotation_method ?? 'fefo',
            'rotation_method_label' => HealthInventorySetting::ROTATION_METHODS[$setting->rotation_method ?? 'fefo'] ?? ($setting->rotation_method ?? 'fefo'),
            'sufficient' => $remaining <= 0,
            'remaining_shortage' => round(max(0, $remaining), 2),
            'suggested_batches' => $suggestions,
            'confirmed' => false,
            'note' => $setting->rotation_method === 'fifo'
                ? 'FIFO suggestion ordered by purchase date; nurse must confirm before dispensing.'
                : 'FEFO suggestion ordered by nearest expiry; nurse must confirm before dispensing.',
        ];
    }

    public function confirmBatchSuggestion(string $tenantId, array $data, User $actor): array
    {
        $quantity = (float) ($data['quantity'] ?? $data['quantity_dispensed'] ?? 0);
        $suggestion = $this->suggestBatches($tenantId, (string) ($data['medicine_id'] ?? ''), $quantity);
        if (! $suggestion['sufficient']) {
            $this->fail('quantity', 'Insufficient stock to confirm the suggested batch allocation.');
        }
        $suggestion['confirmed'] = true;
        $suggestion['confirmed_by'] = $actor->id;
        $suggestion['confirmed_by_name'] = $this->healthDisplayName($actor);
        $suggestion['confirmed_at'] = now()->toIso8601String();

        return $suggestion;
    }

    // ===== Expiry Tracking & Near Expiry =====

    public function runExpiryAlerts(?string $tenantId = null): array
    {
        $tenantIds = $tenantId ? [$tenantId] : Tenant::pluck('id')->all();
        $summary = [
            'tenants' => 0,
            'batches_checked' => 0,
            'flagged_expired' => 0,
            'alerts_created' => 0,
            'notifications_sent' => 0,
        ];

        foreach ($tenantIds as $tid) {
            $setting = $this->inventorySettings($tid);
            $alertDays = $this->inventoryExpiryAlertDays($setting);
            $roles = $setting->notify_roles ?: ['school_admin', 'principal', 'school_nurse', 'medical_officer'];
            $batches = HealthMedicineBatch::where('tenant_id', $tid)
                ->where('current_quantity', '>', 0)
                ->with('medicine')
                ->get();
            foreach ($batches as $batch) {
                $summary['batches_checked']++;
                $state = $this->inventoryExpiryState($batch->expiry_date, (float) $batch->current_quantity, $alertDays);
                if ($state['is_expired']) {
                    if (! $batch->is_expired) {
                        $batch->is_expired = true;
                        $batch->flagged_expired_at = now();
                        $batch->save();
                        $summary['flagged_expired']++;
                    } elseif ($setting->auto_flag_expired && ! $batch->flagged_expired_at) {
                        $batch->flagged_expired_at = now();
                        $batch->save();
                    }
                }
                $level = $state['alert_level'];
                if ($level === null) {
                    continue;
                }
                $exists = HealthExpiryAlert::where('tenant_id', $tid)
                    ->where('batch_id', $batch->id)
                    ->where('alert_level', $level)
                    ->exists();
                if ($exists) {
                    continue;
                }

                $medicine = $batch->medicine;
                $medicineName = $medicine?->name ?? 'Medicine';
                $unit = $medicine?->unit ?? 'pcs';
                $isExpired = $level === 'expired';
                $label = HealthExpiryAlert::ALERT_LEVELS[$level] ?? $level;
                $expiryText = $batch->expiry_date?->format('d M Y') ?? '';
                $message = $isExpired
                    ? 'Expired medicine: '.$medicineName.' batch '.$batch->batch_number.' expired on '.$expiryText.' with '.$batch->current_quantity.' '.$unit.' in stock. Remove immediately, block dispensing and record disposal.'
                    : 'Medicine expiry alert: '.$medicineName.' batch '.$batch->batch_number.' expires on '.$expiryText.' ('.($state['days_until_expiry'] ?? 0).' days left, '.$batch->current_quantity.' '.$unit.'). '.$label.'.';
                $variables = [
                    'medicine_name' => $medicineName,
                    'medicine_code' => $medicine?->medicine_code ?? '',
                    'batch_number' => $batch->batch_number,
                    'expiry_date' => $expiryText,
                    'days_until_expiry' => (string) ($state['days_until_expiry'] ?? ''),
                    'quantity' => (string) $batch->current_quantity,
                    'unit' => $unit,
                    'alert_level' => $level,
                    'alert_level_label' => $label,
                    'message' => $message,
                    'school_name' => $this->healthSchoolName($tid),
                    'date' => now()->format('d M Y'),
                    'time' => now()->format('h:i A'),
                    'subject' => ($isExpired ? 'Expired Medicine: ' : 'Medicine Expiry Alert: ').$medicineName,
                ];
                $eventKey = $isExpired ? 'health.inventory.expired_alert' : 'health.inventory.expiry_alert';
                $recipientIds = $this->usersForRoles($tid, $roles);
                $notify = $this->notifyHealthUsers($tid, $eventKey, $variables, $recipientIds);

                HealthExpiryAlert::create([
                    'tenant_id' => $tid,
                    'medicine_id' => $batch->medicine_id,
                    'batch_id' => $batch->id,
                    'alert_level' => $level,
                    'days_until_expiry' => $state['days_until_expiry'],
                    'expiry_date' => $batch->expiry_date?->format('Y-m-d') ?? now()->toDateString(),
                    'quantity' => $batch->current_quantity,
                    'channels' => ['push', 'email'],
                    'recipients' => $recipientIds,
                    'notification_result' => $notify,
                    'status' => 'sent',
                    'sent_at' => now(),
                ]);
                $summary['alerts_created']++;
                $summary['notifications_sent'] += (int) ($notify['queued'] ?? 0);
            }
            $summary['tenants']++;
        }

        return $summary;
    }

    public function expiryAlertPayload(HealthExpiryAlert $alert): array
    {
        $alert->loadMissing(['medicine', 'batch']);
        $data = $alert->toArray();
        $data['alert_level_label'] = HealthExpiryAlert::ALERT_LEVELS[$alert->alert_level] ?? $alert->alert_level;
        $data['medicine_name'] = $alert->medicine?->name;
        $data['medicine_code'] = $alert->medicine?->medicine_code;
        $data['batch_number'] = $alert->batch?->batch_number;
        $data['unit'] = $alert->medicine?->unit;

        return $data;
    }

    public function listExpiryAlerts(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthExpiryAlert::where('tenant_id', $tenantId)->with(['medicine', 'batch']);
        foreach (['alert_level', 'status', 'medicine_id', 'batch_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('expiry_date', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('expiry_date', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->whereHas('medicine', fn ($medicineQuery) => $medicineQuery->where('name', 'ilike', '%'.$search.'%'))
                    ->orWhereHas('batch', fn ($batchQuery) => $batchQuery->where('batch_number', 'ilike', '%'.$search.'%'));
            });
        }
        $paginator = $query->orderByDesc('sent_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthExpiryAlert $alert) => $this->expiryAlertPayload($alert));

        return $paginator;
    }

    public function nearExpiry(string $tenantId, array $filters = []): array
    {
        $setting = $this->inventorySettings($tenantId);
        $alertDays = $this->inventoryExpiryAlertDays($setting);
        $maxDays = (int) ($filters['days'] ?? $alertDays['first_warning']);
        $query = HealthMedicineBatch::where('tenant_id', $tenantId)
            ->where('current_quantity', '>', 0)
            ->whereDate('expiry_date', '>=', now()->toDateString())
            ->whereDate('expiry_date', '<=', now()->addDays($maxDays)->toDateString())
            ->with(['medicine', 'supplier']);
        if (! empty($filters['medicine_id'])) {
            $query->where('medicine_id', $filters['medicine_id']);
        }
        if (! empty($filters['category'])) {
            $query->whereHas('medicine', fn ($medicineQuery) => $medicineQuery->where('category', $filters['category']));
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('batch_number', 'ilike', '%'.$search.'%')
                    ->orWhereHas('medicine', fn ($medicineQuery) => $medicineQuery->where('name', 'ilike', '%'.$search.'%'));
            });
        }
        $batches = $query->orderBy('expiry_date')->orderBy('created_at')->get();
        $rows = $batches->map(fn (HealthMedicineBatch $batch) => $this->batchPayload($batch, $setting))->values();

        $summary = [
            'total_batches' => $rows->count(),
            'total_quantity' => round((float) $rows->sum('current_quantity'), 2),
            'total_value' => round((float) $rows->sum('stock_value'), 2),
            'first_warning' => $rows->where('status', 'first_warning')->count(),
            'second_warning' => $rows->where('status', 'second_warning')->count(),
            'critical' => $rows->where('status', 'critical')->count(),
            'urgent' => $rows->where('status', 'urgent')->count(),
        ];

        if (! empty($filters['expiry_status'])) {
            $rows = $rows->where('status', $filters['expiry_status'])->values();
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'days_window' => $maxDays,
            'actions' => self::NEAR_EXPIRY_ACTIONS,
            'summary' => $summary,
            'batches' => $rows->all(),
        ];
    }

    public function expiredBatches(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $setting = $this->inventorySettings($tenantId);
        $query = HealthMedicineBatch::where('tenant_id', $tenantId)
            ->where('current_quantity', '>', 0)
            ->where(function ($where) {
                $where->whereDate('expiry_date', '<', now()->toDateString())->orWhere('is_expired', true);
            })
            ->with(['medicine', 'supplier']);
        if (! empty($filters['medicine_id'])) {
            $query->where('medicine_id', $filters['medicine_id']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('batch_number', 'ilike', '%'.$search.'%')
                    ->orWhereHas('medicine', fn ($medicineQuery) => $medicineQuery->where('name', 'ilike', '%'.$search.'%'));
            });
        }
        $paginator = $query->orderBy('expiry_date')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthMedicineBatch $batch) => $this->batchPayload($batch, $setting));

        return $paginator;
    }

    public function nearExpiryAction(string $tenantId, string $batchId, array $data, User $actor): array
    {
        $batch = $this->findHealthBatch($tenantId, $batchId);
        if ((float) $batch->current_quantity <= 0) {
            $this->fail('batch', 'This batch has no remaining stock.');
        }
        $action = $data['action'] ?? null;
        if (! array_key_exists((string) $action, self::NEAR_EXPIRY_ACTIONS)) {
            $this->fail('action', 'Invalid near-expiry action selected.');
        }

        if ($action === 'use_first') {
            $batch->priority_dispense = true;
            $batch->near_expiry_action = 'use_first';
            $batch->near_expiry_action_at = now();
            $batch->near_expiry_action_by = $actor->id;
            $batch->save();

            return [
                'action' => 'use_first',
                'action_label' => self::NEAR_EXPIRY_ACTIONS['use_first'],
                'batch' => $this->batchPayload($batch->fresh()),
                'disposal' => null,
            ];
        }

        $method = $action === 'return_to_supplier' ? 'return' : ($data['disposal_method'] ?? 'destroy');
        $quantity = isset($data['quantity']) && $data['quantity'] !== null && $data['quantity'] !== ''
            ? (float) $data['quantity']
            : (float) $batch->current_quantity;
        $disposal = $this->createDisposal($tenantId, [
            'medicine_id' => $batch->medicine_id,
            'batch_id' => $batch->id,
            'disposal_method' => $method,
            'quantity_disposed' => $quantity,
            'disposal_date' => $data['disposal_date'] ?? now()->toDateString(),
            'reason' => $data['reason'] ?? ($action === 'return_to_supplier' ? 'Near expiry return to supplier' : 'Near expiry write-off'),
            'witness_name' => $data['witness_name'] ?? null,
            'authorization_by' => $data['authorization_by'] ?? null,
            'authorization_note' => $data['authorization_note'] ?? null,
            'is_near_expiry_action' => true,
            'notes' => $data['notes'] ?? null,
        ], $actor);

        $batch->refresh();
        $batch->near_expiry_action = $action;
        $batch->near_expiry_action_at = now();
        $batch->near_expiry_action_by = $actor->id;
        $batch->save();

        return [
            'action' => $action,
            'action_label' => self::NEAR_EXPIRY_ACTIONS[$action],
            'batch' => $this->batchPayload($batch->fresh()),
            'disposal' => $disposal,
        ];
    }

    // ===== Disposal & Accounts Write-off =====

    public function disposalPayload(HealthDisposal $disposal, bool $detail = false): array
    {
        $disposal->loadMissing(['medicine', 'batch', 'disposer', 'accountsRecorder', 'createdBy']);
        $data = $disposal->toArray();
        $data['disposal_method_label'] = HealthDisposal::METHODS[$disposal->disposal_method] ?? $disposal->disposal_method;
        $data['accounts_write_off_status_label'] = HealthDisposal::ACCOUNTS_STATUSES[$disposal->accounts_write_off_status] ?? $disposal->accounts_write_off_status;
        $data['medicine_name'] = $disposal->medicine?->name;
        $data['medicine_code'] = $disposal->medicine?->medicine_code;
        $data['medicine_strength'] = $disposal->medicine?->strength;
        $data['unit'] = $disposal->medicine?->unit;
        $data['batch_number'] = $disposal->batch?->batch_number ?: $disposal->batch_number;
        $data['disposed_by_name'] = $this->healthDisplayName($disposal->disposer);
        $data['accounts_recorded_by_name'] = $this->healthDisplayName($disposal->accountsRecorder);
        $data['created_by_name'] = $this->healthDisplayName($disposal->createdBy);
        if ($detail) {
            $data['disposal_log'] = $this->batchPayload($disposal->batch) ?? null;
        }

        return $data;
    }

    public function listDisposals(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthDisposal::where('tenant_id', $tenantId)
            ->with(['medicine', 'batch', 'disposer', 'accountsRecorder', 'createdBy']);
        foreach (['medicine_id', 'batch_id', 'disposal_method', 'accounts_write_off_status'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('disposal_date', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('disposal_date', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('disposal_code', 'ilike', '%'.$search.'%')
                    ->orWhere('batch_number', 'ilike', '%'.$search.'%')
                    ->orWhere('reason', 'ilike', '%'.$search.'%')
                    ->orWhereHas('medicine', fn ($medicineQuery) => $medicineQuery->where('name', 'ilike', '%'.$search.'%'));
            });
        }
        $paginator = $query->orderByDesc('disposal_date')->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthDisposal $disposal) => $this->disposalPayload($disposal));

        return $paginator;
    }

    public function showDisposal(string $tenantId, string $id): array
    {
        return $this->disposalPayload($this->findHealthDisposal($tenantId, $id), true);
    }

    public function createDisposal(string $tenantId, array $data, User $actor): array
    {
        $medicine = $this->findHealthMedicine($tenantId, $data['medicine_id']);
        $method = $data['disposal_method'] ?? null;
        if (! array_key_exists((string) $method, HealthDisposal::METHODS)) {
            $this->fail('disposal_method', 'Invalid disposal method selected.');
        }
        if (empty($data['batch_id'])) {
            $this->fail('batch_id', 'A medicine batch is required for disposal.');
        }
        $batch = $this->findHealthBatch($tenantId, $data['batch_id']);
        if ($batch->medicine_id !== $medicine->id) {
            $this->fail('batch_id', 'Selected batch does not belong to the medicine.');
        }
        $quantity = (float) ($data['quantity_disposed'] ?? 0);
        $available = (float) $batch->current_quantity;
        if ($quantity <= 0) {
            $this->fail('quantity_disposed', 'Disposed quantity must be greater than zero.');
        }
        if ($quantity > $available) {
            $this->fail('quantity_disposed', 'Disposed quantity ('.$quantity.') exceeds the batch stock ('.$available.').');
        }
        if ($method !== 'return' && (empty($data['witness_name']) || empty($data['authorization_by']))) {
            $this->fail('witness_name', 'Witness name and authorization are required for disposal records.');
        }
        $unitCost = $batch->unit_price !== null ? (float) $batch->unit_price : null;
        $totalValue = $unitCost !== null ? round($quantity * $unitCost, 2) : null;

        return DB::transaction(function () use ($tenantId, $data, $actor, $medicine, $batch, $method, $quantity, $unitCost, $totalValue) {
            $batch->current_quantity = round((float) $batch->current_quantity - $quantity, 2);
            if ($method === 'return') {
                $batch->returned_quantity = round((float) $batch->returned_quantity + $quantity, 2);
            } else {
                $batch->disposed_quantity = round((float) $batch->disposed_quantity + $quantity, 2);
            }
            $batch->save();

            $disposal = HealthDisposal::create([
                'tenant_id' => $tenantId,
                'disposal_code' => $this->nextNumber(HealthDisposal::class, $tenantId, 'disposal_code', 'DIS-'),
                'medicine_id' => $medicine->id,
                'batch_id' => $batch->id,
                'batch_number' => $batch->batch_number,
                'expiry_date' => $batch->expiry_date?->format('Y-m-d'),
                'disposal_date' => ! empty($data['disposal_date']) ? Carbon::parse($data['disposal_date'])->toDateString() : now()->toDateString(),
                'disposal_method' => $method,
                'quantity_disposed' => round($quantity, 2),
                'unit_cost' => $unitCost,
                'total_value' => $totalValue,
                'reason' => $data['reason'] ?? null,
                'disposed_by' => $actor->id,
                'witness_name' => $data['witness_name'] ?? null,
                'authorization_by' => $data['authorization_by'] ?? null,
                'authorization_note' => $data['authorization_note'] ?? null,
                'accounts_write_off_status' => $method === 'return' ? 'not_required' : 'pending',
                'is_near_expiry_action' => (bool) ($data['is_near_expiry_action'] ?? false),
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);

            $movementType = match ($method) {
                'return' => 'return_to_supplier',
                'destroy' => 'write_off',
                default => 'disposal',
            };
            $this->inventoryLogMovement(
                $tenantId,
                $medicine,
                $batch,
                $movementType,
                0,
                $quantity,
                $unitCost,
                'disposal',
                $disposal->id,
                $disposal->disposal_code,
                $actor->id,
                'Disposal '.$disposal->disposal_code.' ('.$method.')',
                $disposal->disposal_date
            );

            return $this->disposalPayload($disposal->fresh(), true);
        });
    }

    public function recordAccountsWriteOff(string $tenantId, string $id, array $data, User $actor): array
    {
        $disposal = $this->findHealthDisposal($tenantId, $id);
        if ($disposal->accounts_write_off_status === 'posted') {
            $this->fail('accounts_write_off_status', 'Accounts write-off entry has already been recorded for this disposal.');
        }
        if ($disposal->accounts_write_off_status === 'not_required') {
            $this->fail('accounts_write_off_status', 'Accounts write-off entry is not required for return-to-supplier disposals.');
        }
        $disposal->accounts_write_off_status = 'posted';
        $disposal->accounts_write_off_reference = $data['reference'] ?? $data['accounts_write_off_reference'] ?? ('WO-'.$disposal->disposal_code);
        $disposal->accounts_recorded_at = now();
        $disposal->accounts_recorded_by = $actor->id;
        if (! empty($data['notes'])) {
            $disposal->notes = trim(((string) $disposal->notes !== '' ? $disposal->notes."\n" : '').$data['notes']);
        }
        $disposal->save();

        return $this->disposalPayload($disposal->fresh(), true);
    }

    // ===== Low Stock Alerts =====

    protected function suggestedReorderQuantity(HealthMedicine $medicine, float $availableStock): float
    {
        if ((float) ($medicine->reorder_quantity ?? 0) > 0) {
            return round((float) $medicine->reorder_quantity, 2);
        }
        $target = (float) ($medicine->max_stock_level ?? 0);
        if ($target <= 0) {
            $target = max((float) $medicine->min_stock_level * 2, (float) $medicine->min_stock_level + 1);
        }

        return round(max($target - $availableStock, (float) $medicine->min_stock_level, 1), 2);
    }

    protected function resolveLowStockAlertsForMedicine(string $tenantId, HealthMedicine $medicine): int
    {
        $setting = $this->inventorySettings($tenantId);
        $medicine->load('batches');
        $metrics = $this->inventoryStockMetrics($medicine, $setting);
        $activeLevel = $metrics['low_stock_alert_level'];
        $resolved = 0;
        foreach (HealthLowStockAlert::where('tenant_id', $tenantId)
            ->where('medicine_id', $medicine->id)
            ->where('status', 'active')
            ->get() as $alert) {
            if ($alert->alert_level !== $activeLevel) {
                $alert->status = 'resolved';
                $alert->resolved_at = now();
                $alert->save();
                $resolved++;
            }
        }

        return $resolved;
    }

    public function runLowStockAlerts(?string $tenantId = null): array
    {
        $tenantIds = $tenantId ? [$tenantId] : Tenant::pluck('id')->all();
        $summary = [
            'tenants' => 0,
            'medicines_checked' => 0,
            'yellow' => 0,
            'orange' => 0,
            'red' => 0,
            'alerts_created' => 0,
            'alerts_reactivated' => 0,
            'alerts_resolved' => 0,
            'notifications_sent' => 0,
        ];
        $roles = ['school_admin', 'principal', 'school_nurse', 'medical_officer', 'nurse', 'first_aid_officer'];

        foreach ($tenantIds as $tid) {
            $setting = $this->inventorySettings($tid);
            $medicines = HealthMedicine::where('tenant_id', $tid)
                ->where('is_active', true)
                ->with(['batches', 'preferredSupplier'])
                ->get();
            $summary['tenants']++;
            foreach ($medicines as $medicine) {
                $summary['medicines_checked']++;
                $metrics = $this->inventoryStockMetrics($medicine, $setting);
                $level = $metrics['low_stock_alert_level'];
                if ($level === null) {
                    $resolved = HealthLowStockAlert::where('tenant_id', $tid)
                        ->where('medicine_id', $medicine->id)
                        ->where('status', 'active')
                        ->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]);
                    $summary['alerts_resolved'] += $resolved;
                    continue;
                }
                $summary[$level]++;
                $minStock = (float) ($medicine->min_stock_level ?? 0);
                $available = (float) $metrics['available_stock'];
                $percent = $minStock > 0 ? round(($available / $minStock) * 100, 2) : null;
                $alert = HealthLowStockAlert::where('tenant_id', $tid)
                    ->where('medicine_id', $medicine->id)
                    ->where('alert_level', $level)
                    ->first();
                $isNew = $alert === null;
                $reactivated = $alert !== null && $alert->status === 'resolved';
                if ($isNew || $reactivated) {
                    $reorderQty = $this->suggestedReorderQuantity($medicine, $available);
                    $label = HealthLowStockAlert::ALERT_LEVELS[$level] ?? $level;
                    $variables = [
                        'medicine_name' => $medicine->name,
                        'medicine_code' => $medicine->medicine_code,
                        'current_stock' => (string) round($available, 2),
                        'available_stock' => (string) round($available, 2),
                        'min_stock_level' => (string) $minStock,
                        'unit' => $medicine->unit ?? 'pcs',
                        'alert_level' => $level,
                        'alert_level_label' => $label,
                        'percent_remaining' => (string) ($percent ?? ''),
                        'suggested_reorder_quantity' => (string) $reorderQty,
                        'message' => 'Low stock '.$label.': '.$medicine->name.' has '.$available.' '.($medicine->unit ?? 'pcs').' available against minimum '.$minStock.'. Suggested reorder quantity: '.$reorderQty.'.',
                        'school_name' => $this->healthSchoolName($tid),
                        'date' => now()->format('d M Y'),
                        'time' => now()->format('h:i A'),
                        'subject' => 'Low Stock Alert: '.$medicine->name,
                    ];
                    $recipientIds = $this->usersForRoles($tid, $roles);
                    $notify = $this->notifyHealthUsers($tid, 'health.inventory.low_stock_alert', $variables, $recipientIds);
                    if (! $alert) {
                        $alert = new HealthLowStockAlert([
                            'tenant_id' => $tid,
                            'medicine_id' => $medicine->id,
                            'alert_level' => $level,
                        ]);
                        $summary['alerts_created']++;
                    } else {
                        $summary['alerts_reactivated']++;
                    }
                    $alert->current_stock = round($available, 2);
                    $alert->min_stock_level = $minStock;
                    $alert->percent_remaining = $percent;
                    $alert->status = 'active';
                    $alert->notification_result = $notify;
                    $alert->notified_at = now();
                    $alert->resolved_at = null;
                    $alert->save();
                    $summary['notifications_sent'] += (int) ($notify['queued'] ?? 0);
                } else {
                    $alert->current_stock = round($available, 2);
                    $alert->min_stock_level = $minStock;
                    $alert->percent_remaining = $percent;
                    $alert->save();
                }

                $otherResolved = HealthLowStockAlert::where('tenant_id', $tid)
                    ->where('medicine_id', $medicine->id)
                    ->where('id', '!=', $alert->id)
                    ->where('status', 'active')
                    ->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]);
                $summary['alerts_resolved'] += $otherResolved;
            }
        }

        return $summary;
    }

    public function lowStockAlertPayload(HealthLowStockAlert $alert): array
    {
        $alert->loadMissing('medicine');
        $data = $alert->toArray();
        $data['alert_level_label'] = HealthLowStockAlert::ALERT_LEVELS[$alert->alert_level] ?? $alert->alert_level;
        $data['status_label'] = HealthLowStockAlert::STATUSES[$alert->status] ?? $alert->status;
        $data['medicine_name'] = $alert->medicine?->name;
        $data['medicine_code'] = $alert->medicine?->medicine_code;
        $data['medicine_strength'] = $alert->medicine?->strength;
        $data['unit'] = $alert->medicine?->unit;
        $data['suggested_reorder_quantity'] = $alert->medicine
            ? $this->suggestedReorderQuantity($alert->medicine, (float) $alert->current_stock)
            : null;

        return $data;
    }

    public function listLowStockAlerts(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthLowStockAlert::where('tenant_id', $tenantId)->with('medicine');
        foreach (['alert_level', 'status', 'medicine_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->whereHas('medicine', function ($medicineQuery) use ($search) {
                $medicineQuery->where('name', 'ilike', '%'.$search.'%')
                    ->orWhere('medicine_code', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByRaw("CASE alert_level WHEN 'red' THEN 1 WHEN 'orange' THEN 2 ELSE 3 END")
            ->orderByDesc('notified_at')
            ->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthLowStockAlert $alert) => $this->lowStockAlertPayload($alert));

        return $paginator;
    }

    public function lowStockDashboard(string $tenantId): array
    {
        $setting = $this->inventorySettings($tenantId);
        $medicines = HealthMedicine::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with(['batches', 'preferredSupplier'])
            ->orderBy('name')
            ->get();
        $rows = [];
        $summary = [
            'total_medicines' => $medicines->count(),
            'yellow' => 0,
            'orange' => 0,
            'red' => 0,
            'out_of_stock' => 0,
            'total_stock_value' => 0.0,
        ];
        foreach ($medicines as $medicine) {
            $metrics = $this->inventoryStockMetrics($medicine, $setting);
            $summary['total_stock_value'] += $metrics['stock_value'];
            if ($metrics['stock_status'] === 'out_of_stock') {
                $summary['out_of_stock']++;
            }
            $level = $metrics['low_stock_alert_level'];
            if ($level === null) {
                continue;
            }
            $summary[$level]++;
            $rows[] = [
                'medicine_id' => $medicine->id,
                'medicine_code' => $medicine->medicine_code,
                'medicine_name' => $medicine->name,
                'category' => $medicine->category,
                'unit' => $medicine->unit,
                'available_stock' => $metrics['available_stock'],
                'min_stock_level' => (float) $medicine->min_stock_level,
                'low_stock_alert_level' => $level,
                'low_stock_alert_label' => HealthLowStockAlert::ALERT_LEVELS[$level] ?? $level,
                'percent_remaining' => (float) $medicine->min_stock_level > 0
                    ? round(($metrics['available_stock'] / (float) $medicine->min_stock_level) * 100, 2)
                    : null,
                'suggested_reorder_quantity' => $this->suggestedReorderQuantity($medicine, (float) $metrics['available_stock']),
                'preferred_supplier_id' => $medicine->preferred_supplier_id,
                'preferred_supplier_name' => $medicine->preferredSupplier?->name,
                'stock_status' => $metrics['stock_status'],
            ];
        }
        usort($rows, function ($a, $b) {
            $order = ['red' => 1, 'orange' => 2, 'yellow' => 3];

            return ($order[$a['low_stock_alert_level']] ?? 9) <=> ($order[$b['low_stock_alert_level']] ?? 9);
        });

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_medicines' => $summary['total_medicines'],
                'yellow' => $summary['yellow'],
                'orange' => $summary['orange'],
                'red' => $summary['red'],
                'out_of_stock' => $summary['out_of_stock'],
                'total_stock_value' => round($summary['total_stock_value'], 2),
            ],
            'medicines' => $rows,
        ];
    }

    // ===== Weekly Principal Summary =====

    public function sendWeeklySummaries(?string $tenantId = null): array
    {
        $tenantIds = $tenantId ? [$tenantId] : Tenant::pluck('id')->all();
        $summary = ['tenants' => 0, 'notifications_sent' => 0, 'details' => []];
        foreach ($tenantIds as $tid) {
            $setting = $this->inventorySettings($tid);
            $lowCounts = ['yellow' => 0, 'orange' => 0, 'red' => 0];
            $totalValue = 0.0;
            $medicines = HealthMedicine::where('tenant_id', $tid)->where('is_active', true)->with('batches')->get();
            foreach ($medicines as $medicine) {
                $metrics = $this->inventoryStockMetrics($medicine, $setting);
                $totalValue += $metrics['stock_value'];
                if ($metrics['low_stock_alert_level'] !== null) {
                    $lowCounts[$metrics['low_stock_alert_level']]++;
                }
            }
            $expiredCount = HealthMedicineBatch::where('tenant_id', $tid)
                ->where('current_quantity', '>', 0)
                ->whereDate('expiry_date', '<', now()->toDateString())
                ->count();
            $alertDays = $this->inventoryExpiryAlertDays($setting);
            $nearExpiryCount = HealthMedicineBatch::where('tenant_id', $tid)
                ->where('current_quantity', '>', 0)
                ->whereDate('expiry_date', '>=', now()->toDateString())
                ->whereDate('expiry_date', '<=', now()->addDays($alertDays['critical'])->toDateString())
                ->count();
            $pendingEntries = HealthStockEntry::where('tenant_id', $tid)->where('status', 'pending_approval')->count();
            $pendingRequests = HealthPurchaseRequest::where('tenant_id', $tid)->where('status', 'pending_approval')->count();
            $lowTotal = $lowCounts['yellow'] + $lowCounts['orange'] + $lowCounts['red'];
            $weekStart = now()->startOfWeek()->format('d M Y');
            $weekEnd = now()->endOfWeek()->format('d M Y');
            $message = 'Weekly medicine stock summary ('.$weekStart.' - '.$weekEnd.'): '.$lowTotal.' low stock medicines ('.$lowCounts['red'].' red, '.$lowCounts['orange'].' orange, '.$lowCounts['yellow'].' yellow), '.$nearExpiryCount.' batches expiring within '.$alertDays['critical'].' days, '.$expiredCount.' expired batches, '.$pendingEntries.' stock entries and '.$pendingRequests.' purchase requests awaiting approval. Total stock value: '.round($totalValue, 2).'.';
            $variables = [
                'low_stock_count' => (string) $lowTotal,
                'red_alert_count' => (string) $lowCounts['red'],
                'orange_alert_count' => (string) $lowCounts['orange'],
                'yellow_alert_count' => (string) $lowCounts['yellow'],
                'near_expiry_count' => (string) $nearExpiryCount,
                'expired_count' => (string) $expiredCount,
                'pending_stock_entries' => (string) $pendingEntries,
                'pending_purchase_requests' => (string) $pendingRequests,
                'stock_value' => (string) round($totalValue, 2),
                'week_range' => $weekStart.' - '.$weekEnd,
                'message' => $message,
                'summary_message' => $message,
                'school_name' => $this->healthSchoolName($tid),
                'date' => now()->format('d M Y'),
                'time' => now()->format('h:i A'),
                'subject' => 'Weekly Medicine Stock Summary',
            ];
            $recipientIds = $this->usersForRoles($tid, ['principal', 'vice_principal', 'school_admin']);
            $notify = $this->notifyHealthUsers($tid, 'health.inventory.weekly_summary', $variables, $recipientIds);
            $summary['tenants']++;
            $summary['notifications_sent'] += (int) ($notify['queued'] ?? 0);
            $summary['details'][] = [
                'tenant_id' => $tid,
                'low_stock_count' => $lowTotal,
                'near_expiry_count' => $nearExpiryCount,
                'expired_count' => $expiredCount,
                'notification' => $notify,
            ];
        }

        return $summary;
    }
}
