<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FuelBudget;
use App\Models\FuelEntry;
use App\Models\TransportExpense;
use App\Models\Vehicle;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Transport Management', description: 'Vehicles, drivers, routes, trips, fuel, maintenance, and transport finance.', weight: 80)]
class TransportFuelController extends Controller
{
    public function __construct(
        protected \App\Services\Notifications\NotificationEngine $notifications
    ) {}

    // ── Fuel Entries ──────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $entries = FuelEntry::where('tenant_id', $tenant->id)
            ->when($request->query('vehicle_id'), fn ($q, $id) => $q->where('vehicle_id', $id))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('from') && $request->query('to'), function ($q) use ($request) {
                $q->whereBetween('entry_datetime', [$request->query('from'), $request->query('to')]);
            })
            ->with(['vehicle:id,vehicle_name,registration_number', 'driver:id,name_en,name_bn'])
            ->orderByDesc('entry_datetime')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $entries,
        ]);
    }

    /**
     * Fuel entry — mileage auto calculate (distance ÷ fuel),
     * anomaly detect + নির্দিষ্ট amount এর উপরে approve লাগবে।
     */
    public function store(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $this->validateEntry($request);

        $vehicle = Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['vehicle_id'])->firstOrFail();

        if ($validated['driver_id'] ?? null) {
            \App\Models\Driver::where('tenant_id', $tenant->id)->where('id', $validated['driver_id'])->firstOrFail();
        }

        $totalCost = round($validated['quantity_liters'] * $validated['rate_per_liter'], 2);

        // আগের approved entry থেকে mileage: distance = current odometer - previous odometer
        $previous = FuelEntry::where('vehicle_id', $vehicle->id)
            ->where('status', FuelEntry::STATUS_APPROVED)
            ->orderByDesc('entry_datetime')
            ->first();

        $mileage = null;

        if ($previous && $validated['odometer_reading'] > $previous->odometer_reading) {
            $distance = $validated['odometer_reading'] - $previous->odometer_reading;
            $mileage = round($distance / max($validated['quantity_liters'], 0.01), 2);
        }

        // Approval threshold — নির্দিষ্ট amount এর উপরে Fuel Entry Approve করতে হবে
        $threshold = (float) config('transport.fuel_approval_threshold', 5000);
        $status = $totalCost > $threshold ? FuelEntry::STATUS_PENDING : FuelEntry::STATUS_APPROVED;

        // Anomaly detection — expected mileage থেকে অনেক কম হলে (possible theft)
        $isAnomaly = false;
        $warnings = [];

        if ($mileage !== null && $vehicle->expected_mileage_kmpl && $vehicle->expected_mileage_kmpl > 0) {
            if ($mileage < $vehicle->expected_mileage_kmpl * 0.6) {
                $isAnomaly = true;
                $warnings[] = "Efficiency dropped: actual {$mileage} km/L vs expected {$vehicle->expected_mileage_kmpl} km/L — possible fuel theft or maintenance needed.";
            }
        }

        $entry = FuelEntry::create($validated + [
            'tenant_id' => $tenant->id,
            'total_cost' => $totalCost,
            'status' => $status,
            'mileage_kmpl' => $mileage,
            'is_anomaly' => $isAnomaly,
            'created_by' => $request->user()->id,
        ]);

        // Fuel Entry থেকে স্বয়ংক্রিয়ভাবে Expense Record (approved হলে)
        if ($status === FuelEntry::STATUS_APPROVED) {
            $this->recordFuelExpense($entry, $request->user()->id);
        }

        if ($isAnomaly) {
            $this->notifyAnomaly($tenant, $entry, $vehicle);
        }

        return response()->json([
            'status' => 'success',
            'message' => $status === FuelEntry::STATUS_PENDING
                ? "Fuel entry recorded — pending approval (above ৳{$threshold} threshold)."
                : 'Fuel entry recorded and auto-expensed.',
            'warnings' => $warnings,
            'data' => $entry,
        ], 201);
    }

    /** Bulk fuel entry (একাধিক একসাথে)। */
    public function storeBulk(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.vehicle_id' => ['required', 'uuid'],
            'entries.*.entry_datetime' => ['required', 'date'],
            'entries.*.odometer_reading' => ['required', 'integer', 'min:0'],
            'entries.*.fuel_type' => ['required', 'string', 'max:20'],
            'entries.*.quantity_liters' => ['required', 'numeric', 'min:0.01'],
            'entries.*.rate_per_liter' => ['required', 'numeric', 'min:0'],
            'entries.*.driver_id' => ['nullable', 'uuid'],
            'entries.*.station_name' => ['nullable', 'string', 'max:150'],
            'entries.*.payment_method' => ['nullable', Rule::in(FuelEntry::PAYMENT_METHODS)],
        ]);

        $vehicleIds = collect($validated['entries'])->pluck('vehicle_id')->unique();
        $validVehicles = Vehicle::where('tenant_id', $tenant->id)->whereIn('id', $vehicleIds)->pluck('id');

        if ($validVehicles->count() !== $vehicleIds->count()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Some vehicle IDs are invalid.',
            ], 422);
        }

        $created = 0;
        $errors = [];

        foreach ($validated['entries'] as $index => $entryData) {
            try {
                $totalCost = round($entryData['quantity_liters'] * $entryData['rate_per_liter'], 2);
                $threshold = (float) config('transport.fuel_approval_threshold', 5000);

                $entry = FuelEntry::create($entryData + [
                    'tenant_id' => $tenant->id,
                    'total_cost' => $totalCost,
                    'status' => $totalCost > $threshold ? FuelEntry::STATUS_PENDING : FuelEntry::STATUS_APPROVED,
                    'created_by' => $request->user()->id,
                ]);

                if ($entry->status === FuelEntry::STATUS_APPROVED) {
                    $this->recordFuelExpense($entry, $request->user()->id);
                }

                $created++;
            } catch (\Exception $e) {
                $errors[] = ['index' => $index, 'message' => $e->getMessage()];
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "{$created} fuel entries recorded.",
            'errors' => $errors,
        ], 201);
    }

    public function approve(Request $request, FuelEntry $entry): JsonResponse
    {
        if ($entry->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($entry->status !== FuelEntry::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending entries can be approved.',
            ], 422);
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject'])],
        ]);

        $entry->update([
            'status' => $validated['action'] === 'approve' ? FuelEntry::STATUS_APPROVED : FuelEntry::STATUS_REJECTED,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        if ($validated['action'] === 'approve') {
            $this->recordFuelExpense($entry, $request->user()->id);
        }

        return response()->json([
            'status' => 'success',
            'message' => $validated['action'] === 'approve' ? 'Fuel entry approved and expensed.' : 'Fuel entry rejected.',
            'data' => $entry->fresh(),
        ]);
    }

    public function deleteEntry(Request $request, FuelEntry $entry): JsonResponse
    {
        if ($entry->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        DB::transaction(function () use ($entry) {
            TransportExpense::where('source', 'auto_fuel')
                ->where('source_reference_id', $entry->id)
                ->delete();

            $entry->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Fuel entry deleted (auto expense removed).',
        ]);
    }

    // ── Efficiency Report (actual vs expected + anomaly) ──────────

    public function efficiencyReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $vehicles = Vehicle::where('tenant_id', $tenant->id)
            ->with(['fuelEntries' => fn ($q) => $q->where('status', FuelEntry::STATUS_APPROVED)->whereNotNull('mileage_kmpl')->orderByDesc('entry_datetime')->limit(5)])
            ->get(['id', 'vehicle_name', 'registration_number', 'expected_mileage_kmpl', 'fuel_type']);

        $report = $vehicles->map(function ($vehicle) {
            $recent = $vehicle->fuelEntries;
            $avgMileage = $recent->isNotEmpty() ? round($recent->avg('mileage_kmpl'), 2) : null;
            $expected = $vehicle->expected_mileage_kmpl;

            return [
                'vehicle' => $vehicle->only(['id', 'vehicle_name', 'registration_number', 'fuel_type']),
                'avg_mileage_kmpl' => $avgMileage,
                'expected_mileage_kmpl' => $expected,
                'variance_percent' => ($avgMileage && $expected && $expected > 0)
                    ? round(($avgMileage - $expected) / $expected * 100, 1)
                    : null,
                'anomaly_entries' => FuelEntry::where('vehicle_id', $vehicle->id)->where('is_anomaly', true)->count(),
                'recommendation' => ($avgMileage && $expected && $avgMileage < $expected * 0.7)
                    ? 'Sudden efficiency drop — maintenance check recommended.'
                    : null,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    // ── Fuel Budget (vehicle-wise / overall, vs actual) ────────────

    public function indexBudgets(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $year = (int) ($request->query('year') ?? now()->year);
        $month = (int) ($request->query('month') ?? now()->month);

        $budgets = FuelBudget::where('tenant_id', $tenant->id)
            ->where('budget_year', $year)
            ->where('budget_month', $month)
            ->with('vehicle:id,vehicle_name,registration_number')
            ->get();

        $actualOverall = TransportExpense::where('tenant_id', $tenant->id)
            ->where('expense_type', 'fuel')
            ->whereYear('expense_date', $year)
            ->whereMonth('expense_date', $month)
            ->sum('amount');

        $data = $budgets->map(function ($budget) use ($tenant, $year, $month) {
            $actual = TransportExpense::where('tenant_id', $tenant->id)
                ->where('expense_type', 'fuel')
                ->where('vehicle_id', $budget->vehicle_id)
                ->whereYear('expense_date', $year)
                ->whereMonth('expense_date', $month)
                ->sum('amount');

            return [
                'budget' => $budget,
                'actual' => round($actual, 2),
                'variance' => round($budget->budget_amount - $actual, 2),
                'over_budget' => $actual > $budget->budget_amount,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => [
                'period' => ['year' => $year, 'month' => $month],
                'budgets' => $data,
                'overall_actual' => round($actualOverall, 2),
            ],
        ]);
    }

    public function storeBudget(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vehicle_id' => ['nullable', 'uuid'],
            'budget_year' => ['required', 'integer', 'min:2020'],
            'budget_month' => ['required', 'integer', 'between:1,12'],
            'budget_amount' => ['required', 'numeric', 'min:0'],
        ]);

        if ($validated['vehicle_id'] ?? null) {
            Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['vehicle_id'])->firstOrFail();
        }

        $budget = FuelBudget::updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'vehicle_id' => $validated['vehicle_id'] ?? null,
                'budget_year' => $validated['budget_year'],
                'budget_month' => $validated['budget_month'],
            ],
            [
                'budget_amount' => $validated['budget_amount'],
                'created_by' => $request->user()->id,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Fuel budget saved.',
            'data' => $budget,
        ], 201);
    }

    // ── Internals ─────────────────────────────────────────────────

    private function validateEntry(Request $request): array
    {
        return $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'entry_datetime' => ['required', 'date'],
            'odometer_reading' => ['required', 'integer', 'min:0'],
            'fuel_type' => ['required', 'string', 'max:20'],
            'quantity_liters' => ['required', 'numeric', 'min:0.01'],
            'rate_per_liter' => ['required', 'numeric', 'min:0'],
            'station_name' => ['nullable', 'string', 'max:150'],
            'station_location' => ['nullable', 'string', 'max:200'],
            'invoice_path' => ['nullable', 'string', 'max:255'],
            'driver_id' => ['nullable', 'uuid'],
            'payment_method' => ['nullable', Rule::in(FuelEntry::PAYMENT_METHODS)],
        ]);
    }

    private function recordFuelExpense(FuelEntry $entry, string $userId): void
    {
        TransportExpense::updateOrCreate(
            [
                'tenant_id' => $entry->tenant_id,
                'source' => 'auto_fuel',
                'source_reference_id' => $entry->id,
            ],
            [
                'expense_type' => 'fuel',
                'vehicle_id' => $entry->vehicle_id,
                'driver_id' => $entry->driver_id,
                'expense_date' => $entry->entry_datetime->toDateString(),
                'amount' => $entry->total_cost,
                'description' => "Fuel: {$entry->quantity_liters} L @ ৳{$entry->rate_per_liter}" . ($entry->station_name ? " ({$entry->station_name})" : ''),
                'vendor' => $entry->station_name,
                'created_by' => $userId,
            ]
        );
    }

    private function notifyAnomaly($tenant, FuelEntry $entry, Vehicle $vehicle): void
    {
        $admins = \App\Models\User::where('tenant_id', $tenant->id)
            ->where('user_status', 'active')
            ->where('user_type', 'tenant_admin')
            ->pluck('id')
            ->all();

        $this->notifications->trigger($tenant->id, 'transport.fuel.anomaly', [
            'vehicle_name' => $vehicle->vehicle_name,
            'registration_number' => $vehicle->registration_number,
            'mileage_kmpl' => (string) $entry->mileage_kmpl,
            'expected_kmpl' => (string) $vehicle->expected_mileage_kmpl,
        ], ['user_ids' => $admins]);
    }
}
