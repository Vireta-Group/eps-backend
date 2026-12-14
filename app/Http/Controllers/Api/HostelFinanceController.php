<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HostelAllocation;
use App\Models\HostelBuilding;
use App\Models\HostelExpense;
use App\Models\HostelRepairCost;
use App\Models\HostelUtilityBill;
use App\Models\StudentFeeProfile;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Hostel Management', description: 'Hostel buildings, rooms, beds, admission, attendance, visitors, discipline, maintenance, and finance.', weight: 90)]
class HostelFinanceController extends Controller
{
    // ── Utility Bills ─────────────────────────────────────────────

    /**
     * Utility bill record — electricity meter reading
     * (opening/closing → units → amount), auto expense ledger।
     */
    public function storeUtilityBill(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'building_id' => ['nullable', 'uuid'],
            'utility_type' => ['required', Rule::in(HostelUtilityBill::UTILITY_TYPES)],
            'bill_year' => ['required', 'integer', 'min:2020'],
            'bill_month' => ['required', 'integer', 'between:1,12'],
            'opening_reading' => ['nullable', 'numeric', 'min:0'],
            'closing_reading' => ['nullable', 'numeric', 'min:0', 'gte:opening_reading'],
            'rate_per_unit' => ['nullable', 'numeric', 'min:0'],
            'amount' => ['required_without:units_consumed', 'nullable', 'numeric', 'min:0'],
            'units_consumed' => ['nullable', 'numeric', 'min:0'],
            'invoice_path' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validated['building_id'] ?? null) {
            HostelBuilding::where('tenant_id', $tenant->id)->where('id', $validated['building_id'])->firstOrFail();
        }

        // Electricity হলে units auto-calc + amount auto-calc
        $units = $validated['units_consumed'] ?? null;

        if ($validated['utility_type'] === 'electricity'
            && isset($validated['opening_reading'], $validated['closing_reading'])
            && $units === null) {
            $units = round($validated['closing_reading'] - $validated['opening_reading'], 2);
        }

        $amount = $validated['amount'] ?? null;

        if ($units !== null && isset($validated['rate_per_unit']) && $amount === null) {
            $amount = round($units * $validated['rate_per_unit'], 2);
        }

        if ($amount === null) {
            return response()->json([
                'status' => 'error',
                'message' => 'Either amount or (units + rate) is required.',
            ], 422);
        }

        // Per-head allocation
        $residents = HostelAllocation::where('tenant_id', $tenant->id)
            ->when($validated['building_id'] ?? null, fn ($q, $id) => $q->where('building_id', $id))
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->count();

        $perHead = $residents > 0 ? round($amount / $residents, 2) : null;

        $bill = HostelUtilityBill::create($validated + [
            'tenant_id' => $tenant->id,
            'units_consumed' => $units,
            'amount' => $amount,
            'per_head_allocation' => $perHead,
            'status' => HostelUtilityBill::STATUS_PENDING,
            'created_by' => $request->user()->id,
        ]);

        // Utility expense স্বয়ংক্রিয়ভাবে ledger এ
        HostelExpense::create([
            'tenant_id' => $tenant->id,
            'expense_type' => $validated['utility_type'],
            'building_id' => $validated['building_id'] ?? null,
            'expense_date' => now()->setDate($validated['bill_year'], $validated['bill_month'], 1)->endOfMonth()->toDateString(),
            'amount' => $amount,
            'description' => ucfirst($validated['utility_type']) . ' bill — ' . $validated['bill_year'] . '-' . str_pad((string) $validated['bill_month'], 2, '0', STR_PAD_LEFT),
            'invoice_path' => $validated['invoice_path'] ?? null,
            'source' => 'auto_utility',
            'source_reference_id' => $bill->id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Utility bill recorded. Expense auto-added to hostel ledger.',
            'per_head_allocation' => $perHead,
            'residents' => $residents,
            'data' => $bill,
        ], 201);
    }

    public function payUtilityBill(Request $request, HostelUtilityBill $bill): JsonResponse
    {
        if ($bill->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($bill->status !== HostelUtilityBill::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Bill is already paid.',
            ], 422);
        }

        $validated = $request->validate([
            'payment_method' => ['required', 'string', 'max:20'],
        ]);

        $bill->update([
            'status' => HostelUtilityBill::STATUS_PAID,
            'payment_method' => $validated['payment_method'],
            'paid_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Utility bill paid.',
            'data' => $bill->fresh(),
        ]);
    }

    public function indexUtilityBills(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $bills = HostelUtilityBill::where('tenant_id', $tenant->id)
            ->when($request->query('utility_type'), fn ($q, $t) => $q->where('utility_type', $t))
            ->when($request->query('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->query('year'), fn ($q, $y) => $q->where('bill_year', $y))
            ->with('building:id,building_name,building_code')
            ->orderByDesc('bill_year')
            ->orderByDesc('bill_month')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $bills,
        ]);
    }

    // ── Expense Ledger ────────────────────────────────────────────

    public function indexExpenses(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $expenses = HostelExpense::where('tenant_id', $tenant->id)
            ->when($request->query('expense_type'), fn ($q, $t) => $q->where('expense_type', $t))
            ->when($request->query('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->query('from') && $request->query('to'), fn ($q) => $q->whereBetween('expense_date', [$request->query('from'), $request->query('to')]))
            ->with(['building:id,building_name', 'floor:id,floor_name'])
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
            'expense_type' => ['required', Rule::in(HostelExpense::EXPENSE_TYPES)],
            'custom_category' => ['required_if:expense_type,custom', 'nullable', 'string', 'max:100'],
            'building_id' => ['nullable', 'uuid'],
            'floor_id' => ['nullable', 'uuid'],
            'expense_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string'],
            'vendor' => ['nullable', 'string', 'max:150'],
            'invoice_path' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['nullable', 'string', 'max:20'],
        ]);

        if ($validated['building_id'] ?? null) {
            HostelBuilding::where('tenant_id', $tenant->id)->where('id', $validated['building_id'])->firstOrFail();
        }

        $expense = HostelExpense::create($validated + [
            'tenant_id' => $tenant->id,
            'source' => 'manual',
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Hostel expense recorded.',
            'data' => $expense,
        ], 201);
    }

    public function deleteExpense(Request $request, HostelExpense $expense): JsonResponse
    {
        if ($expense->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($expense->source !== 'manual') {
            return response()->json([
                'status' => 'error',
                'message' => 'Auto-generated expense (utility/repair) must be deleted from its source.',
            ], 422);
        }

        $expense->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Expense deleted.',
        ]);
    }

    // ── Hostel P&L ────────────────────────────────────────────────

    /**
     * Monthly P&L — income (room rent + utility fee + damage recovery) vs
     * expense (সব category) + building-wise breakdown।
     */
    public function monthlyPnl(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $year = (int) ($request->query('year') ?? now()->year);
        $month = (int) ($request->query('month') ?? now()->month);

        // Income — active residents × room type fee (building-wise)
        $incomeByBuilding = HostelAllocation::where('tenant_id', $tenant->id)
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->join('hostel_rooms', 'hostel_rooms.id', '=', 'hostel_allocations.room_id')
            ->leftJoin('hostel_room_types', 'hostel_room_types.id', '=', 'hostel_rooms.room_type_id')
            ->join('hostel_buildings', 'hostel_buildings.id', '=', 'hostel_allocations.building_id')
            ->selectRaw('hostel_buildings.building_name, COUNT(*) as residents, SUM(COALESCE(hostel_room_types.monthly_fee, 0)) as room_rent')
            ->groupBy('hostel_buildings.building_name')
            ->get();

        $roomRent = round((float) $incomeByBuilding->sum('room_rent'), 2);

        // Meal fee students (fee module এর profile থেকে)
        $mealStudents = StudentFeeProfile::where('tenant_id', $tenant->id)
            ->whereIn('meal_plan', ['full_board', 'half_board', 'lunch_only'])
            ->count();

        // Utility fee recovery (per-head × residents)
        $residents = HostelAllocation::where('tenant_id', $tenant->id)
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->count();

        $utilityFee = round((float) HostelUtilityBill::where('tenant_id', $tenant->id)
            ->where('bill_year', $year)
            ->where('bill_month', $month)
            ->sum('per_head_allocation') * $residents, 2);

        // Damage fee recovery
        $damageRecovery = round((float) HostelRepairCost::where('tenant_id', $tenant->id)
            ->where('paid_by', 'student')
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->sum('total_cost'), 2);

        $expensesByType = HostelExpense::where('tenant_id', $tenant->id)
            ->whereYear('expense_date', $year)
            ->whereMonth('expense_date', $month)
            ->selectRaw('expense_type, SUM(amount) as total')
            ->groupBy('expense_type')
            ->pluck('total', 'expense_type')
            ->map(fn ($t) => round((float) $t, 2));

        $totalIncome = round($roomRent + $utilityFee + $damageRecovery, 2);
        $totalExpense = round((float) $expensesByType->sum(), 2);
        $net = round($totalIncome - $totalExpense, 2);

        return response()->json([
            'status' => 'success',
            'data' => [
                'period' => ['year' => $year, 'month' => $month],
                'income' => [
                    'room_rent_by_building' => $incomeByBuilding->map(fn ($b) => [
                        'building' => $b->building_name,
                        'residents' => (int) $b->residents,
                        'room_rent' => round((float) $b->room_rent, 2),
                    ]),
                    'room_rent_total' => $roomRent,
                    'meal_students' => $mealStudents,
                    'utility_fee' => $utilityFee,
                    'damage_recovery' => $damageRecovery,
                    'total' => $totalIncome,
                ],
                'expense' => $expensesByType,
                'total_expense' => $totalExpense,
                'net_pnl' => $net,
                'margin_percent' => $totalIncome > 0 ? round($net / $totalIncome * 100, 2) : null,
            ],
        ]);
    }

    /** Building-wise P&L (year)। */
    public function buildingPnl(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $year = (int) ($request->query('year') ?? now()->year);

        $buildings = HostelBuilding::where('tenant_id', $tenant->id)->get(['id', 'building_name', 'building_code']);

        $report = $buildings->map(function ($building) use ($tenant, $year) {
            $income = (float) HostelAllocation::where('tenant_id', $tenant->id)
                ->where('building_id', $building->id)
                ->where('status', 'active')
                ->join('hostel_rooms', 'hostel_rooms.id', '=', 'hostel_allocations.room_id')
                ->leftJoin('hostel_room_types', 'hostel_room_types.id', '=', 'hostel_rooms.room_type_id')
                ->sum(DB::raw('COALESCE(hostel_room_types.monthly_fee, 0)'));

            $expense = (float) HostelExpense::where('tenant_id', $tenant->id)
                ->where('building_id', $building->id)
                ->whereYear('expense_date', $year)
                ->sum('amount');

            return [
                'building' => $building->only(['id', 'building_name', 'building_code']),
                'income' => round($income, 2),
                'expense' => round($expense, 2),
                'net_pnl' => round($income - $expense, 2),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => [
                'year' => $year,
                'buildings' => $report,
                'total_income' => round(collect($report)->sum('income'), 2),
                'total_expense' => round(collect($report)->sum('expense'), 2),
                'net_pnl' => round(collect($report)->sum('net_pnl'), 2),
            ],
        ]);
    }

    /** Utility cost trend (month-wise, type-wise)। */
    public function utilityTrend(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $year = (int) ($request->query('year') ?? now()->year);

        $trend = HostelUtilityBill::where('tenant_id', $tenant->id)
            ->where('bill_year', $year)
            ->selectRaw('bill_month, utility_type, SUM(amount) as total, AVG(units_consumed) as avg_units')
            ->groupBy('bill_month', 'utility_type')
            ->get()
            ->groupBy('bill_month')
            ->map(fn ($group, $month) => [
                'month' => (int) $month,
                'by_type' => $group->pluck('total', 'utility_type')->map(fn ($t) => round((float) $t, 2)),
                'total' => round((float) $group->sum('total'), 2),
            ])
            ->sortBy('month')
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => ['year' => $year, 'trend' => $trend],
        ]);
    }
}
