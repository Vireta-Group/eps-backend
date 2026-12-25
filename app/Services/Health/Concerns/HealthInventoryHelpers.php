<?php

namespace App\Services\Health\Concerns;

use App\Models\HealthDisposal;
use App\Models\HealthInventorySetting;
use App\Models\HealthLowStockAlert;
use App\Models\HealthMedicine;
use App\Models\HealthMedicineBatch;
use App\Models\HealthMedicineSupplier;
use App\Models\HealthPurchaseRequest;
use App\Models\HealthStockEntry;
use App\Models\HealthStockMovement;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;

trait HealthInventoryHelpers
{
    use HealthProfileHelpers;

    public function inventorySettings(string $tenantId): HealthInventorySetting
    {
        $setting = HealthInventorySetting::where('tenant_id', $tenantId)->first();
        if (! $setting) {
            $setting = HealthInventorySetting::create([
                'tenant_id' => $tenantId,
                'expiry_alert_days' => HealthInventorySetting::DEFAULT_EXPIRY_ALERT_DAYS,
                'notify_roles' => ['school_admin', 'principal', 'school_nurse', 'medical_officer'],
            ]);
        }

        return $setting;
    }

    public function inventorySettingsPayload(HealthInventorySetting $setting): array
    {
        $data = $setting->toArray();
        $data['rotation_method_label'] = HealthInventorySetting::ROTATION_METHODS[$setting->rotation_method] ?? $setting->rotation_method;
        $data['expiry_alert_days'] = $setting->expiry_alert_days ?: HealthInventorySetting::DEFAULT_EXPIRY_ALERT_DAYS;

        return $data;
    }

    protected function inventoryExpiryAlertDays(?HealthInventorySetting $setting = null): array
    {
        $days = $setting?->expiry_alert_days;
        if (! is_array($days) || ! $days) {
            $days = HealthInventorySetting::DEFAULT_EXPIRY_ALERT_DAYS;
        }

        return [
            'first_warning' => (int) ($days['first_warning'] ?? 90),
            'second_warning' => (int) ($days['second_warning'] ?? 60),
            'critical' => (int) ($days['critical'] ?? 30),
            'urgent' => (int) ($days['urgent'] ?? 15),
        ];
    }

    /**
     * Low stock alert level based on remaining stock vs minimum level:
     * red <= red_percent of min, orange <= min, yellow <= min + yellow buffer percent.
     */
    protected function inventoryLowStockLevel(float $availableStock, float $minStock, ?HealthInventorySetting $setting = null): ?string
    {
        if ($availableStock <= 0) {
            return 'red';
        }
        if ($minStock <= 0) {
            return null;
        }
        $redPercent = (float) ($setting?->low_stock_red_percent ?? 50);
        $yellowBuffer = (float) ($setting?->low_stock_yellow_percent ?? 30);
        $percentOfMin = ($availableStock / $minStock) * 100;
        if ($percentOfMin <= $redPercent) {
            return 'red';
        }
        if ($percentOfMin <= 100) {
            return 'orange';
        }
        if ($percentOfMin <= 100 + $yellowBuffer) {
            return 'yellow';
        }

        return null;
    }

    protected function inventoryStockMetrics(HealthMedicine $medicine, ?HealthInventorySetting $setting = null): array
    {
        $setting = $setting ?: $this->inventorySettings($medicine->tenant_id);
        $batches = $medicine->relationLoaded('batches') ? $medicine->batches : $medicine->batches()->get();
        $today = now()->toDateString();
        $currentStock = 0.0;
        $expiredStock = 0.0;
        $nearExpiryStock = 0.0;
        $nearestExpiry = null;
        $stockValue = 0.0;

        foreach ($batches as $batch) {
            $qty = (float) $batch->current_quantity;
            if ($qty <= 0) {
                continue;
            }
            $currentStock += $qty;
            $stockValue += $qty * (float) ($batch->unit_price ?? 0);
            $expiry = $batch->expiry_date?->format('Y-m-d');
            if ($expiry !== null && $expiry < $today) {
                $expiredStock += $qty;
            } else {
                if ($expiry !== null && ($nearestExpiry === null || $expiry < $nearestExpiry)) {
                    $nearestExpiry = $expiry;
                }
                if ($expiry !== null && $expiry <= now()->addDays(90)->toDateString()) {
                    $nearExpiryStock += $qty;
                }
            }
        }

        $availableStock = max(0, $currentStock - $expiredStock);
        $minStock = (float) ($medicine->min_stock_level ?? 0);
        $alertLevel = $this->inventoryLowStockLevel($availableStock, $minStock, $setting);
        if ($availableStock <= 0 && $expiredStock > 0) {
            $status = 'expired';
        } elseif ($availableStock <= 0) {
            $status = 'out_of_stock';
        } elseif ($alertLevel === 'red') {
            $status = 'critical';
        } elseif ($alertLevel === 'orange' || $alertLevel === 'yellow') {
            $status = 'low';
        } else {
            $status = 'ok';
        }

        $nearestState = $nearestExpiry !== null
            ? $this->inventoryExpiryState($nearestExpiry, $availableStock, $this->inventoryExpiryAlertDays($setting))
            : null;

        return [
            'current_stock' => round($currentStock, 2),
            'available_stock' => round($availableStock, 2),
            'expired_stock' => round($expiredStock, 2),
            'near_expiry_stock' => round($nearExpiryStock, 2),
            'stock_value' => round($stockValue, 2),
            'nearest_expiry' => $nearestExpiry,
            'nearest_expiry_status' => $nearestState['status'] ?? null,
            'nearest_expiry_label' => $nearestState['label'] ?? null,
            'stock_status' => $status,
            'stock_status_label' => [
                'ok' => 'OK',
                'low' => 'Low',
                'critical' => 'Critical',
                'expired' => 'Expired',
                'out_of_stock' => 'Out of Stock',
            ][$status] ?? $status,
            'low_stock_alert_level' => $alertLevel,
            'low_stock_alert_label' => $alertLevel !== null ? (HealthLowStockAlert::ALERT_LEVELS[$alertLevel] ?? $alertLevel) : null,
            'is_low_stock' => in_array($status, ['low', 'critical', 'out_of_stock'], true),
            'is_expired' => $status === 'expired',
        ];
    }

    protected function inventoryExpiryState($expiryDate, ?float $quantity = null, ?array $alertDays = null): array
    {
        $alertDays = $alertDays ?: HealthInventorySetting::DEFAULT_EXPIRY_ALERT_DAYS;
        if ($expiryDate === null || $expiryDate === '') {
            return [
                'status' => 'unknown',
                'label' => 'Unknown',
                'days_until_expiry' => null,
                'alert_level' => null,
                'is_expired' => false,
            ];
        }
        $expiry = $expiryDate instanceof Carbon ? $expiryDate->copy()->startOfDay() : Carbon::parse($expiryDate)->startOfDay();
        $days = (int) Carbon::today()->diffInDays($expiry, false);
        $hasStock = $quantity === null || $quantity > 0;

        if ($days < 0) {
            $status = 'expired';
            $level = 'expired';
            $label = 'Expired';
        } elseif (! $hasStock) {
            $status = 'depleted';
            $level = null;
            $label = 'Depleted';
        } elseif ($days <= (int) ($alertDays['urgent'] ?? 15)) {
            $status = 'urgent';
            $level = 'urgent';
            $label = 'Urgent Action Required';
        } elseif ($days <= (int) ($alertDays['critical'] ?? 30)) {
            $status = 'critical';
            $level = 'critical';
            $label = 'Critical Alert';
        } elseif ($days <= (int) ($alertDays['second_warning'] ?? 60)) {
            $status = 'second_warning';
            $level = 'second_warning';
            $label = 'Second Warning';
        } elseif ($days <= (int) ($alertDays['first_warning'] ?? 90)) {
            $status = 'first_warning';
            $level = 'first_warning';
            $label = 'First Warning';
        } else {
            $status = 'ok';
            $level = null;
            $label = 'OK';
        }

        return [
            'status' => $status,
            'label' => $label,
            'days_until_expiry' => $days,
            'alert_level' => $level,
            'is_expired' => $days < 0,
        ];
    }

    protected function inventoryLogMovement(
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

        if (in_array($type, ['purchase', 'opening'], true)) {
            $medicine->forceFill(['last_stocked_at' => now()])->saveQuietly();
        } elseif ($type === 'dispensing') {
            $medicine->forceFill(['last_dispensed_at' => now()])->saveQuietly();
        }

        return $movement;
    }

    protected function findHealthSupplier(string $tenantId, string $id): HealthMedicineSupplier
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $supplier = HealthMedicineSupplier::where('tenant_id', $tenantId)->find($id);
        if (! $supplier) {
            abort(404);
        }

        return $supplier;
    }

    protected function findHealthStockEntry(string $tenantId, string $id): HealthStockEntry
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $entry = HealthStockEntry::where('tenant_id', $tenantId)->find($id);
        if (! $entry) {
            abort(404);
        }

        return $entry;
    }

    protected function findHealthDisposal(string $tenantId, string $id): HealthDisposal
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $disposal = HealthDisposal::where('tenant_id', $tenantId)->find($id);
        if (! $disposal) {
            abort(404);
        }

        return $disposal;
    }

    protected function findHealthPurchaseRequest(string $tenantId, string $id): HealthPurchaseRequest
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $request = HealthPurchaseRequest::where('tenant_id', $tenantId)->find($id);
        if (! $request) {
            abort(404);
        }

        return $request;
    }

    protected function inventoryNotifyRoles(string $tenantId, string $eventKey, array $variables, array $roles): array
    {
        $userIds = $this->usersForRoles($tenantId, $roles);

        return $this->notifyHealthUsers($tenantId, $eventKey, $variables, $userIds);
    }
}
