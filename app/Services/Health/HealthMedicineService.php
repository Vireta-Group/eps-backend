<?php

namespace App\Services\Health;

use App\Models\HealthControlledMedicineLog;
use App\Models\HealthDispensing;
use App\Models\HealthInventorySetting;
use App\Models\HealthMedicine;
use App\Models\HealthMedicineBatch;
use App\Models\HealthPrescription;
use App\Models\HealthPrescriptionItem;
use App\Models\HealthStockMovement;
use App\Models\HealthVisit;
use App\Models\Student;
use App\Models\User;
use App\Services\Health\Concerns\HealthHelpers;
use App\Services\Notifications\NotificationEngine;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class HealthMedicineService
{
    use HealthHelpers;

    public const EXPIRY_TIMELINE_DAYS = [
        'first_warning' => 90,
        'second_warning' => 60,
        'critical' => 30,
        'urgent' => 15,
    ];

    public const STOCK_STATUSES = [
        'ok' => 'OK',
        'low' => 'Low',
        'critical' => 'Critical',
        'expired' => 'Expired',
        'out_of_stock' => 'Out of Stock',
    ];

    public const SERIOUS_CATEGORIES = [
        'antibiotic',
        'prescription',
        'emergency',
        'controlled',
    ];

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(): array
    {
        return [
            'categories' => HealthMedicine::CATEGORIES,
            'dosage_forms' => HealthMedicine::DOSAGE_FORMS,
            'storage_requirements' => HealthMedicine::STORAGE_REQUIREMENTS,
            'quality_checks' => HealthMedicineBatch::QUALITY_CHECKS,
            'prescription_statuses' => HealthPrescription::STATUSES,
            'routes' => HealthPrescriptionItem::ROUTES,
            'prescription_types' => HealthDispensing::PRESCRIPTION_TYPES,
            'stock_statuses' => self::STOCK_STATUSES,
            'expiry_timeline_days' => self::EXPIRY_TIMELINE_DAYS,
        ];
    }

    // ===== Medicines =====

    protected function batchStockMetrics(HealthMedicine $medicine): array
    {
        $batches = $medicine->relationLoaded('batches')
            ? $medicine->batches
            : $medicine->batches()->get();
        $today = now()->toDateString();
        $currentStock = 0.0;
        $expiredStock = 0.0;
        $nearestExpiry = null;

        foreach ($batches as $batch) {
            $qty = (float) $batch->current_quantity;
            if ($qty <= 0) {
                continue;
            }
            $currentStock += $qty;
            $expiry = $batch->expiry_date?->format('Y-m-d');
            if ($expiry !== null && $expiry < $today) {
                $expiredStock += $qty;
            } else {
                if ($expiry !== null && ($nearestExpiry === null || $expiry < $nearestExpiry)) {
                    $nearestExpiry = $expiry;
                }
            }
        }

        $availableStock = max(0, $currentStock - $expiredStock);
        $minStock = (float) ($medicine->min_stock_level ?? 0);

        if ($availableStock <= 0 && $expiredStock > 0) {
            $status = 'expired';
        } elseif ($availableStock <= 0) {
            $status = 'out_of_stock';
        } elseif ($minStock > 0 && $availableStock <= ($minStock * 0.5)) {
            $status = 'critical';
        } elseif ($minStock > 0 && $availableStock <= $minStock) {
            $status = 'low';
        } else {
            $status = 'ok';
        }

        return [
            'current_stock' => round($currentStock, 2),
            'available_stock' => round($availableStock, 2),
            'expired_stock' => round($expiredStock, 2),
            'nearest_expiry' => $nearestExpiry,
            'stock_status' => $status,
            'stock_status_label' => self::STOCK_STATUSES[$status] ?? $status,
        ];
    }

    public function medicinePayload(HealthMedicine $medicine, bool $detail = false): array
    {
        $medicine->loadMissing(['batches', 'preferredSupplier']);
        $data = $medicine->toArray();
        $data['category_label'] = HealthMedicine::CATEGORIES[$medicine->category] ?? $medicine->category;
        $data['dosage_form_label'] = HealthMedicine::DOSAGE_FORMS[$medicine->dosage_form] ?? $medicine->dosage_form;
        $data['storage_requirement_label'] = HealthMedicine::STORAGE_REQUIREMENTS[$medicine->storage_requirement] ?? $medicine->storage_requirement;
        $data['preferred_supplier_name'] = $medicine->preferredSupplier?->name;
        $data['is_critical'] = (bool) $medicine->is_critical;
        $metrics = $this->batchStockMetrics($medicine);
        $data += $metrics;
        $data['batches_count'] = $medicine->batches->count();
        $data['is_low_stock'] = in_array($metrics['stock_status'], ['low', 'critical', 'out_of_stock'], true);
        $data['is_expired'] = $metrics['stock_status'] === 'expired';

        if ($detail) {
            $data['batches'] = $medicine->batches
                ->sortBy(fn (HealthMedicineBatch $batch) => ($batch->expiry_date?->format('Y-m-d') ?? '9999-12-31').'-'.$batch->batch_number)
                ->map(fn (HealthMedicineBatch $batch) => $this->batchPayload($batch))
                ->values()
                ->all();
        }

        return $data;
    }

    public function listMedicines(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthMedicine::where('tenant_id', $tenantId)->with('batches');
        foreach (['category', 'dosage_form', 'storage_requirement'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('is_controlled', $filters) && $filters['is_controlled'] !== null && $filters['is_controlled'] !== '') {
            $query->where('is_controlled', filter_var($filters['is_controlled'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('prescription_required', $filters) && $filters['prescription_required'] !== null && $filters['prescription_required'] !== '') {
            $query->where('prescription_required', filter_var($filters['prescription_required'], FILTER_VALIDATE_BOOLEAN));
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
        $paginator = $query->orderBy('name')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthMedicine $medicine) => $this->medicinePayload($medicine));

        return $paginator;
    }

    public function showMedicine(string $tenantId, string $id): array
    {
        return $this->medicinePayload($this->findHealthMedicine($tenantId, $id), true);
    }

    public function createMedicine(string $tenantId, array $data, User $actor): array
    {
        $supplierId = null;
        if (! empty($data['preferred_supplier_id'])) {
            $supplierId = $this->findHealthSupplier($tenantId, (string) $data['preferred_supplier_id'])->id;
        }
        $medicine = HealthMedicine::create([
            'tenant_id' => $tenantId,
            'medicine_code' => $this->nextNumber(HealthMedicine::class, $tenantId, 'medicine_code', 'MED-'),
            'name' => $data['name'],
            'generic_name' => $data['generic_name'] ?? null,
            'brand_name' => $data['brand_name'] ?? null,
            'category' => $data['category'],
            'dosage_form' => $data['dosage_form'],
            'strength' => $data['strength'] ?? null,
            'unit' => $data['unit'] ?? 'pcs',
            'min_stock_level' => $data['min_stock_level'] ?? 0,
            'max_stock_level' => $data['max_stock_level'] ?? null,
            'reorder_quantity' => $data['reorder_quantity'] ?? null,
            'storage_requirement' => $data['storage_requirement'] ?? 'room_temperature',
            'prescription_required' => (bool) ($data['prescription_required'] ?? false),
            'is_controlled' => (bool) ($data['is_controlled'] ?? false),
            'preferred_supplier_id' => $supplierId,
            'is_critical' => (bool) ($data['is_critical'] ?? false),
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->medicinePayload($medicine->fresh(), true);
    }

    public function updateMedicine(string $tenantId, string $id, array $data, User $actor): array
    {
        $medicine = $this->findHealthMedicine($tenantId, $id);
        $fields = [
            'name', 'generic_name', 'brand_name', 'category', 'dosage_form', 'strength', 'unit',
            'min_stock_level', 'max_stock_level', 'reorder_quantity', 'storage_requirement',
            'notes',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $medicine->{$field} = $data[$field];
            }
        }
        foreach (['prescription_required', 'is_controlled', 'is_active', 'is_critical'] as $boolField) {
            if (array_key_exists($boolField, $data)) {
                $medicine->{$boolField} = (bool) $data[$boolField];
            }
        }
        if (array_key_exists('preferred_supplier_id', $data)) {
            $medicine->preferred_supplier_id = ! empty($data['preferred_supplier_id'])
                ? $this->findHealthSupplier($tenantId, (string) $data['preferred_supplier_id'])->id
                : null;
        }
        $medicine->updated_by = $actor->id;
        $medicine->save();

        return $this->medicinePayload($medicine->fresh(), true);
    }

    public function deleteMedicine(string $tenantId, string $id): array
    {
        $medicine = $this->findHealthMedicine($tenantId, $id);
        if ($medicine->batches()->exists() || $medicine->prescriptionItems()->exists() || $medicine->dispensings()->exists()) {
            $this->fail('medicine', 'Cannot delete a medicine with stock batches or prescription/dispensing history. Deactivate it instead.');
        }
        $medicine->delete();

        return ['deleted' => true, 'id' => $id];
    }

    // ===== Stock Batches =====

    public function expiryStatusFor(?string $expiryDate, ?int $quantity = null): array
    {
        if ($expiryDate === null) {
            return ['status' => 'unknown', 'label' => 'Unknown', 'days_until_expiry' => null];
        }
        $today = Carbon::today();
        $expiry = Carbon::parse($expiryDate)->startOfDay();
        $days = (int) $today->diffInDays($expiry, false);
        $hasStock = $quantity === null || (float) $quantity > 0;

        if ($days < 0) {
            $status = 'expired';
            $label = 'Expired';
        } elseif (! $hasStock) {
            $status = 'depleted';
            $label = 'Depleted';
        } elseif ($days <= self::EXPIRY_TIMELINE_DAYS['urgent']) {
            $status = 'urgent';
            $label = 'Urgent Action Required';
        } elseif ($days <= self::EXPIRY_TIMELINE_DAYS['critical']) {
            $status = 'critical';
            $label = 'Critical Alert';
        } elseif ($days <= self::EXPIRY_TIMELINE_DAYS['second_warning']) {
            $status = 'second_warning';
            $label = 'Second Warning';
        } elseif ($days <= self::EXPIRY_TIMELINE_DAYS['first_warning']) {
            $status = 'first_warning';
            $label = 'First Warning';
        } else {
            $status = 'ok';
            $label = 'OK';
        }

        return ['status' => $status, 'label' => $label, 'days_until_expiry' => $days];
    }

    public function batchPayload(HealthMedicineBatch $batch): array
    {
        $batch->loadMissing(['medicine', 'receiver']);
        $data = $batch->toArray();
        $data['medicine_name'] = $batch->medicine?->name;
        $data['medicine_code'] = $batch->medicine?->medicine_code;
        $data['medicine_strength'] = $batch->medicine?->strength;
        $data['unit'] = $batch->medicine?->unit;
        $data['received_by_name'] = $this->healthDisplayName($batch->receiver);
        $data['quality_check_label'] = HealthMedicineBatch::QUALITY_CHECKS[$batch->quality_check] ?? $batch->quality_check;
        $data += $this->expiryStatusFor($batch->expiry_date?->format('Y-m-d'), (float) $batch->current_quantity);
        $data['is_expired'] = ($data['status'] ?? null) === 'expired';
        $data['is_depleted'] = (float) $batch->current_quantity <= 0;
        $data['stock_value'] = round((float) $batch->current_quantity * (float) ($batch->unit_price ?? 0), 2);

        return $data;
    }

    public function listBatches(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthMedicineBatch::where('tenant_id', $tenantId)->with(['medicine', 'receiver']);
        if (! empty($filters['medicine_id'])) {
            $query->where('medicine_id', $filters['medicine_id']);
        }
        if (! empty($filters['quality_check'])) {
            $query->where('quality_check', $filters['quality_check']);
        }
        if (! empty($filters['expiry_status'])) {
            $today = Carbon::today();
            switch ($filters['expiry_status']) {
                case 'expired':
                    $query->whereDate('expiry_date', '<', $today->toDateString());
                    break;
                case 'urgent':
                    $query->whereDate('expiry_date', '>=', $today->toDateString())
                        ->whereDate('expiry_date', '<=', $today->copy()->addDays(15)->toDateString());
                    break;
                case 'critical':
                    $query->whereDate('expiry_date', '>=', $today->toDateString())
                        ->whereDate('expiry_date', '<=', $today->copy()->addDays(30)->toDateString());
                    break;
                case 'warning':
                    $query->whereDate('expiry_date', '>=', $today->toDateString())
                        ->whereDate('expiry_date', '<=', $today->copy()->addDays(90)->toDateString());
                    break;
                case 'ok':
                    $query->whereDate('expiry_date', '>', $today->copy()->addDays(90)->toDateString());
                    break;
            }
        }
        if (! empty($filters['expiring_within_days'])) {
            $query->whereDate('expiry_date', '>=', now()->toDateString())
                ->whereDate('expiry_date', '<=', now()->addDays((int) $filters['expiring_within_days'])->toDateString());
        }
        if (array_key_exists('in_stock', $filters) && $filters['in_stock'] !== null && $filters['in_stock'] !== '') {
            if (filter_var($filters['in_stock'], FILTER_VALIDATE_BOOLEAN)) {
                $query->where('current_quantity', '>', 0);
            } else {
                $query->where('current_quantity', '<=', 0);
            }
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('batch_number', 'ilike', '%'.$search.'%')
                    ->orWhere('supplier_name', 'ilike', '%'.$search.'%')
                    ->orWhere('invoice_number', 'ilike', '%'.$search.'%')
                    ->orWhereHas('medicine', fn ($medicineQuery) => $medicineQuery
                        ->where('name', 'ilike', '%'.$search.'%')
                        ->orWhere('medicine_code', 'ilike', '%'.$search.'%'));
            });
        }
        $paginator = $query->orderBy('expiry_date')->orderBy('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthMedicineBatch $batch) => $this->batchPayload($batch));

        return $paginator;
    }

    public function showBatch(string $tenantId, string $id): array
    {
        return $this->batchPayload($this->findHealthBatch($tenantId, $id));
    }

    public function storeBatch(string $tenantId, array $data, User $actor): array
    {
        $medicine = $this->findHealthMedicine($tenantId, $data['medicine_id']);
        if (! $medicine->is_active) {
            $this->fail('medicine_id', 'Selected medicine is inactive.');
        }
        $batchNumber = trim((string) $data['batch_number']);
        $exists = HealthMedicineBatch::where('tenant_id', $tenantId)
            ->where('medicine_id', $medicine->id)
            ->where('batch_number', $batchNumber)
            ->exists();
        if ($exists) {
            $this->fail('batch_number', 'This batch number is already registered for the selected medicine.');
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
        $unitPrice = array_key_exists('unit_price', $data) && $data['unit_price'] !== null
            ? (float) $data['unit_price']
            : null;
        $totalCost = array_key_exists('total_cost', $data) && $data['total_cost'] !== null
            ? (float) $data['total_cost']
            : ($unitPrice !== null ? round($unitPrice * $quantity, 2) : null);

        $batch = HealthMedicineBatch::create([
            'tenant_id' => $tenantId,
            'medicine_id' => $medicine->id,
            'batch_number' => $batchNumber,
            'supplier_name' => $data['supplier_name'] ?? null,
            'purchase_date' => ! empty($data['purchase_date'])
                ? Carbon::parse($data['purchase_date'])->toDateString()
                : now()->toDateString(),
            'manufacturing_date' => ! empty($data['manufacturing_date'])
                ? Carbon::parse($data['manufacturing_date'])->toDateString()
                : null,
            'expiry_date' => $expiryDate->toDateString(),
            'received_quantity' => $quantity,
            'current_quantity' => $quantity,
            'unit_price' => $unitPrice,
            'total_cost' => $totalCost,
            'invoice_number' => $data['invoice_number'] ?? null,
            'invoice_url' => $data['invoice_url'] ?? null,
            'received_by' => $receivedBy->id,
            'quality_check' => $data['quality_check'] ?? 'ok',
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        $this->logStockMovement(
            $tenantId,
            $medicine,
            $batch->fresh(),
            'purchase',
            $quantity,
            0,
            $unitPrice,
            'batch',
            $batch->id,
            $batch->batch_number,
            $actor->id,
            'Batch registered via stock entry',
            $batch->purchase_date
        );

        return $this->batchPayload($batch->fresh());
    }

    public function stockSummary(string $tenantId, array $filters = []): array
    {
        $query = HealthMedicine::where('tenant_id', $tenantId)->with('batches');
        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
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
        $rows = $medicines->map(fn (HealthMedicine $medicine) => $this->medicinePayload($medicine))->values();

        $counts = [
            'total_medicines' => $rows->count(),
            'ok' => $rows->where('stock_status', 'ok')->count(),
            'low' => $rows->where('stock_status', 'low')->count(),
            'critical' => $rows->where('stock_status', 'critical')->count(),
            'expired' => $rows->where('stock_status', 'expired')->count(),
            'out_of_stock' => $rows->where('stock_status', 'out_of_stock')->count(),
        ];

        if (! empty($filters['stock_status'])) {
            $rows = $rows->where('stock_status', $filters['stock_status'])->values();
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => $counts,
            'medicines' => $rows->all(),
        ];
    }

    // ===== Prescriptions =====

    protected function itemPayload(HealthPrescriptionItem $item, ?string $tenantId = null): array
    {
        $tenantId = $tenantId ?: $item->tenant_id;
        $item->loadMissing('medicine');
        $dispensed = (float) HealthDispensing::where('tenant_id', $tenantId)
            ->where('prescription_item_id', $item->id)
            ->sum('quantity_dispensed');
        $prescribed = $item->quantity !== null ? (float) $item->quantity : null;
        $data = $item->toArray();
        $data['medicine_name'] = $item->medicine_name ?: $item->medicine?->name;
        $data['medicine_strength'] = $item->medicine?->strength;
        $data['medicine_unit'] = $item->medicine?->unit;
        $data['route_label'] = HealthPrescriptionItem::ROUTES[$item->route] ?? $item->route;
        $data['dispensed_quantity'] = round($dispensed, 2);
        $data['remaining_quantity'] = $prescribed !== null ? max(0, round($prescribed - $dispensed, 2)) : null;
        $data['is_fully_dispensed'] = $prescribed !== null
            ? $dispensed >= $prescribed
            : $dispensed > 0;

        return $data;
    }

    public function prescriptionPayload(HealthPrescription $prescription, bool $detail = false): array
    {
        $prescription->loadMissing(['visit', 'prescriber', 'items.medicine', 'dispensings']);
        $data = $prescription->toArray();
        $data['status_label'] = HealthPrescription::STATUSES[$prescription->status] ?? $prescription->status;
        $data['patient_type_label'] = HealthVisit::PATIENT_TYPES[$prescription->patient_type] ?? $prescription->patient_type;
        $data['visit_code'] = $prescription->visit?->visit_code;
        $data['prescribed_by_name'] = $this->healthDisplayName($prescription->prescriber);
        $data['allergy_alert'] = (bool) $prescription->allergy_alert;
        $data['items_count'] = $prescription->items->count();
        $data['dispensings_count'] = $prescription->dispensings->count();
        $data['items'] = $prescription->items
            ->map(fn (HealthPrescriptionItem $item) => $this->itemPayload($item))
            ->values()
            ->all();
        $data['has_controlled_items'] = $prescription->items->contains(fn (HealthPrescriptionItem $item) => (bool) $item->is_controlled);

        if ($detail) {
            $data['dispensings'] = $prescription->dispensings
                ->sortByDesc(fn (HealthDispensing $dispensing) => $dispensing->dispensed_at?->timestamp ?? 0)
                ->values()
                ->map(fn (HealthDispensing $dispensing) => $this->dispensingPayload($dispensing))
                ->all();
        }

        return $data;
    }

    public function listPrescriptions(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthPrescription::where('tenant_id', $tenantId)
            ->with(['visit', 'prescriber', 'items.medicine', 'dispensings']);
        foreach (['visit_id', 'patient_type', 'patient_id', 'status'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (array_key_exists('allergy_alert', $filters) && $filters['allergy_alert'] !== null && $filters['allergy_alert'] !== '') {
            $query->where('allergy_alert', filter_var($filters['allergy_alert'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('prescription_code', 'ilike', '%'.$search.'%')
                    ->orWhere('patient_name', 'ilike', '%'.$search.'%')
                    ->orWhereHas('items', fn ($itemQuery) => $itemQuery->where('medicine_name', 'ilike', '%'.$search.'%'));
            });
        }
        $paginator = $query->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthPrescription $prescription) => $this->prescriptionPayload($prescription));

        return $paginator;
    }

    public function showPrescription(string $tenantId, string $id): array
    {
        return $this->prescriptionPayload($this->findHealthPrescription($tenantId, $id), true);
    }

    protected function allergyMatches(string $allergyName, array $candidates): bool
    {
        $allergy = Str::lower(trim($allergyName));
        if ($allergy === '') {
            return false;
        }
        foreach ($candidates as $candidate) {
            $value = Str::lower(trim((string) $candidate));
            if ($value === '' || strlen($value) < 3) {
                continue;
            }
            if ($value === $allergy || str_contains($value, $allergy) || str_contains($allergy, $value)) {
                return true;
            }
        }

        return false;
    }

    public function createPrescription(string $tenantId, array $data, User $actor): array
    {
        $visit = $this->findHealthVisit($tenantId, $data['visit_id']);
        $items = (array) ($data['items'] ?? []);
        if (! $items) {
            $this->fail('items', 'At least one prescription item is required.');
        }

        $knownAllergies = array_values((array) ($visit->known_allergies ?? []));
        $allergyHits = [];
        $resolvedItems = [];

        foreach ($items as $index => $row) {
            $medicine = null;
            if (! empty($row['medicine_id'])) {
                $medicine = $this->findHealthMedicine($tenantId, $row['medicine_id']);
                if (! $medicine->is_active) {
                    $this->fail('items.'.$index.'.medicine_id', 'Selected medicine is inactive.');
                }
            } elseif (! empty($row['medicine_code'])) {
                $medicine = HealthMedicine::where('tenant_id', $tenantId)
                    ->where('medicine_code', $row['medicine_code'])
                    ->first();
                if (! $medicine) {
                    $this->fail('items.'.$index.'.medicine_code', 'Medicine not found for the given code.');
                }
            } elseif (! empty($row['medicine_name'])) {
                $medicine = HealthMedicine::where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->where(function ($where) use ($row) {
                        $where->where('name', 'ilike', $row['medicine_name'])
                            ->orWhere('generic_name', 'ilike', $row['medicine_name'])
                            ->orWhere('brand_name', 'ilike', $row['medicine_name']);
                    })
                    ->first();
            }

            $medicineName = trim((string) ($row['medicine_name'] ?? $medicine?->name ?? ''));
            if ($medicineName === '') {
                $this->fail('items.'.$index.'.medicine_name', 'Medicine name is required for each prescription item.');
            }
            $route = $row['route'] ?? 'oral';
            if (! array_key_exists($route, HealthPrescriptionItem::ROUTES)) {
                $this->fail('items.'.$index.'.route', 'Invalid route selected.');
            }

            $candidates = array_filter([
                $medicineName,
                $medicine?->name,
                $medicine?->generic_name,
                $medicine?->brand_name,
            ]);
            foreach ($knownAllergies as $allergy) {
                $allergyName = is_array($allergy)
                    ? (string) ($allergy['allergy_name'] ?? $allergy['name'] ?? '')
                    : (string) $allergy;
                if ($this->allergyMatches($allergyName, $candidates)) {
                    $allergyHits[$medicineName] = $allergyName;
                }
            }

            $isControlled = array_key_exists('is_controlled', $row)
                ? (bool) $row['is_controlled']
                : (bool) ($medicine?->is_controlled ?? false);
            $isOtc = array_key_exists('is_otc', $row)
                ? (bool) $row['is_otc']
                : ($medicine
                    ? (! $medicine->prescription_required && ! $isControlled && ! in_array($medicine->category, ['antibiotic', 'prescription', 'emergency'], true))
                    : false);

            $resolvedItems[] = [
                'medicine_id' => $medicine?->id,
                'medicine_name' => $medicineName,
                'dosage' => $row['dosage'],
                'frequency' => $row['frequency'],
                'duration' => $row['duration'],
                'route' => $route,
                'special_instructions' => $row['special_instructions'] ?? null,
                'quantity' => array_key_exists('quantity', $row) && $row['quantity'] !== null ? $row['quantity'] : null,
                'is_otc' => $isOtc,
                'is_controlled' => $isControlled,
                'notes' => $row['notes'] ?? null,
            ];
        }

        $allergyAlert = count($allergyHits) > 0;
        $confirmed = filter_var($data['confirm_allergy'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($allergyAlert && ! $confirmed) {
            $summary = collect($allergyHits)
                ->map(fn ($allergy, $medicineName) => $medicineName.' ('.$allergy.')')
                ->implode(', ');
            $this->fail(
                'confirm_allergy',
                'allergy_confirmation required: prescribed medicine matches the patient\'s known allergy - '.$summary.'. Set confirm_allergy to true to proceed.'
            );
        }

        $allergyNotes = $data['allergy_check_notes'] ?? null;
        if ($allergyAlert) {
            $summary = collect($allergyHits)
                ->map(fn ($allergy, $medicineName) => $medicineName.' ('.$allergy.')')
                ->implode(', ');
            $allergyNotes = trim(($allergyNotes ? $allergyNotes."\n" : '').'Allergy alert confirmed by prescriber: '.$summary);
        }

        $prescription = HealthPrescription::create([
            'tenant_id' => $tenantId,
            'visit_id' => $visit->id,
            'prescription_code' => $this->nextNumber(HealthPrescription::class, $tenantId, 'prescription_code', 'RX-'),
            'patient_type' => $visit->patient_type,
            'patient_id' => $visit->patient_id,
            'patient_name' => $visit->patient_name,
            'allergy_alert' => $allergyAlert,
            'allergy_check_notes' => $allergyNotes,
            'status' => 'active',
            'prescribed_by' => $actor->id,
            'notes' => $data['notes'] ?? null,
        ]);

        foreach ($resolvedItems as $resolved) {
            HealthPrescriptionItem::create($resolved + [
                'tenant_id' => $tenantId,
                'prescription_id' => $prescription->id,
            ]);
        }

        return $this->prescriptionPayload($prescription->fresh(), true);
    }

    public function cancelPrescription(string $tenantId, string $id, array $data, User $actor): array
    {
        $prescription = $this->findHealthPrescription($tenantId, $id);
        if ($prescription->status === 'cancelled') {
            $this->fail('status', 'Prescription is already cancelled.');
        }
        if ($prescription->status === 'dispensed') {
            $this->fail('status', 'Fully dispensed prescriptions cannot be cancelled.');
        }
        $prescription->status = 'cancelled';
        $reason = trim((string) ($data['reason'] ?? ($data['notes'] ?? '')));
        if ($reason !== '') {
            $prescription->notes = trim(((string) $prescription->notes !== '' ? $prescription->notes."\n" : '').'Cancelled: '.$reason);
        }
        $prescription->save();

        return $this->prescriptionPayload($prescription->fresh(), true);
    }

    // ===== Dispensing =====

    public function dispensingPayload(HealthDispensing $dispensing, bool $detail = false): array
    {
        $dispensing->loadMissing(['medicine', 'batch', 'dispenser', 'verifier', 'visit', 'prescription']);
        $data = $dispensing->toArray();
        $data['prescription_type_label'] = HealthDispensing::PRESCRIPTION_TYPES[$dispensing->prescription_type] ?? $dispensing->prescription_type;
        $data['patient_type_label'] = HealthVisit::PATIENT_TYPES[$dispensing->patient_type] ?? $dispensing->patient_type;
        $data['medicine_strength'] = $dispensing->medicine?->strength;
        $data['medicine_unit'] = $dispensing->medicine?->unit;
        $data['medicine_category'] = $dispensing->medicine?->category;
        $data['visit_code'] = $dispensing->visit?->visit_code;
        $data['prescription_code'] = $dispensing->prescription?->prescription_code;
        $data['dispensed_by_name'] = $this->healthDisplayName($dispensing->dispenser);
        $data['verified_by_name'] = $this->healthDisplayName($dispensing->verifier);
        $data['is_controlled'] = (bool) $dispensing->is_controlled;
        $data['is_verified'] = $dispensing->verified_by !== null;
        $data['is_expired_batch'] = $dispensing->expiry_date !== null
            && $dispensing->expiry_date->format('Y-m-d') < now()->toDateString();

        if ($detail) {
            $log = HealthControlledMedicineLog::where('tenant_id', $dispensing->tenant_id)
                ->where('dispensing_id', $dispensing->id)
                ->first();
            $data['controlled_log'] = $log ? $this->controlledLogPayload($log) : null;
        }

        return $data;
    }

    public function listDispensings(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthDispensing::where('tenant_id', $tenantId)
            ->with(['medicine', 'batch', 'dispenser', 'verifier', 'visit', 'prescription']);
        foreach (['visit_id', 'prescription_id', 'prescription_item_id', 'medicine_id', 'patient_type', 'patient_id', 'prescription_type'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (array_key_exists('is_controlled', $filters) && $filters['is_controlled'] !== null && $filters['is_controlled'] !== '') {
            $query->where('is_controlled', filter_var($filters['is_controlled'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['date_from'])) {
            $query->where('dispensed_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('dispensed_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('dispensing_code', 'ilike', '%'.$search.'%')
                    ->orWhere('patient_name', 'ilike', '%'.$search.'%')
                    ->orWhere('medicine_name', 'ilike', '%'.$search.'%')
                    ->orWhere('batch_number', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('dispensed_at')->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthDispensing $dispensing) => $this->dispensingPayload($dispensing));

        return $paginator;
    }

    public function showDispensing(string $tenantId, string $id): array
    {
        return $this->dispensingPayload($this->findHealthDispensing($tenantId, $id), true);
    }

    protected function isSeriousDispensing(HealthMedicine $medicine, ?HealthPrescription $prescription, bool $isControlled): bool
    {
        return $isControlled
            || (bool) $medicine->prescription_required
            || in_array($medicine->category, self::SERIOUS_CATEGORIES, true)
            || ($prescription !== null);
    }

    public function createDispensing(string $tenantId, array $data, User $actor): array
    {
        return DB::transaction(function () use ($tenantId, $data, $actor) {
            $prescription = null;
            $item = null;
            $visit = null;

            if (! empty($data['prescription_item_id'])) {
                $item = HealthPrescriptionItem::where('tenant_id', $tenantId)->find($data['prescription_item_id']);
                if (! $item) {
                    abort(404);
                }
                $prescription = HealthPrescription::where('tenant_id', $tenantId)->with('visit')->find($item->prescription_id);
                if (! $prescription) {
                    abort(404);
                }
            } elseif (! empty($data['prescription_id'])) {
                $prescription = HealthPrescription::where('tenant_id', $tenantId)->with(['visit', 'items'])->find($data['prescription_id']);
                if (! $prescription) {
                    abort(404);
                }
                if ($prescription->items->count() !== 1) {
                    $this->fail('prescription_item_id', 'Prescription item is required when a prescription has multiple items.');
                }
                $item = $prescription->items->first();
            }

            if ($prescription) {
                if ($prescription->status === 'cancelled') {
                    $this->fail('prescription_id', 'Cancelled prescriptions cannot be dispensed.');
                }
                if ($prescription->status === 'dispensed') {
                    $this->fail('prescription_id', 'This prescription has already been fully dispensed.');
                }
                $visit = $prescription->visit ?: $this->findHealthVisit($tenantId, $prescription->visit_id);
            }

            if (! $visit && ! empty($data['visit_id'])) {
                $visit = $this->findHealthVisit($tenantId, $data['visit_id']);
            }

            // Resolve patient details
            if ($visit) {
                $patientType = $visit->patient_type;
                $patientId = $visit->patient_id;
                $patientName = $visit->patient_name;
            } elseif ($prescription) {
                $patientType = $prescription->patient_type;
                $patientId = $prescription->patient_id;
                $patientName = $prescription->patient_name;
            } else {
                $patientType = $data['patient_type'] ?? 'visitor';
                $this->assertPatientType($patientType);
                $identifier = $data['patient_id'] ?? ($data['patient_code'] ?? null);
                if ($identifier) {
                    $snapshot = $this->patientSnapshot($tenantId, $patientType, $identifier);
                    $patientId = $snapshot['patient_id'];
                    $patientName = $snapshot['patient_name'];
                } elseif (! empty($data['patient_name'])) {
                    $patientId = null;
                    $patientName = $data['patient_name'];
                } else {
                    $this->fail('patient_id', 'Patient or visit is required for dispensing.');
                }
            }

            // Resolve medicine
            $medicineId = $item?->medicine_id ?: ($data['medicine_id'] ?? null);
            if (! $medicineId) {
                $this->fail('medicine_id', 'Medicine is required to dispense from inventory.');
            }
            if ($item && ! $item->medicine_id && ! empty($data['medicine_id']) && $item->medicine_name) {
                $medicine = $this->findHealthMedicine($tenantId, $medicineId);
            } else {
                $medicine = $this->findHealthMedicine($tenantId, $medicineId);
            }
            if (! $medicine->is_active) {
                $this->fail('medicine_id', 'Selected medicine is inactive.');
            }

            $prescriptionType = $prescription ? 'prescription' : 'otc';
            $needsPrescription = (bool) $medicine->prescription_required
                || in_array($medicine->category, ['antibiotic', 'prescription', 'emergency'], true);
            if (! $prescription && $needsPrescription) {
                $this->fail('medicine_id', 'This medicine requires a valid prescription to dispense.');
            }

            $requestedQty = isset($data['quantity_dispensed']) && $data['quantity_dispensed'] !== ''
                ? (float) $data['quantity_dispensed']
                : null;

            if ($item) {
                $alreadyDispensed = (float) HealthDispensing::where('tenant_id', $tenantId)
                    ->where('prescription_item_id', $item->id)
                    ->sum('quantity_dispensed');
                $prescribed = $item->quantity !== null ? (float) $item->quantity : null;
                if ($prescribed !== null) {
                    $remaining = round($prescribed - $alreadyDispensed, 2);
                    if ($remaining <= 0) {
                        $this->fail('prescription_item_id', 'This prescription item has already been fully dispensed.');
                    }
                    if ($requestedQty === null) {
                        $requestedQty = $remaining;
                    }
                    if ($requestedQty > $remaining) {
                        $this->fail('quantity_dispensed', 'Requested quantity exceeds the remaining prescribed quantity ('.$remaining.').');
                    }
                } else {
                    $requestedQty = $requestedQty ?? 1;
                    if ($alreadyDispensed > 0) {
                        $this->fail('prescription_item_id', 'This prescription item has already been dispensed.');
                    }
                }
            }

            if ($requestedQty === null || $requestedQty <= 0) {
                $this->fail('quantity_dispensed', 'Quantity to dispense must be greater than zero.');
            }

            $isControlled = (bool) $medicine->is_controlled || (bool) ($item?->is_controlled ?? false);
            $verifier = null;
            if ($isControlled) {
                if (empty($data['verified_by'])) {
                    $this->fail('verified_by', 'Double verification is required for controlled medicines. Provide verified_by.');
                }
                $verifier = $this->findTenantUser($tenantId, $data['verified_by'], 'verified_by', true);
                if ($verifier->id === $actor->id) {
                    $this->fail('verified_by', 'Controlled medicine dispensing must be verified by a different staff member.');
                }
            } elseif (! empty($data['verified_by'])) {
                $verifier = $this->findTenantUser($tenantId, $data['verified_by'], 'verified_by');
            }

            // FEFO batch selection
            $today = now()->toDateString();
            $allocations = [];
            if (! empty($data['batch_id'])) {
                $batch = $this->findHealthBatch($tenantId, $data['batch_id']);
                if ($batch->medicine_id !== $medicine->id) {
                    $this->fail('batch_id', 'Selected batch does not belong to this medicine.');
                }
                if ($batch->expiry_date !== null && $batch->expiry_date->format('Y-m-d') < $today) {
                    $this->fail('batch_id', 'Cannot dispense expired medicine batch.');
                }
                if ($batch->quality_check === 'issue') {
                    $this->fail('batch_id', 'Selected batch failed quality check and cannot be dispensed.');
                }
                $available = (float) $batch->current_quantity;
                if ($available < $requestedQty) {
                    $this->fail('quantity_dispensed', 'Insufficient stock in the selected batch. Requested '.$requestedQty.', available '.$available.'.');
                }
                $allocations[] = ['batch' => $batch, 'quantity' => round($requestedQty, 2)];
            } else {
                $batchQuery = HealthMedicineBatch::where('tenant_id', $tenantId)
                    ->where('medicine_id', $medicine->id)
                    ->where('current_quantity', '>', 0)
                    ->whereDate('expiry_date', '>=', $today)
                    ->where(function ($where) {
                        $where->where('quality_check', 'ok')->orWhereNull('quality_check');
                    });
                if ($this->inventoryRotationMethod($tenantId) === 'fifo') {
                    $batchQuery->orderByRaw('purchase_date IS NULL')->orderBy('purchase_date')->orderBy('created_at');
                } else {
                    $batchQuery->orderByDesc('priority_dispense')->orderBy('expiry_date')->orderBy('created_at');
                }
                $batches = $batchQuery->get();
                $availableTotal = (float) $batches->sum(fn (HealthMedicineBatch $batch) => (float) $batch->current_quantity);
                if ($batches->isEmpty() || $availableTotal < $requestedQty) {
                    $this->fail(
                        'quantity_dispensed',
                        'Insufficient stock for '.$medicine->name.'. Requested '.$requestedQty.', available '.$availableTotal.'. Dispensing blocked.'
                    );
                }
                $remaining = $requestedQty;
                foreach ($batches as $batch) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $take = min($remaining, (float) $batch->current_quantity);
                    if ($take <= 0) {
                        continue;
                    }
                    $allocations[] = ['batch' => $batch, 'quantity' => round($take, 2)];
                    $remaining = round($remaining - $take, 2);
                }
                if ($remaining > 0) {
                    $this->fail('quantity_dispensed', 'Insufficient stock across FEFO batches to fulfill the requested quantity.');
                }
            }

            $prescribedByName = $prescription
                ? $this->healthDisplayName($prescription->prescriber()->first())
                : null;
            if ($prescription && $prescription->prescriber) {
                $prescribedByName = $this->healthDisplayName($prescription->prescriber);
            }

            if (! empty($data['dosage_instructions'])) {
                $dosageInstructions = $data['dosage_instructions'];
            } elseif ($item) {
                $parts = array_filter([
                    $item->dosage,
                    $item->frequency,
                    $item->duration,
                    $item->special_instructions,
                ]);
                $dosageInstructions = implode(' | ', $parts) ?: null;
            } else {
                $dosageInstructions = null;
            }

            $now = now();
            $patched = [];
            $controlledLogs = [];
            $firstDispensing = null;
            $batchNumbers = [];
            $firstExpiry = null;

            foreach ($allocations as $allocation) {
                /** @var HealthMedicineBatch $batch */
                $batch = $allocation['batch'];
                $qty = $allocation['quantity'];
                $batch->current_quantity = round((float) $batch->current_quantity - $qty, 2);
                $batch->save();

                $dispensing = HealthDispensing::create([
                    'tenant_id' => $tenantId,
                    'dispensing_code' => $this->nextNumber(HealthDispensing::class, $tenantId, 'dispensing_code', 'DSP-'),
                    'prescription_id' => $prescription?->id,
                    'prescription_item_id' => $item?->id,
                    'visit_id' => $visit?->id,
                    'patient_type' => $patientType,
                    'patient_id' => $patientId,
                    'patient_name' => $patientName,
                    'medicine_id' => $medicine->id,
                    'medicine_name' => $item?->medicine_name ?: $medicine->name,
                    'batch_id' => $batch->id,
                    'batch_number' => $batch->batch_number,
                    'expiry_date' => $batch->expiry_date?->format('Y-m-d'),
                    'quantity_dispensed' => $qty,
                    'dosage_instructions' => $dosageInstructions,
                    'prescription_type' => $prescriptionType,
                    'is_controlled' => $isControlled,
                    'dispensed_by' => $actor->id,
                    'prescribed_by_name' => $prescribedByName,
                    'patient_acknowledgement' => (bool) ($data['patient_acknowledgement'] ?? false),
                    'dispensed_at' => $now,
                    'notes' => $data['notes'] ?? null,
                    'verified_by' => $verifier?->id,
                    'verified_at' => $isControlled ? $now : null,
                    'witness_name' => $data['witness_name'] ?? ($verifier ? $this->healthDisplayName($verifier) : null),
                    'created_by' => $actor->id,
                ]);

                $this->logStockMovement(
                    $tenantId,
                    $medicine,
                    $batch->fresh(),
                    'dispensing',
                    0,
                    $qty,
                    $batch->unit_price !== null ? (float) $batch->unit_price : null,
                    'dispensing',
                    $dispensing->id,
                    $dispensing->dispensing_code,
                    $actor->id,
                    'Dispensed to '.$patientName,
                    $now->toDateString()
                );

                if ($isControlled) {
                    $controlledLogs[] = HealthControlledMedicineLog::create([
                        'tenant_id' => $tenantId,
                        'dispensing_id' => $dispensing->id,
                        'medicine_id' => $medicine->id,
                        'batch_id' => $batch->id,
                        'patient_type' => $patientType,
                        'patient_id' => $patientId,
                        'patient_name' => $patientName,
                        'quantity' => $qty,
                        'batch_number' => $batch->batch_number,
                        'expiry_date' => $batch->expiry_date?->format('Y-m-d'),
                        'dispensed_by' => $actor->id,
                        'verified_by' => $verifier?->id,
                        'witness_name' => $data['witness_name'] ?? ($verifier ? $this->healthDisplayName($verifier) : null),
                        'indication' => $data['indication'] ?? ($prescription?->visit?->chief_complaint) ?? $dosageInstructions,
                        'notes' => $data['notes'] ?? null,
                        'logged_at' => $now,
                    ]);
                }

                $patched[] = $dispensing;
                $firstDispensing ??= $dispensing;
                $batchNumbers[] = $batch->batch_number;
                if ($firstExpiry === null) {
                    $firstExpiry = $batch->expiry_date?->format('d M Y');
                }
            }

            $highConsumptionAlert = $this->notifyHighConsumption($tenantId, $medicine, $requestedQty);

            // Update prescription status based on dispensed totals
            $prescriptionStatus = null;
            if ($prescription) {
                $freshPrescription = HealthPrescription::where('tenant_id', $tenantId)->find($prescription->id);
                $items = HealthPrescriptionItem::where('tenant_id', $tenantId)
                    ->where('prescription_id', $prescription->id)
                    ->get();
                $allDone = true;
                $anyDone = false;
                foreach ($items as $rxItem) {
                    $dispensedTotal = (float) HealthDispensing::where('tenant_id', $tenantId)
                        ->where('prescription_item_id', $rxItem->id)
                        ->sum('quantity_dispensed');
                    if ($dispensedTotal > 0) {
                        $anyDone = true;
                    }
                    $itemDone = $rxItem->quantity !== null
                        ? $dispensedTotal >= (float) $rxItem->quantity
                        : $dispensedTotal > 0;
                    if (! $itemDone) {
                        $allDone = false;
                    }
                }
                if ($freshPrescription) {
                    $freshPrescription->status = $allDone ? 'dispensed' : ($anyDone ? 'partially_dispensed' : 'active');
                    $freshPrescription->save();
                    $prescriptionStatus = $freshPrescription->status;
                }
            }

            // Parent notification for serious medicine
            $notification = null;
            if ($patientType === 'student' && $patientId && $this->isSeriousDispensing($medicine, $prescription, $isControlled)) {
                $variables = [
                    'student_name' => $patientName,
                    'patient_name' => $patientName,
                    'medicine_name' => $medicine->name,
                    'medicine_strength' => $medicine->strength ?? '',
                    'dosage_instructions' => $dosageInstructions ?? '',
                    'quantity' => $requestedQty,
                    'batch_number' => implode(', ', array_unique($batchNumbers)),
                    'expiry_date' => (string) ($firstExpiry ?? ''),
                    'dispensed_by' => $this->healthDisplayName($actor) ?? '',
                    'prescribed_by' => (string) ($prescribedByName ?? ''),
                    'prescription_type' => HealthDispensing::PRESCRIPTION_TYPES[$prescriptionType] ?? $prescriptionType,
                    'is_controlled' => $isControlled ? 'yes' : 'no',
                    'visit_code' => $visit?->visit_code ?? '',
                    'school_name' => $this->healthSchoolName($tenantId),
                    'time' => $now->format('h:i A'),
                    'date' => $now->format('d M Y'),
                    'message' => 'Medicine dispensed to your child '.$patientName.': '.$medicine->name
                        .($medicine->strength ? ' '.$medicine->strength : '').' x '.$requestedQty
                        .($dosageInstructions ? ' ('.$dosageInstructions.')' : '').'.',
                ];
                $notification = $this->notifyStudentFamilyById(
                    $tenantId,
                    'student',
                    $patientId,
                    'health.medicine.dispensed_parent',
                    $variables,
                    ['sms']
                );
            }

            $payloads = collect($patched)
                ->map(fn (HealthDispensing $dispensing) => $this->dispensingPayload($dispensing->fresh()))
                ->values()
                ->all();

            return [
                'dispensing' => $payloads[0] ?? null,
                'dispensings' => $payloads,
                'allocations' => count($payloads),
                'total_quantity_dispensed' => round($requestedQty, 2),
                'is_controlled' => $isControlled,
                'prescription_status' => $prescriptionStatus,
                'notification' => $notification,
                'high_consumption_alert' => $highConsumptionAlert,
                'medicine_remaining_stock' => $this->batchStockMetrics($medicine->fresh(['batches']))['current_stock'],
            ];
        });
    }

    // ===== Controlled Medicine Logs =====

    public function controlledLogPayload(HealthControlledMedicineLog $log): array
    {
        $log->loadMissing(['medicine', 'batch', 'dispenser', 'verifier', 'dispensing']);
        $data = $log->toArray();
        $data['medicine_name'] = $log->medicine?->name;
        $data['medicine_code'] = $log->medicine?->medicine_code;
        $data['medicine_strength'] = $log->medicine?->strength;
        $data['patient_type_label'] = HealthVisit::PATIENT_TYPES[$log->patient_type] ?? $log->patient_type;
        $data['dispensed_by_name'] = $this->healthDisplayName($log->dispenser);
        $data['verified_by_name'] = $this->healthDisplayName($log->verifier);
        $data['dispensing_code'] = $log->dispensing?->dispensing_code;
        $data['is_verified'] = $log->verified_by !== null;

        return $data;
    }

    public function listControlledLogs(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthControlledMedicineLog::where('tenant_id', $tenantId)
            ->with(['medicine', 'batch', 'dispenser', 'verifier', 'dispensing']);
        if (! empty($filters['medicine_id'])) {
            $query->where('medicine_id', $filters['medicine_id']);
        }
        if (! empty($filters['patient_type'])) {
            $query->where('patient_type', $filters['patient_type']);
        }
        if (! empty($filters['patient_id'])) {
            $query->where('patient_id', $filters['patient_id']);
        }
        if (! empty($filters['dispensed_by'])) {
            $query->where('dispensed_by', $filters['dispensed_by']);
        }
        if (! empty($filters['date_from'])) {
            $query->where('logged_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('logged_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        if (! empty($filters['month'])) {
            $month = (string) $filters['month'];
            if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
                $this->fail('month', 'Month must be in YYYY-MM format.');
            }
            $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
            $query->whereBetween('logged_at', [$start, $start->copy()->endOfMonth()]);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('patient_name', 'ilike', '%'.$search.'%')
                    ->orWhere('batch_number', 'ilike', '%'.$search.'%')
                    ->orWhereHas('medicine', fn ($medicineQuery) => $medicineQuery->where('name', 'ilike', '%'.$search.'%'));
            });
        }
        $paginator = $query->orderByDesc('logged_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthControlledMedicineLog $log) => $this->controlledLogPayload($log));

        return $paginator;
    }

    public function controlledMonthlyReport(string $tenantId, array $filters = []): array
    {
        $month = (string) ($filters['month'] ?? now()->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $this->fail('month', 'Month must be in YYYY-MM format.');
        }
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $logs = HealthControlledMedicineLog::where('tenant_id', $tenantId)
            ->whereBetween('logged_at', [$start, $end])
            ->with(['medicine', 'batch', 'dispenser', 'verifier', 'dispensing'])
            ->orderBy('logged_at')
            ->get();

        $byMedicine = $logs->groupBy(fn (HealthControlledMedicineLog $log) => $log->medicine_id ?: $log->medicine?->name)
            ->map(function ($group) {
                $first = $group->first();

                return [
                    'medicine_id' => $first->medicine_id,
                    'medicine_name' => $first->medicine?->name,
                    'quantity' => round((float) $group->sum('quantity'), 2),
                    'transactions' => $group->count(),
                ];
            })
            ->values()
            ->all();

        $byPatientType = $logs->groupBy('patient_type')
            ->map(fn ($group, $type) => [
                'patient_type' => $type,
                'label' => HealthVisit::PATIENT_TYPES[$type] ?? $type,
                'quantity' => round((float) $group->sum('quantity'), 2),
                'transactions' => $group->count(),
            ])
            ->values()
            ->all();

        return [
            'month' => $month,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_transactions' => $logs->count(),
                'total_quantity' => round((float) $logs->sum('quantity'), 2),
                'medicines_count' => count($byMedicine),
                'verified_transactions' => $logs->whereNotNull('verified_by')->count(),
            ],
            'by_medicine' => $byMedicine,
            'by_patient_type' => $byPatientType,
            'logs' => $logs->map(fn (HealthControlledMedicineLog $log) => $this->controlledLogPayload($log))->values()->all(),
        ];
    }

    // ===== Inventory Ledger Helpers (Doc 17 Phase 3 additive) =====

    protected function inventoryRotationMethod(string $tenantId): string
    {
        $method = (string) (HealthInventorySetting::where('tenant_id', $tenantId)->value('rotation_method') ?: 'fefo');

        return in_array($method, ['fefo', 'fifo'], true) ? $method : 'fefo';
    }

    protected function logStockMovement(
        string $tenantId,
        HealthMedicine $medicine,
        ?HealthMedicineBatch $batch,
        string $type,
        float $quantityIn,
        float $quantityOut,
        ?float $unitCost,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?string $referenceCode = null,
        ?string $createdBy = null,
        ?string $notes = null,
        $movementDate = null
    ): HealthStockMovement {
        $balance = (float) HealthMedicineBatch::where('tenant_id', $tenantId)
            ->where('medicine_id', $medicine->id)
            ->sum('current_quantity');

        $movement = HealthStockMovement::create([
            'tenant_id' => $tenantId,
            'medicine_id' => $medicine->id,
            'batch_id' => $batch?->id,
            'movement_type' => $type,
            'quantity_in' => round($quantityIn, 2),
            'quantity_out' => round($quantityOut, 2),
            'balance_after' => round($balance, 2),
            'unit_cost' => $unitCost,
            'total_cost' => $unitCost !== null ? round(($quantityIn > 0 ? $quantityIn : $quantityOut) * $unitCost, 2) : null,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reference_code' => $referenceCode,
            'movement_date' => $movementDate !== null ? Carbon::parse($movementDate)->toDateString() : now()->toDateString(),
            'notes' => $notes,
            'created_by' => $createdBy,
        ]);

        if ($type === 'purchase') {
            $medicine->forceFill(['last_stocked_at' => now()])->saveQuietly();
        } elseif ($type === 'dispensing') {
            $medicine->forceFill(['last_dispensed_at' => now()])->saveQuietly();
        }

        return $movement;
    }

    protected function notifyHighConsumption(string $tenantId, HealthMedicine $medicine, float $justDispensed): ?array
    {
        $setting = HealthInventorySetting::where('tenant_id', $tenantId)->first();
        $multiplier = (float) ($setting?->high_consumption_multiplier ?? 2);
        if ($multiplier <= 0) {
            $multiplier = 2.0;
        }
        $weekStart = now()->subDays(7)->startOfDay();
        $weekQty = (float) HealthDispensing::where('tenant_id', $tenantId)
            ->where('medicine_id', $medicine->id)
            ->where('dispensed_at', '>=', $weekStart)
            ->sum('quantity_dispensed');
        $previousWeekQty = max(0, $weekQty - $justDispensed);
        $historyQty = (float) HealthDispensing::where('tenant_id', $tenantId)
            ->where('medicine_id', $medicine->id)
            ->where('dispensed_at', '>=', now()->subDays(37)->startOfDay())
            ->where('dispensed_at', '<', $weekStart)
            ->sum('quantity_dispensed');
        if ($historyQty <= 0) {
            return null;
        }
        $avgWeekly = ($historyQty / 30) * 7;
        $threshold = $avgWeekly * $multiplier;
        if ($weekQty <= $threshold || $previousWeekQty > $threshold) {
            return null;
        }

        $roles = ['school_admin', 'principal', 'medical_officer', 'school_nurse', 'nurse'];
        $userIdList = $this->usersForRoles($tenantId, $roles);
        $variables = [
            'medicine_name' => $medicine->name,
            'medicine_code' => $medicine->medicine_code,
            'unit' => $medicine->unit ?? 'pcs',
            'week_quantity' => (string) round($weekQty, 2),
            'average_weekly_quantity' => (string) round($avgWeekly, 2),
            'threshold_quantity' => (string) round($threshold, 2),
            'multiplier' => (string) $multiplier,
            'message' => 'High consumption alert: '.$medicine->name.' dispensed '.round($weekQty, 2).' '.($medicine->unit ?? 'pcs').' in the last 7 days, which is above '.$multiplier.'x the average weekly consumption of '.round($avgWeekly, 2).'.',
            'school_name' => $this->healthSchoolName($tenantId),
            'date' => now()->format('d M Y'),
            'time' => now()->format('h:i A'),
            'subject' => 'High Consumption Alert: '.$medicine->name,
        ];

        return $this->notifyHealthUsers($tenantId, 'health.inventory.high_consumption', $variables, $userIdList);
    }
}
