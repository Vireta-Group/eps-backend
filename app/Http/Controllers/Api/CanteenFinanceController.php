<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CanteenDayEnd;
use App\Models\CanteenExpense;
use App\Models\CanteenGuestMeal;
use App\Models\CanteenPosSale;
use App\Models\CanteenPosSaleItem;
use App\Models\CanteenItem;
use App\Models\CanteenStockUsage;
use App\Models\CanteenVendorRentInvoice;
use App\Models\CanteenWallet;
use App\Models\CanteenWalletRecharge;
use App\Models\CanteenWalletTransaction;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

#[Group('Canteen Management')]
class CanteenFinanceController extends Controller
{
    // ── ১. Daily P&L ─────────────────────────────────────────────

    /**
     * Daily Income / Expense / Profit — doc format:
     * Cash + Wallet + Guest Meal + Vendor Rent | Raw Material + Salary + Utility + Wastage + Other।
     */
    public function dailyPnl(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $date = $request->query('date', today()->toDateString());

        $sales = CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereDate('created_at', $date)
            ->selectRaw("COALESCE(SUM(cash_paid - change_given), 0) as cash, COALESCE(SUM(wallet_paid), 0) as wallet, COUNT(*) as order_count")
            ->first();

        $guestIncome = (float) CanteenGuestMeal::where('tenant_id', $tenant->id)
            ->whereDate('meal_date', $date)
            ->where('payment_status', 'paid')
            ->sum('total_amount');

        // Vendor Rent (daily allocation) — মাসিক rent / 30
        $vendorRentMonthly = (float) CanteenVendorRentInvoice::where('tenant_id', $tenant->id)
            ->whereMonth('invoice_month', Carbon::parse($date)->month)
            ->whereYear('invoice_month', Carbon::parse($date)->year)
            ->whereIn('status', ['pending', 'paid', 'overdue'])
            ->sum('rent_amount');
        $vendorRentDaily = round($vendorRentMonthly / 30, 2);

        $totalIncome = round(((float) $sales->cash + (float) $sales->wallet + $guestIncome + $vendorRentDaily), 2);

        // Expenses — recipe-based raw material usage
        $rawMaterialUsed = (float) CanteenStockUsage::where('tenant_id', $tenant->id)
            ->whereDate('created_at', $date)
            ->sum('cost_at_usage');

        $expenses = CanteenExpense::where('tenant_id', $tenant->id)
            ->whereDate('expense_date', $date)
            ->selectRaw('category, COALESCE(SUM(amount), 0) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $staffSalary = (float) ($expenses['staff_salary'] ?? 0);
        $utility = (float) ($expenses['utility'] ?? 0);
        $wastage = (float) ($expenses['wastage'] ?? 0);
        $other = (float) ($expenses['other'] ?? 0) + (float) ($expenses['cleaning_sanitation'] ?? 0)
            + (float) ($expenses['equipment_maintenance'] ?? 0) + (float) ($expenses['packaging'] ?? 0);

        $totalExpense = round($rawMaterialUsed + $staffSalary + $utility + $wastage + $other, 2);

        $profit = round($totalIncome - $totalExpense, 2);
        $margin = $totalIncome > 0 ? round(($profit / $totalIncome) * 100, 2) : 0.0;

        return response()->json([
            'status' => 'success',
            'data' => [
                'date' => $date,
                'income' => [
                    'cash_sales' => (float) $sales->cash,
                    'wallet_sales' => (float) $sales->wallet,
                    'guest_meal' => $guestIncome,
                    'vendor_rent' => $vendorRentDaily,
                    'total' => $totalIncome,
                ],
                'expense' => [
                    'raw_material_used' => round($rawMaterialUsed, 2),
                    'staff_salary' => $staffSalary,
                    'utility' => $utility,
                    'wastage' => $wastage,
                    'other' => $other,
                    'total' => $totalExpense,
                ],
                'profit_loss' => $profit,
                'profit_margin_percent' => $margin,
                'order_count' => (int) $sales->order_count,
            ],
        ]);
    }

    /**
     * Daily Report — Item-wise sale, top/slow items, payment breakdown।
     */
    public function dailySalesReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $date = $request->query('date', today()->toDateString());

        $saleIds = CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereDate('created_at', $date)
            ->pluck('id');

        $itemWise = CanteenPosSaleItem::whereIn('pos_sale_id', $saleIds)
            ->join('canteen_items', 'canteen_items.id', '=', 'canteen_pos_sale_items.item_id')
            ->selectRaw('canteen_items.id, canteen_items.name_bn, canteen_items.name_en, SUM(canteen_pos_sale_items.quantity) as qty_sold, SUM(canteen_pos_sale_items.line_total) as amount')
            ->groupBy('canteen_items.id', 'canteen_items.name_bn', 'canteen_items.name_en')
            ->orderByDesc('qty_sold')
            ->get();

        $sales = CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereDate('created_at', $date)
            ->selectRaw("COALESCE(SUM(total_amount), 0) as total, COALESCE(SUM(wallet_paid), 0) as wallet, COALESCE(SUM(cash_paid - change_given), 0) as cash, COUNT(*) as orders")
            ->first();

        $topItems = $itemWise->take(10)->values();
        $slowItems = $itemWise->sortBy('qty_sold')->take(10)->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'date' => $date,
                'summary' => [
                    'total_sales' => (float) $sales->total,
                    'orders' => (int) $sales->orders,
                    'wallet' => (float) $sales->wallet,
                    'cash' => (float) $sales->cash,
                ],
                'item_wise' => $itemWise,
                'top_selling' => $topItems,
                'slow_moving' => $slowItems,
            ],
        ]);
    }

    // ── ২. Day End Process ───────────────────────────────────────

    /**
     * Day End — Cash Count (Closing Cash vs System), Discrepancy Record, Confirm।
     */
    public function storeDayEnd(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'day_date' => ['required', 'date', 'before_or_equal:today'],
            'cash_counted' => ['required', 'numeric', 'min:0'], // Closing Cash count
            'discrepancy_note' => ['nullable', 'string', 'max:500'],
        ]);

        $exists = CanteenDayEnd::where('tenant_id', $tenant->id)
            ->whereDate('day_date', $validated['day_date'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'Day-end already recorded for this date.',
            ], 422);
        }

        $date = $validated['day_date'];

        // System cash (cash sales - change)
        $sales = CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereDate('created_at', $date)
            ->selectRaw("COALESCE(SUM(cash_paid - change_given), 0) as cash, COALESCE(SUM(wallet_paid), 0) as wallet")
            ->first();

        $guestIncome = (float) CanteenGuestMeal::where('tenant_id', $tenant->id)
            ->whereDate('meal_date', $date)
            ->where('payment_status', 'paid')
            ->where('payment_method', 'cash')
            ->sum('total_amount');

        $walletSales = (float) $sales->wallet;
        $cashSales = (float) $sales->cash + $guestIncome;

        $vendorRentMonthly = (float) CanteenVendorRentInvoice::where('tenant_id', $tenant->id)
            ->whereMonth('invoice_month', Carbon::parse($date)->month)
            ->whereYear('invoice_month', Carbon::parse($date)->year)
            ->whereIn('status', ['pending', 'paid', 'overdue'])
            ->sum('rent_amount');
        $vendorRentDaily = round($vendorRentMonthly / 30, 2);

        $totalIncome = round($cashSales + $walletSales + $vendorRentDaily, 2);

        $rawMaterialUsed = (float) CanteenStockUsage::where('tenant_id', $tenant->id)
            ->whereDate('created_at', $date)
            ->sum('cost_at_usage');

        $expenses = CanteenExpense::where('tenant_id', $tenant->id)
            ->whereDate('expense_date', $date)
            ->selectRaw('category, COALESCE(SUM(amount), 0) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $staffSalary = (float) ($expenses['staff_salary'] ?? 0);
        $utility = (float) ($expenses['utility'] ?? 0);
        $wastage = (float) ($expenses['wastage'] ?? 0);
        $other = (float) ($expenses['other'] ?? 0) + (float) ($expenses['cleaning_sanitation'] ?? 0)
            + (float) ($expenses['equipment_maintenance'] ?? 0) + (float) ($expenses['packaging'] ?? 0);

        $totalExpense = round($rawMaterialUsed + $staffSalary + $utility + $wastage + $other, 2);
        $profit = round($totalIncome - $totalExpense, 2);
        $margin = $totalIncome > 0 ? round(($profit / $totalIncome) * 100, 2) : 0.0;

        $systemCash = round($cashSales, 2);
        $discrepancy = round((float) $validated['cash_counted'] - $systemCash, 2);

        $dayEnd = CanteenDayEnd::create([
            'tenant_id' => $tenant->id,
            'day_date' => $date,
            'cash_sales' => $cashSales,
            'wallet_sales' => $walletSales,
            'guest_meal_income' => $guestIncome,
            'vendor_rent_income' => $vendorRentDaily,
            'total_income' => $totalIncome,
            'raw_material_used' => round($rawMaterialUsed, 2),
            'staff_salary' => $staffSalary,
            'utility' => $utility,
            'wastage_cost' => $wastage,
            'other_expense' => $other,
            'total_expense' => $totalExpense,
            'profit_loss' => $profit,
            'profit_margin_percent' => $margin,
            'system_cash_total' => $systemCash,
            'cash_counted' => (float) $validated['cash_counted'],
            'cash_discrepancy' => $discrepancy,
            'discrepancy_note' => $validated['discrepancy_note'] ?? null,
            'status' => CanteenDayEnd::STATUS_CONFIRMED, // Day End Confirm
            'confirmed_by' => $request->user()->id,
            'confirmed_at' => now(),
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => $discrepancy != 0
                ? 'Day end confirmed — cash discrepancy recorded (৳' . number_format($discrepancy, 2) . ').'
                : 'Day end confirmed — cash balanced perfectly.',
            'data' => $dayEnd,
        ], 201);
    }

    public function indexDayEnds(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $dayEnds = CanteenDayEnd::where('tenant_id', $tenant->id)
            ->when($request->query('from_date'), fn ($q, $d) => $q->where('day_date', '>=', $d))
            ->when($request->query('to_date'), fn ($q, $d) => $q->where('day_date', '<=', $d))
            ->orderByDesc('day_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $dayEnds,
        ]);
    }

    // ── ৩. Expense Ledger ────────────────────────────────────────

    public function indexExpenses(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $expenses = CanteenExpense::where('tenant_id', $tenant->id)
            ->when($request->query('category'), fn ($q, $c) => $q->where('category', $c))
            ->when($request->query('from_date'), fn ($q, $d) => $q->where('expense_date', '>=', $d))
            ->when($request->query('to_date'), fn ($q, $d) => $q->where('expense_date', '<=', $d))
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
            'expense_date' => ['required', 'date', 'before_or_equal:today'],
            'category' => ['required', 'in:' . implode(',', CanteenExpense::CATEGORIES)],
            'amount' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:500'],
            'paid_to' => ['nullable', 'string', 'max:150'],
            'payment_method' => ['nullable', 'in:cash,bank_transfer,bkash,nagad'],
            'reference_no' => ['nullable', 'string', 'max:100'],
        ]);

        $expense = CanteenExpense::create($validated + [
            'tenant_id' => $tenant->id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Expense recorded.',
            'data' => $expense,
        ], 201);
    }

    // ── ৪. Item-wise Profit Margin + ABC Analysis ────────────────

    /**
     * প্রতিটি Item এর Margin — Selling vs Cost (recipe), High/Low/Loss marking।
     * Period-wise contribution + ABC Analysis।
     */
    public function itemMargins(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $from = $request->query('from_date', today()->startOfMonth()->toDateString());
        $to = $request->query('to_date', today()->toDateString());

        $saleIds = CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereBetween('created_at', [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()])
            ->pluck('id');

        $items = CanteenPosSaleItem::whereIn('pos_sale_id', $saleIds)
            ->join('canteen_items', 'canteen_items.id', '=', 'canteen_pos_sale_items.item_id')
            ->selectRaw('canteen_items.id, canteen_items.name_bn, canteen_items.name_en, SUM(canteen_pos_sale_items.quantity) as qty, SUM(canteen_pos_sale_items.line_total) as revenue, AVG(canteen_pos_sale_items.unit_price) as avg_price, AVG(canteen_items.cost_price) as avg_cost')
            ->groupBy('canteen_items.id', 'canteen_items.name_bn', 'canteen_items.name_en')
            ->get()
            ->map(function ($row) {
                $revenue = (float) $row->revenue;
                $cost = (float) $row->avg_cost * (int) $row->qty;
                $grossMargin = round($revenue - $cost, 2);
                $marginPercent = $revenue > 0 ? round(($grossMargin / $revenue) * 100, 2) : 0.0;

                return [
                    'item_id' => $row->id,
                    'name' => $row->name_bn,
                    'qty_sold' => (int) $row->qty,
                    'revenue' => $revenue,
                    'cost' => round($cost, 2),
                    'gross_margin' => $grossMargin,
                    'margin_percent' => $marginPercent,
                    // High Margin / Low Margin / Loss-making Item
                    'classification' => $grossMargin < 0 ? 'loss_making' : ($marginPercent >= 40 ? 'high_margin' : ($marginPercent < 15 ? 'low_margin' : 'normal')),
                ];
            });

        $totalRevenue = $items->sum('revenue');

        // ABC Analysis — cumulative revenue share: A=80%, B=95%, C=rest
        $sorted = $items->sortByDesc('revenue')->values();
        $cumulative = 0;

        $abc = $sorted->map(function ($item) use (&$cumulative, $totalRevenue) {
            $cumulative += $totalRevenue > 0 ? ($item['revenue'] / $totalRevenue) * 100 : 0;
            $item['cumulative_share'] = round($cumulative, 2);
            $item['abc_class'] = $cumulative <= 80 ? 'A' : ($cumulative <= 95 ? 'B' : 'C');

            return $item;
        });

        return response()->json([
            'status' => 'success',
            'data' => [
                'period' => ['from' => $from, 'to' => $to],
                'total_revenue' => round($totalRevenue, 2),
                'items' => $abc,
                'summary' => [
                    'high_margin' => $abc->where('classification', 'high_margin')->count(),
                    'low_margin' => $abc->where('classification', 'low_margin')->count(),
                    'loss_making' => $abc->where('classification', 'loss_making')->count(),
                    'abc_a' => $abc->where('abc_class', 'A')->count(),
                    'abc_b' => $abc->where('abc_class', 'B')->count(),
                    'abc_c' => $abc->where('abc_class', 'C')->count(),
                ],
                'revenue_share_pie' => $abc->take(10)->map(fn ($i) => ['name' => $i['name'], 'share' => $totalRevenue > 0 ? round($i['revenue'] / $totalRevenue * 100, 2) : 0]),
            ],
        ]);
    }

    // ── ৫. Annual P&L ────────────────────────────────────────────

    /**
     * Annual Income Statement + Month-wise Trend + Analytics।
     */
    public function annualPnl(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $year = (int) $request->query('year', today()->year);

        $months = collect(range(1, 12))->map(function ($month) use ($tenant, $year) {
            $monthStart = Carbon::create($year, $month, 1)->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();

            $sales = CanteenPosSale::where('tenant_id', $tenant->id)
                ->where('status', CanteenPosSale::STATUS_COMPLETED)
                ->whereBetween('created_at', [$monthStart, $monthEnd])
                ->selectRaw("COALESCE(SUM(total_amount), 0) as total, COALESCE(SUM(wallet_paid), 0) as wallet, COALESCE(SUM(cash_paid - change_given), 0) as cash")
                ->first();

            $guestIncome = (float) CanteenGuestMeal::where('tenant_id', $tenant->id)
                ->whereBetween('meal_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->where('payment_status', 'paid')
                ->sum('total_amount');

            $vendorRent = (float) CanteenVendorRentInvoice::where('tenant_id', $tenant->id)
                ->whereMonth('invoice_month', $month)
                ->whereYear('invoice_month', $year)
                ->whereIn('status', ['pending', 'paid', 'overdue'])
                ->sum('rent_amount');

            $rawMaterial = (float) CanteenStockUsage::where('tenant_id', $tenant->id)
                ->whereBetween('created_at', [$monthStart, $monthEnd])
                ->sum('cost_at_usage');

            $expenses = CanteenExpense::where('tenant_id', $tenant->id)
                ->whereBetween('expense_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->selectRaw('category, COALESCE(SUM(amount), 0) as total')
                ->groupBy('category')
                ->pluck('total', 'category');

            $income = round((float) $sales->total + $guestIncome + $vendorRent, 2);
            $expense = round($rawMaterial + (float) ($expenses['staff_salary'] ?? 0) + (float) ($expenses['utility'] ?? 0)
                + (float) ($expenses['wastage'] ?? 0) + (float) ($expenses['other'] ?? 0)
                + (float) ($expenses['cleaning_sanitation'] ?? 0) + (float) ($expenses['equipment_maintenance'] ?? 0)
                + (float) ($expenses['packaging'] ?? 0), 2);

            return [
                'month' => $monthStart->format('M'),
                'sales' => (float) $sales->total,
                'wallet_sales' => (float) $sales->wallet,
                'cash_sales' => (float) $sales->cash,
                'guest_meal' => $guestIncome,
                'vendor_rent' => $vendorRent,
                'income' => $income,
                'raw_material' => round($rawMaterial, 2),
                'staff_salary' => (float) ($expenses['staff_salary'] ?? 0),
                'utility' => (float) ($expenses['utility'] ?? 0),
                'wastage' => (float) ($expenses['wastage'] ?? 0),
                'other' => round(((float) ($expenses['other'] ?? 0) + (float) ($expenses['cleaning_sanitation'] ?? 0)
                    + (float) ($expenses['equipment_maintenance'] ?? 0) + (float) ($expenses['packaging'] ?? 0)), 2),
                'expense' => $expense,
                'profit' => round($income - $expense, 2),
            ];
        });

        $totalIncome = $months->sum('income');
        $totalExpense = $months->sum('expense');
        $netProfit = round($totalIncome - $totalExpense, 2);
        $margin = $totalIncome > 0 ? round(($netProfit / $totalIncome) * 100, 2) : 0.0;

        // Best/Worst month
        $bestMonth = $months->sortByDesc('profit')->first();
        $worstMonth = $months->sortBy('profit')->first();

        // Year over year
        $lastYearIncome = $this->yearIncome($tenant->id, $year - 1);
        $growth = $lastYearIncome > 0 ? round((($totalIncome - $lastYearIncome) / $lastYearIncome) * 100, 2) : null;

        // Wallet vs Cash usage trend
        $walletUsage = $months->sum('wallet_sales');
        $cashUsage = $months->sum('cash_sales');

        return response()->json([
            'status' => 'success',
            'data' => [
                'year' => $year,
                'annual_income' => round($totalIncome, 2),
                'annual_expense' => round($totalExpense, 2),
                'net_profit_loss' => $netProfit,
                'annual_margin_percent' => $margin,
                'months' => $months,
                'analytics' => [
                    'best_month' => $bestMonth ? ['month' => $bestMonth['month'], 'profit' => $bestMonth['profit']] : null,
                    'worst_month' => $worstMonth ? ['month' => $worstMonth['month'], 'profit' => $worstMonth['profit']] : null,
                    'yoy_growth_percent' => $growth,
                    'wallet_vs_cash' => [
                        'wallet' => round($walletUsage, 2),
                        'cash' => round($cashUsage, 2),
                        'wallet_percent' => ($walletUsage + $cashUsage) > 0 ? round($walletUsage / ($walletUsage + $cashUsage) * 100, 2) : 0,
                    ],
                ],
            ],
        ]);
    }

    // ── ৬. Dashboards (Sales / Wallet / Compliance) ──────────────

    /**
     * Sales Dashboard — today real-time + this week vs last + this month vs last।
     */
    public function salesDashboard(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $todayTotal = (float) CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereDate('created_at', today())
            ->sum('total_amount');

        $thisWeek = (float) CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()])
            ->sum('total_amount');

        $lastWeek = (float) CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereBetween('created_at', [now()->subWeek()->startOfWeek(), now()->subWeek()->endOfWeek()])
            ->sum('total_amount');

        $thisMonth = (float) CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->sum('total_amount');

        $lastMonth = (float) CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereMonth('created_at', now()->subMonth()->month)
            ->whereYear('created_at', now()->subMonth()->year)
            ->sum('total_amount');

        // Top 10 best selling (this month)
        $saleIds = CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->pluck('id');

        $topItems = CanteenPosSaleItem::whereIn('pos_sale_id', $saleIds)
            ->join('canteen_items', 'canteen_items.id', '=', 'canteen_pos_sale_items.item_id')
            ->selectRaw('canteen_items.name_bn, SUM(canteen_pos_sale_items.quantity) as qty, SUM(canteen_pos_sale_items.line_total) as revenue')
            ->groupBy('canteen_items.name_bn')
            ->orderByDesc('qty')
            ->limit(10)
            ->get();

        // Payment method distribution (this month)
        $paymentDist = CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->selectRaw('payment_method, COUNT(*) as count, SUM(wallet_paid) as wallet, SUM(cash_paid - change_given) as cash')
            ->groupBy('payment_method')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'today_sales' => round($todayTotal, 2),
                'this_week_vs_last' => [
                    'this_week' => round($thisWeek, 2),
                    'last_week' => round($lastWeek, 2),
                    'change_percent' => $lastWeek > 0 ? round(($thisWeek - $lastWeek) / $lastWeek * 100, 2) : null,
                ],
                'this_month_vs_last' => [
                    'this_month' => round($thisMonth, 2),
                    'last_month' => round($lastMonth, 2),
                    'change_percent' => $lastMonth > 0 ? round(($thisMonth - $lastMonth) / $lastMonth * 100, 2) : null,
                ],
                'top_10_items' => $topItems,
                'payment_method_distribution' => $paymentDist,
            ],
        ]);
    }

    /**
     * Wallet Dashboard — total balance, today's recharge/txn, low balance count।
     */
    public function walletDashboard(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $settings = CanteenWalletController::tenantSettings($tenant->id);
        $threshold = (float) $settings->low_balance_threshold;

        $wallets = CanteenWallet::where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->get();

        $todayRecharge = (float) CanteenWalletRecharge::where('tenant_id', $tenant->id)
            ->whereDate('created_at', today())
            ->sum('amount');

        $todayTxns = (int) CanteenWalletTransaction::where('tenant_id', $tenant->id)
            ->whereDate('created_at', today())
            ->count();

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_wallet_balance' => round($wallets->sum('balance'), 2),
                'active_wallets' => $wallets->count(),
                'today_recharge' => round($todayRecharge, 2),
                'today_wallet_transactions' => $todayTxns,
                'low_balance_students' => $wallets->filter(fn ($w) => (float) $w->balance <= $threshold && (float) $w->balance > 0)->count(),
                'zero_balance_students' => $wallets->filter(fn ($w) => (float) $w->balance <= 0)->count(),
            ],
        ]);
    }

    /**
     * Compliance Dashboard — hygiene inspection, vendor contract, document expiry।
     */
    public function complianceDashboard(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $contractStats = DB::table('canteen_vendor_contracts')
            ->where('tenant_id', $tenant->id)
            ->selectRaw("status, COUNT(*) as count")
            ->groupBy('status')
            ->pluck('count', 'status');

        $lastInspections = DB::table('canteen_hygiene_inspections')
            ->where('tenant_id', $tenant->id)
            ->whereDate('inspection_date', '>=', now()->subDays(90))
            ->selectRaw("contract_id, MAX(inspection_date) as last_date, AVG(total_score) as avg_score, SUM(CASE WHEN passed THEN 1 ELSE 0 END) as passed_count, COUNT(*) as total")
            ->groupBy('contract_id')
            ->get();

        // Expiring contracts (30 din)
        $expiring = DB::table('canteen_vendor_contracts')
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->whereDate('contract_end_date', '<=', now()->addDays(30))
            ->whereDate('contract_end_date', '>=', today())
            ->get(['vendor_name', 'contract_end_date']);

        return response()->json([
            'status' => 'success',
            'data' => [
                'vendor_contracts' => [
                    'active' => (int) ($contractStats['active'] ?? 0),
                    'expired' => (int) ($contractStats['expired'] ?? 0),
                    'terminated' => (int) ($contractStats['terminated'] ?? 0),
                    'expiring_30_days' => $expiring,
                ],
                'hygiene_inspections_90d' => $lastInspections,
            ],
        ]);
    }

    private function yearIncome(string $tenantId, int $year): float
    {
        $sales = (float) CanteenPosSale::where('tenant_id', $tenantId)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereYear('created_at', $year)
            ->sum('total_amount');

        $guest = (float) CanteenGuestMeal::where('tenant_id', $tenantId)
            ->whereYear('meal_date', $year)
            ->where('payment_status', 'paid')
            ->sum('total_amount');

        $rent = (float) CanteenVendorRentInvoice::where('tenant_id', $tenantId)
            ->whereYear('invoice_month', $year)
            ->whereIn('status', ['pending', 'paid', 'overdue'])
            ->sum('rent_amount');

        return round($sales + $guest + $rent, 2);
    }
}
