<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TransportExpense;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleMaintenanceSchedule;
use App\Models\VehicleStatusLog;
use App\Services\Accounting\AccountingExpenseService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Transport Management', description: 'Vehicles, drivers, routes, trips, fuel, maintenance, and transport finance.', weight: 80)]
class TransportMaintenanceController extends Controller
{
    // ── Scheduled Maintenance (km / time / both) ──────────────────

    public function indexSchedules(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $schedules = VehicleMaintenanceSchedule::where('tenant_id', $tenant->id)
            ->when($request->query('vehicle_id'), fn ($q, $id) => $q->where('vehicle_id', $id))
            ->with('vehicle:id,vehicle_name,registration_number')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $schedules,
        ]);
    }

    public function storeSchedule(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'maintenance_type' => ['required', Rule::in(VehicleMaintenanceSchedule::TYPES)],
            'custom_type' => ['required_if:maintenance_type,custom', 'nullable', 'string', 'max:100'],
            'basis_type' => ['required', Rule::in(['km', 'time', 'both'])],
            'interval_km' => ['required_if:basis_type,km,both', 'nullable', 'integer', 'min:1'],
            'interval_months' => ['required_if:basis_type,time,both', 'nullable', 'integer', 'min:1'],
            'next_due_odometer' => ['nullable', 'integer', 'min:0'],
            'next_due_date' => ['nullable', 'date'],
        ]);

        $vehicle = Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['vehicle_id'])->firstOrFail();

        $schedule = VehicleMaintenanceSchedule::create($validated + [
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Maintenance schedule created.',
            'data' => $schedule,
        ], 201);
    }

    public function updateSchedule(Request $request, VehicleMaintenanceSchedule $schedule): JsonResponse
    {
        if ($schedule->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'maintenance_type' => ['sometimes', 'required', Rule::in(VehicleMaintenanceSchedule::TYPES)],
            'custom_type' => ['nullable', 'string', 'max:100'],
            'basis_type' => ['sometimes', 'required', Rule::in(['km', 'time', 'both'])],
            'interval_km' => ['nullable', 'integer', 'min:1'],
            'interval_months' => ['nullable', 'integer', 'min:1'],
            'next_due_odometer' => ['nullable', 'integer', 'min:0'],
            'next_due_date' => ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $schedule->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Maintenance schedule updated.',
            'data' => $schedule->fresh(),
        ]);
    }

    public function deleteSchedule(Request $request, VehicleMaintenanceSchedule $schedule): JsonResponse
    {
        if ($schedule->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $schedule->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Maintenance schedule deleted.',
        ]);
    }

    // ── Maintenance Records ───────────────────────────────────────

    public function indexRecords(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $records = VehicleMaintenanceRecord::where('tenant_id', $tenant->id)
            ->when($request->query('vehicle_id'), fn ($q, $id) => $q->where('vehicle_id', $id))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with('vehicle:id,vehicle_name,registration_number')
            ->orderByDesc('maintenance_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $records,
        ]);
    }

    /**
     * Maintenance entry — Vehicle status "On Maintenance" হয়,
     * expense স্বয়ংক্রিয়ভাবে record হয়।
     */
    public function storeRecord(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'maintenance_type' => ['required', Rule::in(VehicleMaintenanceRecord::TYPES)],
            'custom_type' => ['required_if:maintenance_type,custom', 'nullable', 'string', 'max:100'],
            'maintenance_date' => ['required', 'date'],
            'odometer_reading' => ['required', 'integer', 'min:0'],
            'description' => ['nullable', 'string'],
            'parts' => ['nullable', 'array'],
            'parts.*.name' => ['required_with:parts', 'string', 'max:150'],
            'parts.*.part_number' => ['nullable', 'string', 'max:50'],
            'parts.*.quantity' => ['required_with:parts', 'integer', 'min:1'],
            'parts.*.unit_price' => ['required_with:parts', 'numeric', 'min:0'],
            'labor_cost' => ['nullable', 'numeric', 'min:0'],
            'service_center' => ['nullable', 'string', 'max:150'],
            'invoice_path' => ['nullable', 'string', 'max:255'],
            'work_order_number' => ['nullable', 'string', 'max:50'],
            'next_due_odometer' => ['nullable', 'integer', 'min:0'],
            'next_due_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in([VehicleMaintenanceRecord::STATUS_IN_PROGRESS, VehicleMaintenanceRecord::STATUS_COMPLETED])],
        ]);

        $vehicle = Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['vehicle_id'])->firstOrFail();

        // Parts cost calculate
        $partsCost = collect($validated['parts'] ?? [])->sum(fn ($part) => $part['quantity'] * $part['unit_price']);
        $totalCost = round($partsCost + (float) ($validated['labor_cost'] ?? 0), 2);

        $record = DB::transaction(function () use ($tenant, $vehicle, $validated, $partsCost, $totalCost, $request) {
            $record = VehicleMaintenanceRecord::create($validated + [
                'tenant_id' => $tenant->id,
                'parts_cost' => $partsCost,
                'total_cost' => $totalCost,
                'status' => $validated['status'] ?? VehicleMaintenanceRecord::STATUS_IN_PROGRESS,
                'created_by' => $request->user()->id,
            ]);

            // Maintenance এর সময় Vehicle Status "On Maintenance"
            if ($record->status === VehicleMaintenanceRecord::STATUS_IN_PROGRESS && $vehicle->status !== Vehicle::STATUS_ON_MAINTENANCE) {
                VehicleStatusLog::create([
                    'tenant_id' => $tenant->id,
                    'vehicle_id' => $vehicle->id,
                    'old_status' => $vehicle->status,
                    'new_status' => Vehicle::STATUS_ON_MAINTENANCE,
                    'reason' => 'Maintenance: ' . $record->maintenance_type,
                    'changed_by' => $request->user()->id,
                    'created_by' => $request->user()->id,
                ]);

                $vehicle->update(['status' => Vehicle::STATUS_ON_MAINTENANCE]);
            }

            // Maintenance Record থেকে স্বয়ংক্রিয়ভাবে Expense Record
            TransportExpense::create([
                'tenant_id' => $tenant->id,
                'expense_type' => 'maintenance',
                'vehicle_id' => $vehicle->id,
                'expense_date' => $record->maintenance_date,
                'amount' => $totalCost,
                'description' => 'Maintenance: ' . ($record->custom_type ?? $record->maintenance_type) . ($record->service_center ? ' @ ' . $record->service_center : ''),
                'vendor' => $record->service_center,
                'source' => 'auto_maintenance',
                'source_reference_id' => $record->id,
                'created_by' => $request->user()->id,
            ]);

            return $record;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Maintenance record created. Expense auto-recorded.',
            'data' => $record,
        ], 201);
    }

    /**
     * Maintenance শেষ — Vehicle status update + schedule advance।
     */
    public function completeRecord(Request $request, VehicleMaintenanceRecord $record): JsonResponse
    {
        if ($record->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($record->status !== VehicleMaintenanceRecord::STATUS_IN_PROGRESS) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only in-progress maintenance can be completed.',
            ], 422);
        }

        $validated = $request->validate([
            'labor_cost' => ['nullable', 'numeric', 'min:0'],
            'next_due_odometer' => ['nullable', 'integer', 'min:0'],
            'next_due_date' => ['nullable', 'date'],
        ]);

        $vehicle = $record->vehicle;

        DB::transaction(function () use ($record, $validated, $vehicle, $request) {
            $newTotal = round((float) $record->parts_cost + (float) ($validated['labor_cost'] ?? $record->labor_cost), 2);

            $record->update($validated + [
                'status' => VehicleMaintenanceRecord::STATUS_COMPLETED,
                'total_cost' => $newTotal,
            ]);

            // Expense sync (auto-recorded row update)
            TransportExpense::where('source', 'auto_maintenance')
                ->where('source_reference_id', $record->id)
                ->update(['amount' => $newTotal]);

            // Maintenance শেষ হলে Vehicle status back to active
            $stillInProgress = VehicleMaintenanceRecord::where('vehicle_id', $vehicle->id)
                ->where('status', VehicleMaintenanceRecord::STATUS_IN_PROGRESS)
                ->where('id', '!=', $record->id)
                ->exists();

            if (! $stillInProgress && $vehicle->status === Vehicle::STATUS_ON_MAINTENANCE) {
                VehicleStatusLog::create([
                    'tenant_id' => $record->tenant_id,
                    'vehicle_id' => $vehicle->id,
                    'old_status' => $vehicle->status,
                    'new_status' => Vehicle::STATUS_ACTIVE,
                    'reason' => 'Maintenance completed: ' . $record->maintenance_type,
                    'changed_by' => $request->user()->id,
                    'created_by' => $request->user()->id,
                ]);

                $vehicle->update(['status' => Vehicle::STATUS_ACTIVE]);
            }

            // Scheduled maintenance advance — যেটা আগে আসে
            $schedule = VehicleMaintenanceSchedule::where('vehicle_id', $vehicle->id)
                ->where('maintenance_type', $record->maintenance_type)
                ->where('is_active', true)
                ->first();

            if ($schedule) {
                $updates = [];

                if ($schedule->basis_type !== 'time' && $schedule->interval_km) {
                    $updates['next_due_odometer'] = $validated['next_due_odometer']
                        ?? ($record->odometer_reading + $schedule->interval_km);
                }

                if ($schedule->basis_type !== 'km' && $schedule->interval_months) {
                    $updates['next_due_date'] = $validated['next_due_date']
                        ?? now()->addMonths($schedule->interval_months)->toDateString();
                }

                if ($updates !== []) {
                    $schedule->update($updates);
                }
            }
        });

        try {
            app(AccountingExpenseService::class)->safeLinkVehicleMaintenance($record->fresh());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Vehicle maintenance accounting link failed', [
                'tenant_id' => $record->tenant_id,
                'maintenance_record_id' => $record->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Maintenance completed. Vehicle status restored.',
            'data' => $record->fresh(),
        ]);
    }

    public function deleteRecord(Request $request, VehicleMaintenanceRecord $record): JsonResponse
    {
        if ($record->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        DB::transaction(function () use ($record) {
            TransportExpense::where('source', 'auto_maintenance')
                ->where('source_reference_id', $record->id)
                ->delete();

            $record->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Maintenance record deleted (auto expense removed).',
        ]);
    }

    // ── Maintenance History & Analysis ────────────────────────────

    /** Per-vehicle ইতিহাস: total/monthly/annual cost + most common repair + age analysis। */
    public function vehicleHistory(Request $request, Vehicle $vehicle): JsonResponse
    {
        if ($vehicle->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $records = $vehicle->maintenanceRecords()->orderBy('maintenance_date')->get();

        $year = now()->year;
        $monthlyThisYear = $records->filter(fn ($r) => $r->maintenance_date->year === $year)->sum('total_cost');
        $annualCost = $records->sum('total_cost');
        $vehicleAge = $vehicle->manufacturing_year ? max($year - $vehicle->manufacturing_year, 1) : null;

        $byType = $records->groupBy(fn ($r) => $r->custom_type ?? $r->maintenance_type)
            ->map(fn ($group) => [
                'count' => $group->count(),
                'total_cost' => round($group->sum('total_cost'), 2),
            ])
            ->sortByDesc('count');

        return response()->json([
            'status' => 'success',
            'data' => [
                'vehicle' => $vehicle->only(['id', 'vehicle_name', 'registration_number', 'manufacturing_year']),
                'total_records' => $records->count(),
                'total_cost' => round($annualCost, 2),
                'monthly_cost_this_year' => round($monthlyThisYear, 2),
                'annual_cost_this_year' => round($records->filter(fn ($r) => $r->maintenance_date->year === $year)->sum('total_cost'), 2),
                'cost_vs_age' => $vehicleAge ? [
                    'vehicle_age_years' => $vehicleAge,
                    'avg_cost_per_year' => round($annualCost / $vehicleAge, 2),
                ] : null,
                'most_common_repair' => $byType->keys()->first(),
                'cost_by_type' => $byType,
                'records' => $records,
            ],
        ]);
    }

    /** Overdue + কাছে আসা scheduled maintenance (alert list)। */
    public function dueSchedules(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $schedules = VehicleMaintenanceSchedule::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->where(fn ($q) => $q
                ->whereDate('next_due_date', '<=', now()->addDays(14))
                ->orWhere('next_due_odometer', '>=', 0))
            ->with('vehicle:id,vehicle_name,registration_number')
            ->get()
            ->map(function ($schedule) {
                $overdue = ($schedule->next_due_date && $schedule->next_due_date->isPast())
                    || ($schedule->next_due_odometer && $schedule->vehicle && false); // odometer known from latest fuel/record

                return $schedule->setAttribute('is_overdue', (bool) ($schedule->next_due_date && $schedule->next_due_date->isPast()))
                    ->setAttribute('days_until_due', $schedule->next_due_date ? (int) ceil(now()->startOfDay()->diffInDays($schedule->next_due_date, false)) : null);
            });

        return response()->json([
            'status' => 'success',
            'data' => $schedules->sortBy('days_until_due')->values(),
        ]);
    }
}
