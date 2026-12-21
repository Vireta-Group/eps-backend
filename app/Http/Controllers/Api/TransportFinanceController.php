<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\StudentTransportAssignment;
use App\Models\TransportCharterTrip;
use App\Models\TransportExpense;
use App\Models\TransportRentInvoice;
use App\Models\TransportRoute;
use App\Models\TransportStopFee;
use App\Models\TransportTrip;
use App\Models\Vehicle;
use App\Models\VehicleDepreciationSetting;
use App\Models\VehicleRentContract;
use App\Services\Accounting\AccountingLedgerService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Transport Management', description: 'Vehicles, drivers, routes, trips, fuel, maintenance, and transport finance.', weight: 80)]
class TransportFinanceController extends Controller
{
    public function __construct(protected AccountingLedgerService $ledger)
    {
    }

    // ── Section 6: Charter Trip Income ────────────────────────────

    public function indexCharterTrips(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $trips = TransportCharterTrip::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('vehicle_id'), fn ($q, $id) => $q->where('vehicle_id', $id))
            ->with(['vehicle:id,vehicle_name,registration_number', 'driver:id,name_en,name_bn'])
            ->orderByDesc('trip_datetime')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $trips,
        ]);
    }

    /** Charter booking — vehicle availability check সহ। */
    public function storeCharterTrip(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'organization_name' => ['required', 'string', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:20'],
            'trip_datetime' => ['required', 'date'],
            'destination' => ['required', 'string', 'max:200'],
            'distance_km' => ['nullable', 'numeric', 'min:0'],
            'duration_hours' => ['nullable', 'numeric', 'min:0'],
            'driver_id' => ['nullable', 'uuid'],
            'vehicle_id' => ['required', 'uuid'],
            'agreed_amount' => ['required', 'numeric', 'min:0'],
            'advance_amount' => ['nullable', 'numeric', 'min:0'],
            'purpose' => ['nullable', Rule::in(TransportCharterTrip::PURPOSES)],
            'purpose_note' => ['nullable', 'string', 'max:255'],
            'agreement_path' => ['nullable', 'string', 'max:255'],
        ]);

        $vehicle = Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['vehicle_id'])->firstOrFail();

        if (in_array($vehicle->status, [Vehicle::STATUS_DISPOSED, Vehicle::STATUS_INACTIVE])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vehicle is not available for charter.',
            ], 422);
        }

        // Charter Trip এর আগে Vehicle Availability Check — একই day এ অন্য charter/conflict নয়
        $date = Carbon::parse($validated['trip_datetime'])->toDateString();

        $conflict = TransportCharterTrip::where('tenant_id', $tenant->id)
            ->where('vehicle_id', $vehicle->id)
            ->whereDate('trip_datetime', $date)
            ->whereIn('status', [TransportCharterTrip::STATUS_BOOKED, TransportCharterTrip::STATUS_CONFIRMED])
            ->exists();

        if ($conflict) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vehicle already has a charter booking on this date.',
            ], 422);
        }

        $advance = (float) ($validated['advance_amount'] ?? 0);
        $agreed = (float) $validated['agreed_amount'];

        $charter = TransportCharterTrip::create($validated + [
            'tenant_id' => $tenant->id,
            'charter_code' => 'CTR-' . now()->format('ymd') . '-' . strtoupper(Str::random(3)),
            'balance_amount' => round($agreed - $advance, 2),
            'payment_status' => $advance >= $agreed && $agreed > 0 ? 'paid' : ($advance > 0 ? 'partial' : 'unpaid'),
            'status' => TransportCharterTrip::STATUS_BOOKED,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Charter trip booked.',
            'data' => $charter,
        ], 201);
    }

    /** Charter confirm — সেই vehicle এ ঐ date এ school trip আটকে যাবে (conflict guard)। */
    public function confirmCharterTrip(Request $request, TransportCharterTrip $charter): JsonResponse
    {
        if ($charter->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($charter->status !== TransportCharterTrip::STATUS_BOOKED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a booked charter can be confirmed.',
            ], 422);
        }

        $tripDate = $charter->trip_datetime->toDateString();

        $schoolTrip = TransportTrip::where('tenant_id', $charter->tenant_id)
            ->where('vehicle_id', $charter->vehicle_id)
            ->whereDate('trip_date', $tripDate)
            ->whereIn('status', [TransportTrip::STATUS_PLANNED, TransportTrip::STATUS_IN_PROGRESS])
            ->exists();

        if ($schoolTrip) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vehicle has a school trip scheduled on this date — cancel or swap it first.',
            ], 422);
        }

        $charter->update(['status' => TransportCharterTrip::STATUS_CONFIRMED]);

        return response()->json([
            'status' => 'success',
            'message' => 'Charter confirmed. School trips will not be scheduled on this vehicle that day.',
            'data' => $charter->fresh(),
        ]);
    }

    /** Charter complete + payment — income record। */
    public function completeCharterTrip(Request $request, TransportCharterTrip $charter): JsonResponse
    {
        if ($charter->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if (! in_array($charter->status, [TransportCharterTrip::STATUS_BOOKED, TransportCharterTrip::STATUS_CONFIRMED])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Charter cannot be completed from its current status.',
            ], 422);
        }

        $validated = $request->validate([
            'payment_amount' => ['nullable', 'numeric', 'min:0'],
            'distance_km' => ['nullable', 'numeric', 'min:0'],
            'duration_hours' => ['nullable', 'numeric', 'min:0'],
        ]);

        $paidTotal = $charter->advance_amount + (float) ($validated['payment_amount'] ?? 0);
        $agreed = (float) $charter->agreed_amount;

        $charter->update([
            'status' => TransportCharterTrip::STATUS_COMPLETED,
            'distance_km' => $validated['distance_km'] ?? $charter->distance_km,
            'duration_hours' => $validated['duration_hours'] ?? $charter->duration_hours,
            'balance_amount' => round(max($agreed - $paidTotal, 0), 2),
            'payment_status' => $paidTotal >= $agreed ? 'paid' : ($paidTotal > 0 ? 'partial' : 'unpaid'),
        ]);

        $charter = $charter->fresh();
        $this->ledger->safeRecordTransportCharterTrip($charter);

        return response()->json([
            'status' => 'success',
            'message' => 'Charter completed. Income recorded.',
            'data' => $charter,
        ]);
    }

    public function cancelCharterTrip(Request $request, TransportCharterTrip $charter): JsonResponse
    {
        if ($charter->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $charter->update(['status' => TransportCharterTrip::STATUS_CANCELLED]);

        return response()->json([
            'status' => 'success',
            'message' => 'Charter cancelled.',
            'data' => $charter->fresh(),
        ]);
    }

    // ── Section 6: Vehicle Rent Income ────────────────────────────

    public function indexRentContracts(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $contracts = VehicleRentContract::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->with('vehicle:id,vehicle_name,registration_number')
            ->orderByDesc('rent_start_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $contracts,
        ]);
    }

    public function storeRentContract(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'renter_name' => ['required', 'string', 'max:150'],
            'renter_phone' => ['nullable', 'string', 'max:20'],
            'renter_address' => ['nullable', 'string'],
            'vehicle_id' => ['required', 'uuid'],
            'rent_start_date' => ['required', 'date'],
            'rent_end_date' => ['required', 'date', 'after:rent_start_date'],
            'monthly_rent_amount' => ['required', 'numeric', 'min:0'],
            'security_deposit' => ['nullable', 'numeric', 'min:0'],
            'agreement_path' => ['nullable', 'string', 'max:255'],
            'payment_day' => ['nullable', 'integer', 'between:1,28'],
        ]);

        $vehicle = Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['vehicle_id'])->firstOrFail();

        // Rent হলে সেই vehicle এর চলমান rent নয়
        $activeRent = VehicleRentContract::where('vehicle_id', $vehicle->id)
            ->where('status', VehicleRentContract::STATUS_ACTIVE)
            ->whereDate('rent_end_date', '>=', $validated['rent_start_date'])
            ->exists();

        if ($activeRent) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vehicle already has an active rent contract.',
            ], 422);
        }

        $contract = VehicleRentContract::create($validated + [
            'tenant_id' => $tenant->id,
            'contract_number' => 'RNT-' . now()->format('ymd') . '-' . strtoupper(Str::random(3)),
            'payment_day' => $validated['payment_day'] ?? 1,
            'status' => VehicleRentContract::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Rent contract created. Monthly invoices will auto-generate on day ' . $contract->payment_day . '.',
            'data' => $contract,
        ], 201);
    }

    public function endRentContract(Request $request, VehicleRentContract $contract): JsonResponse
    {
        if ($contract->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $contract->update([
            'status' => VehicleRentContract::STATUS_ENDED,
            'rent_end_date' => today()->toDateString(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Rent contract ended.',
            'data' => $contract->fresh(),
        ]);
    }

    public function indexRentInvoices(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $invoices = TransportRentInvoice::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('contract_id'), fn ($q, $id) => $q->where('contract_id', $id))
            ->with(['contract:id,contract_number,renter_name,vehicle_id', 'contract.vehicle:id,vehicle_name,registration_number'])
            ->orderByDesc('invoice_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $invoices,
        ]);
    }

    /** Rent invoice payment — Payment হলে Income Record হবে। */
    public function payRentInvoice(Request $request, TransportRentInvoice $invoice): JsonResponse
    {
        if ($invoice->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($invoice->status === TransportRentInvoice::STATUS_PAID) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invoice is already paid.',
            ], 422);
        }

        $validated = $request->validate([
            'payment_method' => ['required', Rule::in(['cash', 'bank_transfer', 'bkash'])],
        ]);

        $invoice->update([
            'status' => TransportRentInvoice::STATUS_PAID,
            'paid_amount' => $invoice->amount,
            'paid_at' => now(),
            'payment_method' => $validated['payment_method'],
        ]);

        $this->ledger->safeRecordTransportRentInvoice($invoice->fresh());

        return response()->json([
            'status' => 'success',
            'message' => 'Rent invoice paid. Income recorded.',
            'data' => $invoice->fresh(),
        ]);
    }

    // ── Section 7: Expense Ledger ─────────────────────────────────

    public function indexExpenses(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $expenses = TransportExpense::where('tenant_id', $tenant->id)
            ->when($request->query('expense_type'), fn ($q, $t) => $q->where('expense_type', $t))
            ->when($request->query('vehicle_id'), fn ($q, $id) => $q->where('vehicle_id', $id))
            ->when($request->query('from') && $request->query('to'), fn ($q) => $q->whereBetween('expense_date', [$request->query('from'), $request->query('to')]))
            ->with(['vehicle:id,vehicle_name,registration_number', 'route:id,route_name,route_code', 'driver:id,name_en,name_bn'])
            ->orderByDesc('expense_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $expenses,
        ]);
    }

    public function storeExpense(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'expense_type' => ['required', Rule::in(TransportExpense::EXPENSE_TYPES)],
            'custom_category' => ['required_if:expense_type,custom', 'nullable', 'string', 'max:100'],
            'vehicle_id' => ['nullable', 'uuid'],
            'route_id' => ['nullable', 'uuid'],
            'driver_id' => ['nullable', 'uuid'],
            'expense_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string'],
            'vendor' => ['nullable', 'string', 'max:150'],
            'receipt_path' => ['nullable', 'string', 'max:255'],
            'deduct_from_driver' => ['nullable', 'boolean'],
        ]);

        if ($validated['vehicle_id'] ?? null) {
            Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['vehicle_id'])->firstOrFail();
        }

        if ($validated['route_id'] ?? null) {
            TransportRoute::where('tenant_id', $tenant->id)->where('id', $validated['route_id'])->firstOrFail();
        }

        if ($validated['driver_id'] ?? null) {
            Driver::where('tenant_id', $tenant->id)->where('id', $validated['driver_id'])->firstOrFail();
        }

        $expense = TransportExpense::create($validated + [
            'tenant_id' => $tenant->id,
            'source' => 'manual',
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Transport expense recorded.',
            'data' => $expense,
        ], 201);
    }

    public function deleteExpense(Request $request, TransportExpense $expense): JsonResponse
    {
        if ($expense->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($expense->source !== 'manual') {
            return response()->json([
                'status' => 'error',
                'message' => 'Auto-generated expense (fuel/maintenance/salary) must be deleted from its source module.',
            ], 422);
        }

        $expense->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Expense deleted.',
        ]);
    }

    // ── Section 8: Depreciation Settings ──────────────────────────

    public function indexDepreciation(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $settings = VehicleDepreciationSetting::where('tenant_id', $tenant->id)
            ->with('vehicle:id,vehicle_name,registration_number,purchase_price,current_market_value,ownership_type')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $settings,
        ]);
    }

    public function storeDepreciation(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'method' => ['required', Rule::in([VehicleDepreciationSetting::METHOD_STRAIGHT_LINE, VehicleDepreciationSetting::METHOD_REDUCING_BALANCE])],
            'useful_life_years' => ['required_if:method,straight_line', 'nullable', 'integer', 'min:1', 'max:50'],
            'salvage_value' => ['nullable', 'numeric', 'min:0'],
            'depreciation_rate' => ['required_if:method,reducing_balance', 'nullable', 'numeric', 'min:0.01', 'max:100'],
        ]);

        $vehicle = Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['vehicle_id'])->firstOrFail();

        if ($vehicle->ownership_type !== 'owned') {
            return response()->json([
                'status' => 'error',
                'message' => 'Depreciation applies to owned vehicles only.',
            ], 422);
        }

        $setting = VehicleDepreciationSetting::updateOrCreate(
            ['vehicle_id' => $vehicle->id],
            $validated + [
                'tenant_id' => $tenant->id,
                'created_by' => $request->user()->id,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Depreciation setting saved. Monthly expense auto-records via transport:process-depreciation.',
            'data' => $setting,
        ], 201);
    }

    // ── Section 8: P&L Reports ────────────────────────────────────

    /** Daily P&L — student fee daily allocation + charter vs আজকের expense। */
    public function dailyPnl(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $date = $request->query('date', today()->toDateString());

        $monthFee = $this->monthlyStudentFeeIncome($tenant->id);
        $workingDays = $this->workingDaysOfMonth(Carbon::parse($date));
        $dailyFeeAllocation = $workingDays > 0 ? round($monthFee / $workingDays, 2) : 0;

        $charterIncome = (float) TransportCharterTrip::where('tenant_id', $tenant->id)
            ->where('status', TransportCharterTrip::STATUS_COMPLETED)
            ->whereDate('trip_datetime', $date)
            ->sum('agreed_amount');

        $expensesByType = TransportExpense::where('tenant_id', $tenant->id)
            ->whereDate('expense_date', $date)
            ->selectRaw('expense_type, SUM(amount) as total')
            ->groupBy('expense_type')
            ->pluck('total', 'expense_type');

        $totalExpense = round((float) $expensesByType->sum(), 2);
        $totalIncome = round($dailyFeeAllocation + $charterIncome, 2);

        return response()->json([
            'status' => 'success',
            'data' => [
                'date' => $date,
                'income' => [
                    'student_fee_daily_allocation' => $dailyFeeAllocation,
                    'charter_income' => round($charterIncome, 2),
                    'total' => $totalIncome,
                ],
                'expense' => $expensesByType->map(fn ($t) => round((float) $t, 2)),
                'total_expense' => $totalExpense,
                'net_pnl' => round($totalIncome - $totalExpense, 2),
            ],
        ]);
    }

    /** Monthly P&L — route-wise fee breakdown + expense category + margin। */
    public function monthlyPnl(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $year = (int) ($request->query('year') ?? now()->year);
        $month = (int) ($request->query('month') ?? now()->month);

        // Route-wise student fee
        $routeFees = StudentTransportAssignment::where('tenant_id', $tenant->id)
            ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
            ->join('transport_routes', 'transport_routes.id', '=', 'student_transport_assignments.route_id')
            ->join('transport_stop_fees', 'transport_stop_fees.stop_id', '=', 'student_transport_assignments.stop_id')
            ->selectRaw("transport_routes.route_name, SUM(CASE WHEN student_transport_assignments.direction = 'both' THEN transport_stop_fees.two_way_fee ELSE transport_stop_fees.one_way_fee END) as fee_total, COUNT(*) as students")
            ->groupBy('transport_routes.route_name')
            ->get();

        $feeIncome = round((float) $routeFees->sum('fee_total'), 2);

        $charterIncome = round((float) TransportCharterTrip::where('tenant_id', $tenant->id)
            ->where('status', TransportCharterTrip::STATUS_COMPLETED)
            ->whereYear('trip_datetime', $year)
            ->whereMonth('trip_datetime', $month)
            ->sum('agreed_amount'), 2);

        $rentIncome = round((float) TransportRentInvoice::where('tenant_id', $tenant->id)
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->sum('amount'), 2);

        $expensesByType = TransportExpense::where('tenant_id', $tenant->id)
            ->whereYear('expense_date', $year)
            ->whereMonth('expense_date', $month)
            ->selectRaw('expense_type, SUM(amount) as total')
            ->groupBy('expense_type')
            ->pluck('total', 'expense_type')
            ->map(fn ($t) => round((float) $t, 2));

        $totalIncome = round($feeIncome + $charterIncome + $rentIncome, 2);
        $totalExpense = round((float) $expensesByType->sum(), 2);
        $net = round($totalIncome - $totalExpense, 2);

        return response()->json([
            'status' => 'success',
            'data' => [
                'period' => ['year' => $year, 'month' => $month],
                'income' => [
                    'student_fee_by_route' => $routeFees,
                    'total_student_fee' => $feeIncome,
                    'charter_income' => $charterIncome,
                    'vehicle_rent_income' => $rentIncome,
                    'total' => $totalIncome,
                ],
                'expense' => $expensesByType,
                'total_expense' => $totalExpense,
                'net_pnl' => $net,
                'pnl_margin_percent' => $totalIncome > 0 ? round($net / $totalIncome * 100, 2) : null,
            ],
        ]);
    }

    /** Annual P&L — ১২ মাসের consolidated + best/worst month। */
    public function annualPnl(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $year = (int) ($request->query('year') ?? now()->year);

        $months = [];

        for ($m = 1; $m <= 12; $m++) {
            $fee = $this->monthlyStudentFeeIncome($tenant->id);

            $charter = (float) TransportCharterTrip::where('tenant_id', $tenant->id)
                ->where('status', TransportCharterTrip::STATUS_COMPLETED)
                ->whereYear('trip_datetime', $year)
                ->whereMonth('trip_datetime', $m)
                ->sum('agreed_amount');

            $rent = (float) TransportRentInvoice::where('tenant_id', $tenant->id)
                ->where('period_year', $year)
                ->where('period_month', $m)
                ->sum('amount');

            $expense = (float) TransportExpense::where('tenant_id', $tenant->id)
                ->whereYear('expense_date', $year)
                ->whereMonth('expense_date', $m)
                ->sum('amount');

            $months[] = [
                'month' => $m,
                'income' => round($fee + $charter + $rent, 2),
                'expense' => round($expense, 2),
                'net' => round($fee + $charter + $rent - $expense, 2),
            ];
        }

        $best = collect($months)->sortByDesc('net')->first();
        $worst = collect($months)->sortBy('net')->first();

        return response()->json([
            'status' => 'success',
            'data' => [
                'year' => $year,
                'months' => $months,
                'total_income' => round(collect($months)->sum('income'), 2),
                'total_expense' => round(collect($months)->sum('expense'), 2),
                'net_pnl' => round(collect($months)->sum('net'), 2),
                'best_month' => $best,
                'worst_month' => $worst,
            ],
        ]);
    }

    /** Vehicle-wise P&L + ROI + loss-making vehicle চিহ্নিত। */
    public function vehiclePnl(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $year = (int) ($request->query('year') ?? now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;

        $vehicles = Vehicle::where('tenant_id', $tenant->id)->get(['id', 'vehicle_name', 'registration_number', 'ownership_type', 'purchase_price']);

        $report = $vehicles->map(function ($vehicle) use ($tenant, $year, $month) {
            $expenseQuery = TransportExpense::where('tenant_id', $tenant->id)
                ->where('vehicle_id', $vehicle->id);

            $charterQuery = TransportCharterTrip::where('tenant_id', $tenant->id)
                ->where('vehicle_id', $vehicle->id)
                ->where('status', TransportCharterTrip::STATUS_COMPLETED);

            $rentQuery = TransportRentInvoice::where('tenant_id', $tenant->id)
                ->whereHas('contract', fn ($q) => $q->where('vehicle_id', $vehicle->id));

            if ($month !== null) {
                $expenseQuery->whereYear('expense_date', $year)->whereMonth('expense_date', $month);
                $charterQuery->whereYear('trip_datetime', $year)->whereMonth('trip_datetime', $month);
                $rentQuery->where('period_year', $year)->where('period_month', $month);
            } else {
                $expenseQuery->whereYear('expense_date', $year);
                $charterQuery->whereYear('trip_datetime', $year);
                $rentQuery->where('period_year', $year);
            }

            // Student fee — vehicle এর active route এর student দের
            $routeIds = \App\Models\VehicleRouteAssignment::where('vehicle_id', $vehicle->id)
                ->where('status', 'active')
                ->pluck('route_id');

            $studentFee = $routeIds->isNotEmpty()
                ? $this->routeFeeIncome($tenant->id, $routeIds->all())
                : 0;

            $charterIncome = (float) $charterQuery->sum('agreed_amount');
            $rentIncome = (float) $rentQuery->sum('amount');
            $expense = (float) $expenseQuery->sum('amount');

            $income = round($studentFee + $charterIncome + $rentIncome, 2);
            $net = round($income - $expense, 2);

            return [
                'vehicle' => $vehicle->only(['id', 'vehicle_name', 'registration_number', 'ownership_type']),
                'income' => [
                    'student_fee' => round($studentFee, 2),
                    'charter' => round($charterIncome, 2),
                    'rent' => round($rentIncome, 2),
                    'total' => $income,
                ],
                'total_expense' => round($expense, 2),
                'net_pnl' => $net,
                'roi_percent' => ($vehicle->ownership_type === 'owned' && $vehicle->purchase_price > 0)
                    ? round($net / (float) $vehicle->purchase_price * 100, 2)
                    : null,
                'loss_making' => $net < 0,
            ];
        })->sortByDesc('net_pnl')->values();

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    /** Route-wise P&L + profitability ranking। */
    public function routePnl(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $year = (int) ($request->query('year') ?? now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;

        $routes = TransportRoute::where('tenant_id', $tenant->id)->get(['id', 'route_name', 'route_code']);

        // Total salary expense — student share অনুযায়ী proportionate allocate
        $salaryQuery = TransportExpense::where('tenant_id', $tenant->id)
            ->whereIn('expense_type', ['driver_salary', 'helper_salary']);

        if ($month !== null) {
            $salaryQuery->whereYear('expense_date', $year)->whereMonth('expense_date', $month);
        } else {
            $salaryQuery->whereYear('expense_date', $year);
        }

        $totalSalary = (float) $salaryQuery->sum('amount');
        $totalStudents = StudentTransportAssignment::where('tenant_id', $tenant->id)
            ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
            ->count();

        $report = $routes->map(function ($route) use ($tenant, $year, $month, $totalSalary, $totalStudents) {
            $income = $this->routeFeeIncome($tenant->id, [$route->id]);

            $expenseQuery = TransportExpense::where('tenant_id', $tenant->id)
                ->where('route_id', $route->id);

            if ($month !== null) {
                $expenseQuery->whereYear('expense_date', $year)->whereMonth('expense_date', $month);
            } else {
                $expenseQuery->whereYear('expense_date', $year);
            }

            $directExpense = (float) $expenseQuery->sum('amount');

            // Proportionate salary allocation (student share)
            $students = StudentTransportAssignment::where('route_id', $route->id)
                ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
                ->count();

            $allocatedSalary = $totalStudents > 0 ? round($totalSalary * ($students / $totalStudents), 2) : 0;

            $totalExpense = round($directExpense + $allocatedSalary, 2);

            return [
                'route' => $route->only(['id', 'route_name', 'route_code']),
                'active_students' => $students,
                'income' => round($income, 2),
                'direct_expense' => round($directExpense, 2),
                'allocated_salary' => $allocatedSalary,
                'total_expense' => $totalExpense,
                'net_pnl' => round($income - $totalExpense, 2),
                'action_needed' => ($income - $totalExpense) < 0,
            ];
        })->sortByDesc('net_pnl')->values();

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    /** P&L Dashboard — current month overview + KPI + ৬ মাস trend + vehicle comparison। */
    public function pnlDashboard(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $fee = $this->monthlyStudentFeeIncome($tenant->id);
        $charter = round((float) TransportCharterTrip::where('tenant_id', $tenant->id)
            ->where('status', TransportCharterTrip::STATUS_COMPLETED)
            ->whereMonth('trip_datetime', now()->month)
            ->whereYear('trip_datetime', now()->year)
            ->sum('agreed_amount'), 2);

        $rent = round((float) TransportRentInvoice::where('tenant_id', $tenant->id)
            ->where('period_year', now()->year)
            ->where('period_month', now()->month)
            ->sum('amount'), 2);

        $expense = round((float) TransportExpense::where('tenant_id', $tenant->id)
            ->whereMonth('expense_date', now()->month)
            ->whereYear('expense_date', now()->year)
            ->sum('amount'), 2);

        $activeStudents = StudentTransportAssignment::where('tenant_id', $tenant->id)
            ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
            ->count();

        // ৬ মাস trend
        $trend = [];

        for ($i = 5; $i >= 0; $i--) {
            $m = now()->subMonths($i);

            $mIncome = round((float) TransportCharterTrip::where('tenant_id', $tenant->id)
                ->where('status', TransportCharterTrip::STATUS_COMPLETED)
                ->whereYear('trip_datetime', $m->year)
                ->whereMonth('trip_datetime', $m->month)
                ->sum('agreed_amount'), 2)
                + round((float) TransportRentInvoice::where('tenant_id', $tenant->id)
                ->where('period_year', $m->year)
                ->where('period_month', $m->month)
                ->sum('amount'), 2);

            $mExpense = round((float) TransportExpense::where('tenant_id', $tenant->id)
                ->whereYear('expense_date', $m->year)
                ->whereMonth('expense_date', $m->month)
                ->sum('amount'), 2);

            $trend[] = [
                'month' => $m->format('Y-m'),
                'income' => $mIncome,
                'expense' => $mExpense,
            ];
        }

        // KPI — cost per student, cost per km
        $kmThisMonth = (float) TransportTrip::where('tenant_id', $tenant->id)
            ->where('status', TransportTrip::STATUS_COMPLETED)
            ->whereMonth('trip_date', now()->month)
            ->whereYear('trip_date', now()->year)
            ->sum('total_distance_km');

        $income = round($fee + $charter + $rent, 2);

        return response()->json([
            'status' => 'success',
            'data' => [
                'current_month' => [
                    'income' => $income,
                    'expense' => $expense,
                    'net_pnl' => round($income - $expense, 2),
                    'margin_percent' => $income > 0 ? round(($income - $expense) / $income * 100, 2) : null,
                ],
                'kpi' => [
                    'active_students' => $activeStudents,
                    'cost_per_student_per_month' => $activeStudents > 0 ? round($expense / $activeStudents, 2) : null,
                    'cost_per_km' => $kmThisMonth > 0 ? round($expense / $kmThisMonth, 2) : null,
                    'km_traveled' => round($kmThisMonth, 2),
                ],
                'trend_6_months' => $trend,
            ],
        ]);
    }

    // ── Internals ─────────────────────────────────────────────────

    /** মাসিক expected student fee income (active assignment × stop fee)। */
    private function monthlyStudentFeeIncome(string $tenantId): float
    {
        return (float) StudentTransportAssignment::where('tenant_id', $tenantId)
            ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
            ->join('transport_stop_fees', 'transport_stop_fees.stop_id', '=', 'student_transport_assignments.stop_id')
            ->selectRaw("SUM(CASE WHEN student_transport_assignments.direction = 'both' THEN transport_stop_fees.two_way_fee ELSE transport_stop_fees.one_way_fee END) as total")
            ->value('total') ?? 0.0;
    }

    private function routeFeeIncome(string $tenantId, array $routeIds): float
    {
        return (float) StudentTransportAssignment::where('tenant_id', $tenantId)
            ->whereIn('route_id', $routeIds)
            ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
            ->join('transport_stop_fees', 'transport_stop_fees.stop_id', '=', 'student_transport_assignments.stop_id')
            ->selectRaw("SUM(CASE WHEN student_transport_assignments.direction = 'both' THEN transport_stop_fees.two_way_fee ELSE transport_stop_fees.one_way_fee END) as total")
            ->value('total') ?? 0.0;
    }

    /** মাসের working days (Friday বাদে — BD convention)। */
    private function workingDaysOfMonth(Carbon $date): int
    {
        $days = 0;

        for ($d = 1; $d <= $date->daysInMonth; $d++) {
            $day = Carbon::create($date->year, $date->month, $d);

            if ($day->dayOfWeek !== Carbon::FRIDAY) {
                $days++;
            }
        }

        return $days;
    }
}
