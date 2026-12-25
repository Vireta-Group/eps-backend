<?php

namespace App\Services\Health;

use App\Models\HealthControlledMedicineLog;
use App\Models\HealthDispensing;
use App\Models\HealthMedicine;
use App\Models\HealthMedicineBatch;
use App\Models\HealthStockMovement;
use App\Models\HealthVisit;
use App\Services\Health\Concerns\HealthInventoryHelpers;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class HealthInventoryReportService
{
    use HealthInventoryHelpers;

    // ===== Monthly Stock Statement =====

    public function monthlyStatement(string $tenantId, array $filters = []): array
    {
        $month = (string) ($filters['month'] ?? now()->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $this->fail('month', 'Month must be in YYYY-MM format.');
        }
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $isCurrentOrFuture = $end->gte(now()->startOfDay());

        $medicines = HealthMedicine::where('tenant_id', $tenantId)
            ->with(['batches', 'preferredSupplier'])
            ->orderBy('name')
            ->get();
        $medicineIds = $medicines->pluck('id')->all();

        $movements = [];
        if ($medicineIds) {
            $allMovements = HealthStockMovement::where('tenant_id', $tenantId)
                ->whereIn('medicine_id', $medicineIds)
                ->whereDate('movement_date', '<=', $end->toDateString())
                ->orderBy('movement_date')
                ->orderBy('created_at')
                ->get();
            foreach ($allMovements as $movement) {
                $movements[$movement->medicine_id][] = $movement;
            }
        }

        $rows = [];
        $totals = [
            'opening_stock' => 0.0,
            'purchases' => 0.0,
            'dispensed' => 0.0,
            'expired_wasted' => 0.0,
            'other_adjustments' => 0.0,
            'closing_stock' => 0.0,
            'closing_value' => 0.0,
        ];

        foreach ($medicines as $medicine) {
            $list = $movements[$medicine->id] ?? [];
            $opening = 0.0;
            $purchases = 0.0;
            $otherIn = 0.0;
            $dispensed = 0.0;
            $wasted = 0.0;
            $otherOut = 0.0;
            $hasBefore = false;

            foreach ($list as $movement) {
                $date = $movement->movement_date?->format('Y-m-d');
                $in = (float) $movement->quantity_in;
                $out = (float) $movement->quantity_out;
                if ($date !== null && $date < $start->toDateString()) {
                    $opening += $in - $out;
                    $hasBefore = true;
                    continue;
                }
                if ($date !== null && $date > $end->toDateString()) {
                    continue;
                }
                $type = $movement->movement_type;
                if (in_array($type, ['purchase', 'opening'], true)) {
                    $purchases += $in;
                } elseif ($type === 'dispensing') {
                    $dispensed += $out;
                } elseif (in_array($type, ['disposal', 'write_off', 'return_to_supplier'], true)) {
                    $wasted += $out;
                } else {
                    $otherIn += $in;
                    $otherOut += $out;
                }
            }

            $currentBatchStock = round((float) $medicine->batches->sum(fn (HealthMedicineBatch $batch) => (float) $batch->current_quantity), 2);
            $closing = $opening + $purchases + $otherIn - $dispensed - $wasted - $otherOut;

            // Legacy batches created before Phase 3 ledger existed may have stock without movements.
            if (! $hasBefore && $purchases <= 0 && $otherIn <= 0 && $currentBatchStock > 0) {
                if ($isCurrentOrFuture) {
                    $closing = $currentBatchStock;
                    $opening = max(0, $closing - ($purchases + $otherIn - $dispensed - $wasted - $otherOut));
                } elseif ($closing <= 0) {
                    $opening = $currentBatchStock;
                    $closing = $currentBatchStock;
                }
            }
            $closing = round($closing, 2);
            $opening = round($opening, 2);

            $unitCost = $this->closingUnitCost($medicine);
            $closingValue = round(max(0, $closing) * $unitCost, 2);

            $rows[] = [
                'medicine_id' => $medicine->id,
                'medicine_code' => $medicine->medicine_code,
                'medicine_name' => $medicine->name,
                'category' => $medicine->category,
                'category_label' => HealthMedicine::CATEGORIES[$medicine->category] ?? $medicine->category,
                'unit' => $medicine->unit,
                'opening_stock' => max(0, $opening),
                'purchases' => round($purchases, 2),
                'dispensed' => round($dispensed, 2),
                'expired_wasted' => round($wasted, 2),
                'other_adjustments' => round($otherIn - $otherOut, 2),
                'closing_stock' => max(0, $closing),
                'unit_cost' => $unitCost,
                'closing_value' => $closingValue,
            ];

            $totals['opening_stock'] += max(0, $opening);
            $totals['purchases'] += $purchases;
            $totals['dispensed'] += $dispensed;
            $totals['expired_wasted'] += $wasted;
            $totals['other_adjustments'] += $otherIn - $otherOut;
            $totals['closing_stock'] += max(0, $closing);
            $totals['closing_value'] += $closingValue;
        }

        foreach ($totals as $key => $value) {
            $totals[$key] = round($value, 2);
        }

        return [
            'month' => $month,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => $totals,
            'rows' => $rows,
        ];
    }

    protected function closingUnitCost(HealthMedicine $medicine): float
    {
        $batches = $medicine->relationLoaded('batches') ? $medicine->batches : $medicine->batches()->get();
        $withPrice = $batches->filter(fn (HealthMedicineBatch $batch) => $batch->unit_price !== null && (float) $batch->current_quantity > 0);
        if ($withPrice->isNotEmpty()) {
            return round((float) $withPrice->first()->unit_price, 2);
        }
        $latest = $batches->filter(fn (HealthMedicineBatch $batch) => $batch->unit_price !== null)
            ->sortByDesc(fn (HealthMedicineBatch $batch) => $batch->purchase_date?->format('Y-m-d') ?? '')
            ->first();

        return $latest ? round((float) $latest->unit_price, 2) : 0.0;
    }

    public function exportMonthlyStatement(string $tenantId, array $filters = []): array
    {
        $statement = $this->monthlyStatement($tenantId, $filters);
        $headers = [
            'Code', 'Medicine', 'Category', 'Unit', 'Opening Stock', 'Purchases', 'Dispensed',
            'Expired / Wasted', 'Other Adjustments', 'Closing Stock', 'Closing Value',
        ];
        $rows = array_map(fn ($row) => [
            $row['medicine_code'],
            $row['medicine_name'],
            $row['category_label'],
            $row['unit'],
            $row['opening_stock'],
            $row['purchases'],
            $row['dispensed'],
            $row['expired_wasted'],
            $row['other_adjustments'],
            $row['closing_stock'],
            $row['closing_value'],
        ], $statement['rows']);

        return $statement + [
            'report_type' => 'monthly_stock_statement',
            'headers' => $headers,
            'export_rows' => $rows,
            'total' => count($rows),
            'csv' => $this->healthRowsToCsv($headers, $rows),
            'print_html' => $this->healthRowsToHtml('Monthly Stock Statement '.$statement['month'], $this->healthSchoolName($tenantId), $headers, $rows),
            'filename' => 'medicine-monthly-statement-'.$statement['month'],
        ];
    }

    // ===== ABC Analysis =====

    public function abcAnalysis(string $tenantId, array $filters = []): array
    {
        $end = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : now()->endOfDay();
        $start = ! empty($filters['date_from'])
            ? Carbon::parse($filters['date_from'])->startOfDay()
            : $end->copy()->subDays((int) ($filters['days'] ?? 365) - 1)->startOfDay();

        $medicines = HealthMedicine::where('tenant_id', $tenantId)->with('batches')->get()->keyBy('id');
        $dispensings = HealthDispensing::where('tenant_id', $tenantId)
            ->whereBetween('dispensed_at', [$start, $end])
            ->get(['medicine_id', 'quantity_dispensed']);

        $byMedicine = [];
        foreach ($dispensings as $dispensing) {
            $id = $dispensing->medicine_id ?: 'unknown';
            if (! isset($byMedicine[$id])) {
                $byMedicine[$id] = ['quantity' => 0.0, 'transactions' => 0];
            }
            $byMedicine[$id]['quantity'] += (float) $dispensing->quantity_dispensed;
            $byMedicine[$id]['transactions']++;
        }

        $items = [];
        $priceTotal = 0.0;
        foreach ($byMedicine as $medicineId => $agg) {
            $medicine = $medicines->get($medicineId);
            if (! $medicine) {
                continue;
            }
            $unitCost = $this->closingUnitCost($medicine);
            $value = round($agg['quantity'] * $unitCost, 2);
            $priceTotal += $value;
            $items[] = [
                'medicine_id' => $medicine->id,
                'medicine_code' => $medicine->medicine_code,
                'medicine_name' => $medicine->name,
                'category' => $medicine->category,
                'category_label' => HealthMedicine::CATEGORIES[$medicine->category] ?? $medicine->category,
                'unit' => $medicine->unit,
                'quantity_dispensed' => round($agg['quantity'], 2),
                'transactions' => $agg['transactions'],
                'unit_cost' => $unitCost,
                'consumption_value' => $value,
                'stock_value' => round((float) $medicine->batches->sum(fn (HealthMedicineBatch $batch) => (float) $batch->current_quantity * (float) ($batch->unit_price ?? 0)), 2),
            ];
        }

        $valuationBasis = $priceTotal > 0 ? 'consumption_value' : 'quantity';
        usort($items, function ($a, $b) use ($valuationBasis) {
            return $b[$valuationBasis] <=> $a[$valuationBasis];
        });
        $totalBasis = array_sum(array_map(fn ($item) => (float) $item[$valuationBasis], $items));
        $cumulative = 0.0;
        $summary = [
            'total_medicines' => count($items),
            'total_consumption_value' => round($priceTotal, 2),
            'valuation_basis' => $valuationBasis,
            'a_count' => 0,
            'b_count' => 0,
            'c_count' => 0,
            'a_value' => 0.0,
            'b_value' => 0.0,
            'c_value' => 0.0,
        ];
        foreach ($items as &$item) {
            $value = (float) $item[$valuationBasis];
            $cumulative += $value;
            $cumulativePercent = $totalBasis > 0 ? round(($cumulative / $totalBasis) * 100, 2) : 100.0;
            if ($cumulativePercent <= 70) {
                $class = 'A';
            } elseif ($cumulativePercent <= 90) {
                $class = 'B';
            } else {
                $class = 'C';
            }
            $item['cumulative_value'] = round($cumulative, 2);
            $item['cumulative_percent'] = $cumulativePercent;
            $item['abc_class'] = $class;
            $item['abc_label'] = [
                'A' => 'High Value (A)',
                'B' => 'Medium Value (B)',
                'C' => 'Low Value (C)',
            ][$class];
            $lower = strtolower($class);
            $summary[$lower.'_count']++;
            $summary[$lower.'_value'] += (float) $item['consumption_value'];
        }
        unset($item);
        foreach (['a_value', 'b_value', 'c_value'] as $key) {
            $summary[$key] = round($summary[$key], 2);
        }
        if (! empty($filters['abc_class'])) {
            $items = array_values(array_filter($items, fn ($item) => $item['abc_class'] === strtoupper((string) $filters['abc_class'])));
        }

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => $summary,
            'items' => $items,
        ];
    }

    // ===== Consumption Rate Analysis =====

    public function consumptionRate(string $tenantId, array $filters = []): array
    {
        $days = max(1, (int) ($filters['days'] ?? 30));
        $end = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : now()->endOfDay();
        $start = ! empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay() : $end->copy()->subDays($days - 1)->startOfDay();
        $periodDays = max(1, (int) $start->diffInDays($end) + 1);
        $setting = $this->inventorySettings($tenantId);

        $medicines = HealthMedicine::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with('batches')
            ->orderBy('name')
            ->get();
        $dispensings = HealthDispensing::where('tenant_id', $tenantId)
            ->whereBetween('dispensed_at', [$start, $end])
            ->get(['medicine_id', 'quantity_dispensed'])
            ->groupBy('medicine_id');

        $rows = [];
        foreach ($medicines as $medicine) {
            $group = $dispensings->get($medicine->id, collect());
            $consumed = (float) $group->sum(fn ($dispensing) => (float) $dispensing->quantity_dispensed);
            $transactions = $group->count();
            $metrics = $this->inventoryStockMetrics($medicine, $setting);
            $available = (float) $metrics['available_stock'];
            if ($consumed <= 0 && $available <= 0) {
                continue;
            }
            $avgDaily = $consumed / $periodDays;
            $avgMonthly = $avgDaily * 30;
            $daysOfStock = $avgDaily > 0 ? round($available / $avgDaily, 1) : null;
            if ($consumed <= 0) {
                $status = 'no_consumption';
                $statusLabel = 'No Consumption';
            } elseif ($daysOfStock !== null && $daysOfStock <= 15) {
                $status = 'fast_moving';
                $statusLabel = 'Fast Moving';
            } elseif ($daysOfStock !== null && $daysOfStock <= 30) {
                $status = 'moderate';
                $statusLabel = 'Moderate';
            } else {
                $status = 'slow_moving';
                $statusLabel = 'Slow Moving';
            }
            $rows[] = [
                'medicine_id' => $medicine->id,
                'medicine_code' => $medicine->medicine_code,
                'medicine_name' => $medicine->name,
                'category' => $medicine->category,
                'category_label' => HealthMedicine::CATEGORIES[$medicine->category] ?? $medicine->category,
                'unit' => $medicine->unit,
                'current_stock' => $available,
                'min_stock_level' => (float) ($medicine->min_stock_level ?? 0),
                'quantity_dispensed' => round($consumed, 2),
                'transactions' => $transactions,
                'average_daily_consumption' => round($avgDaily, 3),
                'average_monthly_consumption' => round($avgMonthly, 2),
                'days_of_stock_remaining' => $daysOfStock,
                'consumption_status' => $status,
                'consumption_status_label' => $statusLabel,
            ];
        }
        usort($rows, fn ($a, $b) => $b['quantity_dispensed'] <=> $a['quantity_dispensed']);

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'days' => $periodDays,
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_medicines' => count($rows),
                'total_quantity_dispensed' => round((float) array_sum(array_column($rows, 'quantity_dispensed')), 2),
                'fast_moving' => count(array_filter($rows, fn ($row) => $row['consumption_status'] === 'fast_moving')),
                'moderate' => count(array_filter($rows, fn ($row) => $row['consumption_status'] === 'moderate')),
                'slow_moving' => count(array_filter($rows, fn ($row) => $row['consumption_status'] === 'slow_moving')),
                'no_consumption' => count(array_filter($rows, fn ($row) => $row['consumption_status'] === 'no_consumption')),
            ],
            'medicines' => $rows,
        ];
    }

    // ===== Dead Stock =====

    public function deadStock(string $tenantId, array $filters = []): array
    {
        $setting = $this->inventorySettings($tenantId);
        $thresholdDays = max(1, (int) ($filters['days'] ?? $setting->dead_stock_days ?? 90));
        $cutoff = now()->subDays($thresholdDays);
        $settingMetrics = $setting;

        $medicines = HealthMedicine::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with(['batches', 'preferredSupplier'])
            ->orderBy('name')
            ->get();

        $lastDispensed = HealthDispensing::where('tenant_id', $tenantId)
            ->selectRaw('medicine_id, MAX(dispensed_at) as last_dispensed_at')
            ->groupBy('medicine_id')
            ->pluck('last_dispensed_at', 'medicine_id');

        $rows = [];
        $totalValue = 0.0;
        foreach ($medicines as $medicine) {
            $metrics = $this->inventoryStockMetrics($medicine, $settingMetrics);
            $available = (float) $metrics['available_stock'];
            if ($available <= 0) {
                continue;
            }
            $lastAt = $lastDispensed[$medicine->id] ?? $medicine->last_dispensed_at;
            $lastAt = $lastAt ? Carbon::parse($lastAt) : null;
            $isDead = $lastAt === null || $lastAt->lt($cutoff);
            if (! $isDead) {
                continue;
            }
            $daysInactive = $lastAt ? (int) $lastAt->diffInDays(now()) : null;
            $value = round((float) $metrics['stock_value'], 2);
            $totalValue += $value;
            $rows[] = [
                'medicine_id' => $medicine->id,
                'medicine_code' => $medicine->medicine_code,
                'medicine_name' => $medicine->name,
                'category' => $medicine->category,
                'category_label' => HealthMedicine::CATEGORIES[$medicine->category] ?? $medicine->category,
                'unit' => $medicine->unit,
                'available_stock' => $available,
                'stock_value' => $value,
                'min_stock_level' => (float) ($medicine->min_stock_level ?? 0),
                'max_stock_level' => (float) ($medicine->max_stock_level ?? 0),
                'last_dispensed_at' => $lastAt?->toIso8601String(),
                'days_inactive' => $daysInactive,
                'never_dispensed' => $lastAt === null,
                'preferred_supplier_name' => $medicine->preferredSupplier?->name,
                'near_expiry_stock' => (float) $metrics['near_expiry_stock'],
                'expired_stock' => (float) $metrics['expired_stock'],
                'suggested_action' => (float) $metrics['near_expiry_stock'] > 0
                    ? 'prioritize_dispensing_or_return'
                    : 'review_stock_levels',
            ];
        }
        usort($rows, fn ($a, $b) => $b['stock_value'] <=> $a['stock_value']);

        return [
            'threshold_days' => $thresholdDays,
            'cutoff_date' => $cutoff->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'dead_stock_items' => count($rows),
                'total_stock_value' => round($totalValue, 2),
                'never_dispensed_items' => count(array_filter($rows, fn ($row) => $row['never_dispensed'])),
            ],
            'medicines' => $rows,
        ];
    }

    // ===== Dispensing Log Helpers =====

    protected function baseDispensingQuery(string $tenantId, array $filters = []): Builder
    {
        $query = HealthDispensing::where('tenant_id', $tenantId)
            ->with(['medicine', 'batch', 'dispenser', 'verifier', 'visit', 'prescription']);
        foreach (['medicine_id', 'patient_type', 'patient_id', 'prescription_type', 'batch_id', 'visit_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (array_key_exists('is_controlled', $filters) && $filters['is_controlled'] !== null && $filters['is_controlled'] !== '') {
            $query->where('is_controlled', filter_var($filters['is_controlled'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['category'])) {
            $query->whereHas('medicine', fn ($medicineQuery) => $medicineQuery->where('category', $filters['category']));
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

        return $query->orderByDesc('dispensed_at')->orderByDesc('created_at');
    }

    public function dispensingRow(HealthDispensing $dispensing): array
    {
        $dispensing->loadMissing(['medicine', 'batch', 'dispenser', 'verifier', 'visit', 'prescription']);
        $patientType = $dispensing->patient_type;

        return [
            'id' => $dispensing->id,
            'dispensing_code' => $dispensing->dispensing_code,
            'dispensed_at' => $dispensing->dispensed_at?->toIso8601String(),
            'date' => $dispensing->dispensed_at?->format('Y-m-d'),
            'time' => $dispensing->dispensed_at?->format('h:i A'),
            'patient_type' => $patientType,
            'patient_type_label' => HealthVisit::PATIENT_TYPES[$patientType] ?? $patientType,
            'patient_id' => $dispensing->patient_id,
            'patient_name' => $dispensing->patient_name,
            'visit_id' => $dispensing->visit_id,
            'visit_code' => $dispensing->visit?->visit_code,
            'prescription_id' => $dispensing->prescription_id,
            'prescription_code' => $dispensing->prescription?->prescription_code,
            'medicine_id' => $dispensing->medicine_id,
            'medicine_name' => $dispensing->medicine_name ?: $dispensing->medicine?->name,
            'medicine_strength' => $dispensing->medicine?->strength,
            'medicine_category' => $dispensing->medicine?->category,
            'medicine_category_label' => HealthMedicine::CATEGORIES[$dispensing->medicine?->category] ?? $dispensing->medicine?->category,
            'medicine_unit' => $dispensing->medicine?->unit,
            'batch_id' => $dispensing->batch_id,
            'batch_number' => $dispensing->batch_number,
            'expiry_date' => $dispensing->expiry_date?->format('Y-m-d'),
            'quantity_dispensed' => (float) $dispensing->quantity_dispensed,
            'dosage_instructions' => $dispensing->dosage_instructions,
            'prescription_type' => $dispensing->prescription_type,
            'prescription_type_label' => HealthDispensing::PRESCRIPTION_TYPES[$dispensing->prescription_type] ?? $dispensing->prescription_type,
            'is_controlled' => (bool) $dispensing->is_controlled,
            'dispensed_by' => $dispensing->dispensed_by,
            'dispensed_by_name' => $this->healthDisplayName($dispensing->dispenser),
            'prescribed_by_name' => $dispensing->prescribed_by_name,
            'verified_by_name' => $this->healthDisplayName($dispensing->verifier),
            'witness_name' => $dispensing->witness_name,
            'notes' => $dispensing->notes,
        ];
    }

    // ===== Dispensing Analytics =====

    public function dispensingAnalytics(string $tenantId, array $filters = []): array
    {
        $end = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : now()->endOfDay();
        $start = ! empty($filters['date_from'])
            ? Carbon::parse($filters['date_from'])->startOfDay()
            : $end->copy()->subMonths(11)->startOfMonth();
        $filters['date_from'] = $start->toDateString();
        $filters['date_to'] = $end->toDateString();

        $dispensings = $this->baseDispensingQuery($tenantId, $filters)->get();

        $mostDispensed = [];
        $byCategory = [];
        $byPatientType = [];
        $byMonth = [];
        $patients = [];
        foreach ($dispensings as $dispensing) {
            $qty = (float) $dispensing->quantity_dispensed;
            $medicineName = $dispensing->medicine_name ?: ($dispensing->medicine?->name ?? 'Unknown');
            $medicineId = $dispensing->medicine_id ?: 'unknown';
            if (! isset($mostDispensed[$medicineId])) {
                $mostDispensed[$medicineId] = [
                    'medicine_id' => $dispensing->medicine_id,
                    'medicine_name' => $medicineName,
                    'medicine_strength' => $dispensing->medicine?->strength,
                    'category' => $dispensing->medicine?->category,
                    'unit' => $dispensing->medicine?->unit,
                    'total_quantity' => 0.0,
                    'transactions' => 0,
                    'patients' => [],
                ];
            }
            $mostDispensed[$medicineId]['total_quantity'] += $qty;
            $mostDispensed[$medicineId]['transactions']++;
            $mostDispensed[$medicineId]['patients'][($dispensing->patient_type ?? '').'|'.($dispensing->patient_id ?: $dispensing->patient_name)] = true;

            $category = $dispensing->medicine?->category ?? 'unknown';
            if (! isset($byCategory[$category])) {
                $byCategory[$category] = [
                    'category' => $category,
                    'category_label' => HealthMedicine::CATEGORIES[$category] ?? $category,
                    'total_quantity' => 0.0,
                    'transactions' => 0,
                ];
            }
            $byCategory[$category]['total_quantity'] += $qty;
            $byCategory[$category]['transactions']++;

            $type = $dispensing->patient_type ?? 'unknown';
            if (! isset($byPatientType[$type])) {
                $byPatientType[$type] = [
                    'patient_type' => $type,
                    'patient_type_label' => HealthVisit::PATIENT_TYPES[$type] ?? $type,
                    'total_quantity' => 0.0,
                    'transactions' => 0,
                ];
            }
            $byPatientType[$type]['total_quantity'] += $qty;
            $byPatientType[$type]['transactions']++;

            $monthKey = $dispensing->dispensed_at?->format('Y-m');
            if ($monthKey !== null) {
                if (! isset($byMonth[$monthKey])) {
                    $byMonth[$monthKey] = [
                        'month' => $monthKey,
                        'total_quantity' => 0.0,
                        'transactions' => 0,
                        'controlled_quantity' => 0.0,
                    ];
                }
                $byMonth[$monthKey]['total_quantity'] += $qty;
                $byMonth[$monthKey]['transactions']++;
                if ($dispensing->is_controlled) {
                    $byMonth[$monthKey]['controlled_quantity'] += $qty;
                }
            }

            $patients[($dispensing->patient_type ?? '').'|'.($dispensing->patient_id ?: $dispensing->patient_name)] = true;
        }

        $mostDispensed = array_values(array_map(function ($row) {
            $row['patients_count'] = count($row['patients']);
            unset($row['patients']);
            $row['total_quantity'] = round($row['total_quantity'], 2);

            return $row;
        }, $mostDispensed));
        usort($mostDispensed, fn ($a, $b) => $b['total_quantity'] <=> $a['total_quantity']);
        $mostDispensed = array_slice($mostDispensed, 0, 20);

        $byCategory = array_values(array_map(function ($row) {
            $row['total_quantity'] = round($row['total_quantity'], 2);

            return $row;
        }, $byCategory));
        usort($byCategory, fn ($a, $b) => $b['total_quantity'] <=> $a['total_quantity']);

        $byPatientType = array_values(array_map(function ($row) {
            $row['total_quantity'] = round($row['total_quantity'], 2);

            return $row;
        }, $byPatientType));
        usort($byPatientType, fn ($a, $b) => $b['total_quantity'] <=> $a['total_quantity']);

        $trend = [];
        $cursor = $start->copy()->startOfMonth();
        $lastMonth = $end->copy()->startOfMonth();
        $guard = 0;
        while ($cursor->lte($lastMonth) && $guard < 60) {
            $key = $cursor->format('Y-m');
            $entry = $byMonth[$key] ?? ['month' => $key, 'total_quantity' => 0.0, 'transactions' => 0, 'controlled_quantity' => 0.0];
            $entry['total_quantity'] = round($entry['total_quantity'], 2);
            $entry['controlled_quantity'] = round($entry['controlled_quantity'], 2);
            $entry['label'] = $cursor->format('M Y');
            $trend[] = $entry;
            $cursor->addMonth();
            $guard++;
        }

        $totalQuantity = (float) $dispensings->sum(fn ($dispensing) => (float) $dispensing->quantity_dispensed);

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_transactions' => $dispensings->count(),
                'total_quantity_dispensed' => round($totalQuantity, 2),
                'unique_patients' => count($patients),
                'distinct_medicines' => count($mostDispensed),
                'controlled_transactions' => $dispensings->where('is_controlled', true)->count(),
                'average_quantity_per_transaction' => $dispensings->count() > 0
                    ? round($totalQuantity / $dispensings->count(), 2)
                    : 0.0,
            ],
            'most_dispensed' => $mostDispensed,
            'by_category' => $byCategory,
            'by_patient_type' => $byPatientType,
            'monthly_trend' => $trend,
        ];
    }

    // ===== High Consumption Alerts =====

    public function highConsumptionAlerts(string $tenantId, array $filters = []): array
    {
        $setting = $this->inventorySettings($tenantId);
        $multiplier = (float) ($filters['multiplier'] ?? $setting->high_consumption_multiplier ?? 2);
        if ($multiplier <= 0) {
            $multiplier = 2.0;
        }
        $weekStart = now()->subDays(7)->startOfDay();
        $historyStart = now()->subDays(37)->startOfDay();

        $weekTotals = HealthDispensing::where('tenant_id', $tenantId)
            ->where('dispensed_at', '>=', $weekStart)
            ->get(['medicine_id', 'quantity_dispensed'])
            ->groupBy('medicine_id');
        $historyTotals = HealthDispensing::where('tenant_id', $tenantId)
            ->where('dispensed_at', '>=', $historyStart)
            ->where('dispensed_at', '<', $weekStart)
            ->get(['medicine_id', 'quantity_dispensed'])
            ->groupBy('medicine_id');

        $medicines = HealthMedicine::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with('batches')
            ->get()
            ->keyBy('id');

        $alerts = [];
        foreach ($weekTotals as $medicineId => $group) {
            $weekQty = (float) $group->sum(fn ($dispensing) => (float) $dispensing->quantity_dispensed);
            $historyQty = (float) ($historyTotals->get($medicineId, collect()))->sum(fn ($dispensing) => (float) $dispensing->quantity_dispensed);
            if ($historyQty <= 0) {
                continue;
            }
            $avgWeekly = ($historyQty / 30) * 7;
            $threshold = $avgWeekly * $multiplier;
            if ($weekQty <= $threshold) {
                continue;
            }
            $medicine = $medicines->get($medicineId);
            $alerts[] = [
                'medicine_id' => $medicineId,
                'medicine_code' => $medicine?->medicine_code,
                'medicine_name' => $medicine?->name ?? 'Unknown Medicine',
                'category' => $medicine?->category,
                'unit' => $medicine?->unit,
                'week_quantity' => round($weekQty, 2),
                'average_weekly_quantity' => round($avgWeekly, 2),
                'threshold_quantity' => round($threshold, 2),
                'multiplier' => $multiplier,
                'excess_percent' => $avgWeekly > 0 ? round((($weekQty - $avgWeekly) / $avgWeekly) * 100, 1) : null,
                'current_stock' => $medicine ? (float) $this->inventoryStockMetrics($medicine, $setting)['available_stock'] : 0.0,
                'message' => 'Abnormal dispensing detected: '.($medicine?->name ?? 'Unknown').' has been dispensed '.round($weekQty, 2).' within 7 days versus an average weekly consumption of '.round($avgWeekly, 2).' (threshold '.round($threshold, 2).').',
            ];
        }
        usort($alerts, fn ($a, $b) => $b['week_quantity'] <=> $a['week_quantity']);

        return [
            'generated_at' => now()->toIso8601String(),
            'week_from' => $weekStart->toDateString(),
            'week_to' => now()->toDateString(),
            'multiplier' => $multiplier,
            'summary' => [
                'alerts_count' => count($alerts),
                'affected_medicines' => count($alerts),
            ],
            'alerts' => $alerts,
        ];
    }

    // ===== Dispensing Reports =====

    public function dailyDispensingSummary(string $tenantId, array $filters = []): array
    {
        $date = ! empty($filters['date']) ? Carbon::parse($filters['date'])->toDateString() : now()->toDateString();
        $filters['date_from'] = $date;
        $filters['date_to'] = $date;
        $dispensings = $this->baseDispensingQuery($tenantId, $filters)->get();
        $rows = $dispensings->map(fn (HealthDispensing $dispensing) => $this->dispensingRow($dispensing))->values()->all();
        $totalQty = (float) $dispensings->sum(fn ($dispensing) => (float) $dispensing->quantity_dispensed);

        $byMedicine = [];
        $byPatientType = [];
        $byPrescriptionType = [];
        $patients = [];
        foreach ($dispensings as $dispensing) {
            $qty = (float) $dispensing->quantity_dispensed;
            $medicineName = $dispensing->medicine_name ?: ($dispensing->medicine?->name ?? 'Unknown');
            $medKey = $dispensing->medicine_id ?: $medicineName;
            if (! isset($byMedicine[$medKey])) {
                $byMedicine[$medKey] = ['medicine_id' => $dispensing->medicine_id, 'medicine_name' => $medicineName, 'quantity' => 0.0, 'transactions' => 0];
            }
            $byMedicine[$medKey]['quantity'] += $qty;
            $byMedicine[$medKey]['transactions']++;

            $type = $dispensing->patient_type ?? 'unknown';
            if (! isset($byPatientType[$type])) {
                $byPatientType[$type] = ['patient_type' => $type, 'patient_type_label' => HealthVisit::PATIENT_TYPES[$type] ?? $type, 'quantity' => 0.0, 'transactions' => 0];
            }
            $byPatientType[$type]['quantity'] += $qty;
            $byPatientType[$type]['transactions']++;

            $rxType = $dispensing->prescription_type ?? 'otc';
            if (! isset($byPrescriptionType[$rxType])) {
                $byPrescriptionType[$rxType] = ['prescription_type' => $rxType, 'prescription_type_label' => HealthDispensing::PRESCRIPTION_TYPES[$rxType] ?? $rxType, 'quantity' => 0.0, 'transactions' => 0];
            }
            $byPrescriptionType[$rxType]['quantity'] += $qty;
            $byPrescriptionType[$rxType]['transactions']++;

            $patients[($dispensing->patient_type ?? '').'|'.($dispensing->patient_id ?: $dispensing->patient_name)] = true;
        }

        return [
            'date' => $date,
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_transactions' => $dispensings->count(),
                'total_quantity_dispensed' => round($totalQty, 2),
                'patients_count' => count($patients),
                'distinct_medicines' => count($byMedicine),
                'controlled_transactions' => $dispensings->where('is_controlled', true)->count(),
            ],
            'by_medicine' => array_values($byMedicine),
            'by_patient_type' => array_values($byPatientType),
            'by_prescription_type' => array_values($byPrescriptionType),
            'rows' => $rows,
        ];
    }

    public function monthlyDispensingReport(string $tenantId, array $filters = []): array
    {
        $month = (string) ($filters['month'] ?? now()->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $this->fail('month', 'Month must be in YYYY-MM format.');
        }
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $filters['date_from'] = $start->toDateString();
        $filters['date_to'] = $end->toDateString();
        $dispensings = $this->baseDispensingQuery($tenantId, $filters)->get();
        $rows = $dispensings->map(fn (HealthDispensing $dispensing) => $this->dispensingRow($dispensing))->values()->all();
        $totalQty = (float) $dispensings->sum(fn ($dispensing) => (float) $dispensing->quantity_dispensed);

        $byMedicine = [];
        $byPatientType = [];
        $byCategory = [];
        $byDay = [];
        $patients = [];
        foreach ($dispensings as $dispensing) {
            $qty = (float) $dispensing->quantity_dispensed;
            $medicineName = $dispensing->medicine_name ?: ($dispensing->medicine?->name ?? 'Unknown');
            $medKey = $dispensing->medicine_id ?: $medicineName;
            if (! isset($byMedicine[$medKey])) {
                $byMedicine[$medKey] = ['medicine_id' => $dispensing->medicine_id, 'medicine_name' => $medicineName, 'quantity' => 0.0, 'transactions' => 0];
            }
            $byMedicine[$medKey]['quantity'] += $qty;
            $byMedicine[$medKey]['transactions']++;

            $type = $dispensing->patient_type ?? 'unknown';
            if (! isset($byPatientType[$type])) {
                $byPatientType[$type] = ['patient_type' => $type, 'patient_type_label' => HealthVisit::PATIENT_TYPES[$type] ?? $type, 'quantity' => 0.0, 'transactions' => 0];
            }
            $byPatientType[$type]['quantity'] += $qty;
            $byPatientType[$type]['transactions']++;

            $category = $dispensing->medicine?->category ?? 'unknown';
            if (! isset($byCategory[$category])) {
                $byCategory[$category] = ['category' => $category, 'category_label' => HealthMedicine::CATEGORIES[$category] ?? $category, 'quantity' => 0.0, 'transactions' => 0];
            }
            $byCategory[$category]['quantity'] += $qty;
            $byCategory[$category]['transactions']++;

            $day = $dispensing->dispensed_at?->format('Y-m-d');
            if ($day !== null) {
                if (! isset($byDay[$day])) {
                    $byDay[$day] = ['date' => $day, 'quantity' => 0.0, 'transactions' => 0];
                }
                $byDay[$day]['quantity'] += $qty;
                $byDay[$day]['transactions']++;
            }

            $patients[($dispensing->patient_type ?? '').'|'.($dispensing->patient_id ?: $dispensing->patient_name)] = true;
        }
        ksort($byDay);
        $byDay = array_values(array_map(function ($row) {
            $row['quantity'] = round($row['quantity'], 2);

            return $row;
        }, $byDay));

        return [
            'month' => $month,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_transactions' => $dispensings->count(),
                'total_quantity_dispensed' => round($totalQty, 2),
                'patients_count' => count($patients),
                'distinct_medicines' => count($byMedicine),
                'controlled_transactions' => $dispensings->where('is_controlled', true)->count(),
                'average_per_day' => round($totalQty / max(1, $start->daysInMonth), 2),
            ],
            'by_medicine' => array_values($byMedicine),
            'by_patient_type' => array_values($byPatientType),
            'by_category' => array_values($byCategory),
            'by_day' => $byDay,
            'rows' => $rows,
        ];
    }

    public function perPatientReport(string $tenantId, array $filters = []): array
    {
        $end = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : now()->endOfDay();
        $start = ! empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay() : $end->copy()->subDays(29)->startOfDay();
        $filters['date_from'] = $start->toDateString();
        $filters['date_to'] = $end->toDateString();
        $dispensings = $this->baseDispensingQuery($tenantId, $filters)->get();

        $grouped = [];
        foreach ($dispensings as $dispensing) {
            $key = ($dispensing->patient_type ?? '').'|'.($dispensing->patient_id ?: $dispensing->patient_name);
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'patient_type' => $dispensing->patient_type,
                    'patient_type_label' => HealthVisit::PATIENT_TYPES[$dispensing->patient_type] ?? $dispensing->patient_type,
                    'patient_id' => $dispensing->patient_id,
                    'patient_name' => $dispensing->patient_name,
                    'transactions' => 0,
                    'total_quantity' => 0.0,
                    'visits' => [],
                    'medicines' => [],
                    'last_dispensed_at' => null,
                ];
            }
            $qty = (float) $dispensing->quantity_dispensed;
            $grouped[$key]['transactions']++;
            $grouped[$key]['total_quantity'] += $qty;
            if ($dispensing->visit_id) {
                $grouped[$key]['visits'][$dispensing->visit_id] = true;
            }
            $medicineName = $dispensing->medicine_name ?: ($dispensing->medicine?->name ?? 'Unknown');
            $medKey = $dispensing->medicine_id ?: $medicineName;
            if (! isset($grouped[$key]['medicines'][$medKey])) {
                $grouped[$key]['medicines'][$medKey] = ['medicine_id' => $dispensing->medicine_id, 'medicine_name' => $medicineName, 'quantity' => 0.0];
            }
            $grouped[$key]['medicines'][$medKey]['quantity'] += $qty;
            if ($grouped[$key]['last_dispensed_at'] === null || ($dispensing->dispensed_at && $dispensing->dispensed_at->gt($grouped[$key]['last_dispensed_at']))) {
                $grouped[$key]['last_dispensed_at'] = $dispensing->dispensed_at;
            }
        }
        $rows = [];
        foreach ($grouped as $row) {
            $row['total_quantity'] = round($row['total_quantity'], 2);
            $row['visits_count'] = count($row['visits']);
            unset($row['visits']);
            $medicines = array_values(array_map(function ($medicine) {
                $medicine['quantity'] = round($medicine['quantity'], 2);

                return $medicine;
            }, $row['medicines']));
            $row['medicines'] = $medicines;
            $row['medicines_count'] = count($medicines);
            $row['last_dispensed_at'] = $row['last_dispensed_at']?->toIso8601String();
            $rows[] = $row;
        }
        usort($rows, fn ($a, $b) => $b['total_quantity'] <=> $a['total_quantity']);

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_patients' => count($rows),
                'total_transactions' => $dispensings->count(),
                'total_quantity_dispensed' => round((float) $dispensings->sum(fn ($dispensing) => (float) $dispensing->quantity_dispensed), 2),
            ],
            'patients' => $rows,
        ];
    }

    public function perMedicineReport(string $tenantId, array $filters = []): array
    {
        $end = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : now()->endOfDay();
        $start = ! empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay() : $end->copy()->subDays(29)->startOfDay();
        $filters['date_from'] = $start->toDateString();
        $filters['date_to'] = $end->toDateString();
        $dispensings = $this->baseDispensingQuery($tenantId, $filters)->get();

        $grouped = [];
        foreach ($dispensings as $dispensing) {
            $medicineName = $dispensing->medicine_name ?: ($dispensing->medicine?->name ?? 'Unknown');
            $key = $dispensing->medicine_id ?: $medicineName;
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'medicine_id' => $dispensing->medicine_id,
                    'medicine_code' => $dispensing->medicine?->medicine_code,
                    'medicine_name' => $medicineName,
                    'medicine_strength' => $dispensing->medicine?->strength,
                    'category' => $dispensing->medicine?->category,
                    'category_label' => HealthMedicine::CATEGORIES[$dispensing->medicine?->category] ?? $dispensing->medicine?->category,
                    'unit' => $dispensing->medicine?->unit,
                    'transactions' => 0,
                    'total_quantity' => 0.0,
                    'patients' => [],
                    'batches' => [],
                    'last_dispensed_at' => null,
                ];
            }
            $qty = (float) $dispensing->quantity_dispensed;
            $grouped[$key]['transactions']++;
            $grouped[$key]['total_quantity'] += $qty;
            $grouped[$key]['patients'][($dispensing->patient_type ?? '').'|'.($dispensing->patient_id ?: $dispensing->patient_name)] = true;
            if ($dispensing->batch_number) {
                $grouped[$key]['batches'][$dispensing->batch_number] = true;
            }
            if ($grouped[$key]['last_dispensed_at'] === null || ($dispensing->dispensed_at && $dispensing->dispensed_at->gt($grouped[$key]['last_dispensed_at']))) {
                $grouped[$key]['last_dispensed_at'] = $dispensing->dispensed_at;
            }
        }
        $rows = [];
        foreach ($grouped as $row) {
            $row['total_quantity'] = round($row['total_quantity'], 2);
            $row['patients_count'] = count($row['patients']);
            $row['batches_used'] = array_keys($row['batches']);
            unset($row['patients'], $row['batches']);
            $row['average_quantity_per_transaction'] = $row['transactions'] > 0
                ? round($row['total_quantity'] / $row['transactions'], 2)
                : 0.0;
            $row['last_dispensed_at'] = $row['last_dispensed_at']?->toIso8601String();
            $rows[] = $row;
        }
        usort($rows, fn ($a, $b) => $b['total_quantity'] <=> $a['total_quantity']);

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_medicines' => count($rows),
                'total_transactions' => $dispensings->count(),
                'total_quantity_dispensed' => round((float) $dispensings->sum(fn ($dispensing) => (float) $dispensing->quantity_dispensed), 2),
            ],
            'medicines' => $rows,
        ];
    }

    public function controlledMedicineReport(string $tenantId, array $filters = []): array
    {
        $month = (string) ($filters['month'] ?? '');
        if ($month !== '' && ! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $this->fail('month', 'Month must be in YYYY-MM format.');
        }
        if ($month !== '') {
            $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
            $end = $start->copy()->endOfMonth();
        } else {
            $end = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : now()->endOfDay();
            $start = ! empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay() : $end->copy()->subDays(29)->startOfDay();
        }

        $query = HealthControlledMedicineLog::where('tenant_id', $tenantId)
            ->whereBetween('logged_at', [$start, $end])
            ->with(['medicine', 'batch', 'dispenser', 'verifier', 'dispensing']);
        if (! empty($filters['medicine_id'])) {
            $query->where('medicine_id', $filters['medicine_id']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('patient_name', 'ilike', '%'.$search.'%')
                    ->orWhere('batch_number', 'ilike', '%'.$search.'%')
                    ->orWhereHas('medicine', fn ($medicineQuery) => $medicineQuery->where('name', 'ilike', '%'.$search.'%'));
            });
        }
        $logs = $query->orderByDesc('logged_at')->get();
        $byMedicine = [];
        $byPatientType = [];
        foreach ($logs as $log) {
            $qty = (float) $log->quantity;
            $medKey = $log->medicine_id ?: 'unknown';
            if (! isset($byMedicine[$medKey])) {
                $byMedicine[$medKey] = ['medicine_id' => $log->medicine_id, 'medicine_name' => $log->medicine?->name, 'quantity' => 0.0, 'transactions' => 0];
            }
            $byMedicine[$medKey]['quantity'] += $qty;
            $byMedicine[$medKey]['transactions']++;

            $type = $log->patient_type ?? 'unknown';
            if (! isset($byPatientType[$type])) {
                $byPatientType[$type] = ['patient_type' => $type, 'patient_type_label' => HealthVisit::PATIENT_TYPES[$type] ?? $type, 'quantity' => 0.0, 'transactions' => 0];
            }
            $byPatientType[$type]['quantity'] += $qty;
            $byPatientType[$type]['transactions']++;
        }
        $rows = $logs->map(function (HealthControlledMedicineLog $log) {
            return [
                'id' => $log->id,
                'dispensing_id' => $log->dispensing_id,
                'dispensing_code' => $log->dispensing?->dispensing_code,
                'logged_at' => $log->logged_at?->toIso8601String(),
                'date' => $log->logged_at?->format('Y-m-d'),
                'time' => $log->logged_at?->format('h:i A'),
                'patient_type' => $log->patient_type,
                'patient_type_label' => HealthVisit::PATIENT_TYPES[$log->patient_type] ?? $log->patient_type,
                'patient_id' => $log->patient_id,
                'patient_name' => $log->patient_name,
                'medicine_id' => $log->medicine_id,
                'medicine_name' => $log->medicine?->name,
                'medicine_strength' => $log->medicine?->strength,
                'batch_id' => $log->batch_id,
                'batch_number' => $log->batch_number,
                'expiry_date' => $log->expiry_date?->format('Y-m-d'),
                'quantity' => (float) $log->quantity,
                'dosage_instructions' => $log->dispensing?->dosage_instructions,
                'dispensed_by' => $log->dispensed_by,
                'dispensed_by_name' => $this->healthDisplayName($log->dispenser),
                'verified_by' => $log->verified_by,
                'verified_by_name' => $this->healthDisplayName($log->verifier),
                'witness_name' => $log->witness_name,
                'indication' => $log->indication,
                'notes' => $log->notes,
            ];
        })->values()->all();

        return [
            'month' => $month !== '' ? $month : null,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_transactions' => $logs->count(),
                'total_quantity' => round((float) $logs->sum('quantity'), 2),
                'distinct_medicines' => count($byMedicine),
                'verified_transactions' => $logs->whereNotNull('verified_by')->count(),
            ],
            'by_medicine' => array_values($byMedicine),
            'by_patient_type' => array_values($byPatientType),
            'logs' => $rows,
            'rows' => $rows,
        ];
    }

    // ===== Dispensing Report Export =====

    public function exportDispensingReport(string $tenantId, array $filters = []): array
    {
        $type = (string) ($filters['report_type'] ?? 'monthly');
        if ($type === 'daily') {
            $report = $this->dailyDispensingSummary($tenantId, $filters);
            $headers = ['Dispensing ID', 'Date', 'Time', 'Patient Type', 'Patient', 'Visit', 'Medicine', 'Strength', 'Batch', 'Qty', 'Dosage', 'Rx Type', 'Dispensed By', 'Prescribed By', 'Verified By'];
            $rows = array_map(fn ($row) => [
                $row['dispensing_code'], $row['date'], $row['time'], $row['patient_type_label'], $row['patient_name'], $row['visit_code'],
                $row['medicine_name'], $row['medicine_strength'], $row['batch_number'], $row['quantity_dispensed'], $row['dosage_instructions'],
                $row['prescription_type_label'], $row['dispensed_by_name'], $row['prescribed_by_name'], $row['verified_by_name'],
            ], $report['rows']);
            $title = 'Daily Dispensing Summary '.$report['date'];
            $filename = 'dispensing-daily-'.$report['date'];
        } elseif ($type === 'per_patient') {
            $report = $this->perPatientReport($tenantId, $filters);
            $headers = ['Patient Type', 'Patient Name', 'Patient ID', 'Transactions', 'Total Quantity', 'Visits', 'Medicines', 'Last Dispensed'];
            $rows = array_map(fn ($row) => [
                $row['patient_type_label'], $row['patient_name'], $row['patient_id'], $row['transactions'], $row['total_quantity'],
                $row['visits_count'], implode(', ', array_map(fn ($medicine) => $medicine['medicine_name'].' x '.$medicine['quantity'], $row['medicines'])), $row['last_dispensed_at'],
            ], $report['patients']);
            $title = 'Per Patient Dispensing Report';
            $filename = 'dispensing-per-patient-'.now()->format('Ymd-His');
        } elseif ($type === 'per_medicine') {
            $report = $this->perMedicineReport($tenantId, $filters);
            $headers = ['Medicine Code', 'Medicine', 'Strength', 'Category', 'Unit', 'Transactions', 'Total Quantity', 'Patients', 'Batches Used', 'Last Dispensed'];
            $rows = array_map(fn ($row) => [
                $row['medicine_code'], $row['medicine_name'], $row['medicine_strength'], $row['category_label'], $row['unit'],
                $row['transactions'], $row['total_quantity'], $row['patients_count'], implode(', ', $row['batches_used']), $row['last_dispensed_at'],
            ], $report['medicines']);
            $title = 'Per Medicine Dispensing Report';
            $filename = 'dispensing-per-medicine-'.now()->format('Ymd-His');
        } elseif ($type === 'controlled') {
            $report = $this->controlledMedicineReport($tenantId, $filters);
            $headers = ['Dispensing ID', 'Date', 'Time', 'Patient Type', 'Patient', 'Medicine', 'Strength', 'Batch', 'Qty', 'Dosage', 'Dispensed By', 'Verified By', 'Witness', 'Indication'];
            $rows = array_map(fn ($row) => [
                $row['dispensing_code'], $row['date'], $row['time'], $row['patient_type_label'], $row['patient_name'], $row['medicine_name'],
                $row['medicine_strength'], $row['batch_number'], $row['quantity'], $row['dosage_instructions'], $row['dispensed_by_name'],
                $row['verified_by_name'], $row['witness_name'], $row['indication'],
            ], $report['logs']);
            $title = 'Controlled Medicine Dispensing Report';
            $filename = 'dispensing-controlled-'.now()->format('Ymd-His');
        } else {
            $type = 'monthly';
            $report = $this->monthlyDispensingReport($tenantId, $filters);
            $headers = ['Dispensing ID', 'Date', 'Time', 'Patient Type', 'Patient', 'Visit', 'Medicine', 'Strength', 'Batch', 'Qty', 'Dosage', 'Rx Type', 'Dispensed By', 'Prescribed By', 'Verified By'];
            $rows = array_map(fn ($row) => [
                $row['dispensing_code'], $row['date'], $row['time'], $row['patient_type_label'], $row['patient_name'], $row['visit_code'],
                $row['medicine_name'], $row['medicine_strength'], $row['batch_number'], $row['quantity_dispensed'], $row['dosage_instructions'],
                $row['prescription_type_label'], $row['dispensed_by_name'], $row['prescribed_by_name'], $row['verified_by_name'],
            ], $report['rows']);
            $title = 'Monthly Dispensing Report '.$report['month'];
            $filename = 'dispensing-monthly-'.$report['month'];
        }

        return $report + [
            'report_type' => $type,
            'headers' => $headers,
            'export_rows' => $rows,
            'total' => count($rows),
            'csv' => $this->healthRowsToCsv($headers, $rows),
            'print_html' => $this->healthRowsToHtml($title, $this->healthSchoolName($tenantId), $headers, $rows),
            'filename' => $filename,
        ];
    }
}
