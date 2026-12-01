<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeePayment;
use App\Models\FeeRefund;
use App\Models\FeeWaiver;
use App\Models\StudentFeeBill;
use App\Models\BillItem;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

#[Group('Fee Management', description: 'Fee collection, outstanding, discount, and financial reports.', weight: 77)]
class FeeReportController extends Controller
{
    /**
     * Fee collection report: daily/monthly, by category, method, class.
     */
    public function collection(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'report_type' => ['nullable', 'in:daily,monthly'],
        ]);

        $from = Carbon::parse($validated['from'] ?? now()->startOfMonth());
        $to = Carbon::parse($validated['to'] ?? now());

        $payments = FeePayment::where('tenant_id', $tenant->id)
            ->where('status', FeePayment::STATUS_CONFIRMED)
            ->whereBetween('paid_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->with('student.currentAcademic.schoolClass:id,class_name')
            ->get();

        // Daily / Monthly breakdown
        $format = ($validated['report_type'] ?? 'daily') === 'monthly' ? 'Y-m' : 'Y-m-d';
        $periodBreakdown = $payments->groupBy(fn ($p) => optional($p->paid_at ?? $p->created_at)->format($format))
            ->map(fn ($group, $period) => [
                'period' => $period,
                'count' => $group->count(),
                'amount' => round((float) $group->sum('amount'), 2),
            ])
            ->values()
            ->sortBy('period')
            ->values();

        // Fee category breakdown (via bill items of allocations)
        $paymentIds = $payments->pluck('id');
        $categoryRows = DB::table('payment_allocations as pa')
            ->join('bill_items as bi', 'bi.bill_id', '=', 'pa.bill_id')
            ->leftJoin('fee_heads as fh', 'fh.id', '=', 'bi.fee_head_id')
            ->selectRaw("COALESCE(fh.head_name, bi.description, 'Other') as category, SUM(pa.amount) as amount")
            ->whereIn('pa.payment_id', $paymentIds)
            ->groupBy('category')
            ->get();

        // Payment method breakdown
        $methodBreakdown = $payments->groupBy('payment_method')
            ->map(fn ($group, $method) => [
                'method' => $method,
                'count' => $group->count(),
                'amount' => round((float) $group->sum('amount'), 2),
            ])
            ->values();

        // Class-wise collection (via student's current class)
        $classBreakdown = $payments->groupBy(fn ($p) => $p->student?->currentAcademic?->schoolClass?->class_name ?? 'Unassigned')
            ->map(function ($group, $class) {
                return [
                    'class' => $class,
                    'collected' => round((float) $group->sum('amount'), 2),
                    'transactions' => $group->count(),
                ];
            })
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
                'total_collected' => round((float) $payments->sum('amount'), 2),
                'total_transactions' => $payments->count(),
                'period_breakdown' => $periodBreakdown,
                'by_category' => $categoryRows,
                'by_method' => $methodBreakdown,
                'by_class' => $classBreakdown,
            ],
        ]);
    }

    /**
     * Outstanding report: class/section-wise, student-wise detail, aging, high priority list.
     */
    public function outstanding(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'min_due' => ['nullable', 'numeric', 'min:0'],
        ]);

        $bills = StudentFeeBill::where('tenant_id', $tenant->id)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->when($validated['class_id'] ?? null, fn ($q) => $q->where('school_class_id', $validated['class_id']))
            ->when($validated['section_id'] ?? null, fn ($q) => $q->where('school_section_id', $validated['section_id']))
            ->with(['student:id,tenant_id,student_id,name_en,name_bn,mobile', 'schoolClass:id,class_name', 'schoolSection:id,section_name'])
            ->get();

        $minDue = (float) ($validated['min_due'] ?? 0);

        // Class & section-wise outstanding
        $classWise = $bills->groupBy(fn ($b) => $b->schoolClass?->class_name ?? 'Unassigned')
            ->map(fn ($group, $class) => [
                'class' => $class,
                'students' => $group->unique('student_id')->count(),
                'outstanding' => round((float) $group->sum('due_amount'), 2),
            ])
            ->values()
            ->sortByDesc('outstanding')
            ->values();

        // Student-wise detail (filtered by min due)
        $studentWise = $bills->groupBy('student_id')
            ->map(function ($group) {
                $student = $group->first()->student;

                return [
                    'student' => [
                        'id' => $student?->id,
                        'student_id' => $student?->student_id,
                        'name_en' => $student?->name_en,
                        'name_bn' => $student?->name_bn,
                        'mobile' => $student?->mobile,
                    ],
                    'class' => $group->first()->schoolClass?->class_name,
                    'section' => $group->first()->schoolSection?->section_name,
                    'months_overdue' => $group->count(),
                    'total_outstanding' => round((float) $group->sum('due_amount'), 2),
                    'bills' => $group->map(fn ($b) => [
                        'bill_number' => $b->bill_number,
                        'month' => $b->bill_month.'/'.$b->bill_year,
                        'due_amount' => (float) $b->due_amount,
                        'due_date' => $b->due_date?->toDateString(),
                        'days_overdue' => $b->due_date ? Carbon::today()->diffInDays(Carbon::parse($b->due_date)) : 0,
                    ]),
                ];
            })
            ->filter(fn ($s) => $s['total_outstanding'] >= $minDue)
            ->sortByDesc('total_outstanding')
            ->values();

        // Month-wise aging analysis
        $agingByMonth = $bills->groupBy(fn ($b) => $b->bill_year.'-'.str_pad($b->bill_month, 2, '0', STR_PAD_LEFT))
            ->map(fn ($group, $month) => [
                'month' => $month,
                'count' => $group->count(),
                'outstanding' => round((float) $group->sum('due_amount'), 2),
            ])
            ->values()
            ->sortBy('month')
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_outstanding' => round((float) $bills->sum('due_amount'), 2),
                'total_students' => $studentWise->count(),
                'class_wise' => $classWise,
                'student_wise' => $studentWise,
                'aging_by_month' => $agingByMonth,
                'high_priority' => $studentWise->take(20), // High Priority Collection List
            ],
        ]);
    }

    /**
     * Discount & waiver report: scholarship summary, discount totals, waiver history, revenue impact.
     */
    public function discounts(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = $validated['from'] ?? null;
        $to = $validated['to'] ?? null;

        $bills = StudentFeeBill::where('tenant_id', $tenant->id)
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to));

        $totalDiscount = (clone $bills)->sum('discount_amount');
        $totalBilled = (clone $bills)->sum('subtotal');

        $scholarshipSummary = DB::table('student_scholarships as ss')
            ->join('scholarships as s', 's.id', '=', 'ss.scholarship_id')
            ->where('ss.tenant_id', $tenant->id)
            ->where('ss.status', 'active')
            ->groupBy('s.scholarship_name', 's.discount_type', 's.discount_value')
            ->selectRaw('s.scholarship_name, s.discount_type, s.discount_value, COUNT(*) as beneficiaries')
            ->get();

        $discountByCategory = DB::table('student_discounts')
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->groupBy('discount_category')
            ->selectRaw('discount_category, COUNT(*) as count')
            ->get();

        $waiverHistory = FeeWaiver::where('tenant_id', $tenant->id)
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->with('student:id,student_id,name_en,name_bn')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_discount_amount' => round((float) $totalDiscount, 2),
                'total_billed_before_discount' => round((float) $totalBilled, 2),
                'revenue_impact' => $totalBilled > 0
                    ? round((float) $totalDiscount / (float) $totalBilled * 100, 2).'%'
                    : '0%',
                'scholarship_summary' => $scholarshipSummary,
                'discount_by_category' => $discountByCategory,
                'waiver_history' => $waiverHistory,
            ],
        ]);
    }

    /**
     * Financial summary: expected vs actual, efficiency, refunds, fines, YTD.
     */
    public function financialSummary(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'year' => ['nullable', 'integer'],
        ]);

        $year = $validated['year'] ?? now()->year;
        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->endOfDay();

        // Monthly expected vs actual
        $monthly = [];
        for ($m = 1; $m <= 12; $m++) {
            $expected = (float) StudentFeeBill::where('tenant_id', $tenant->id)
                ->where('bill_year', $year)
                ->where('bill_month', $m)
                ->sum('total_amount');

            $actual = (float) FeePayment::where('tenant_id', $tenant->id)
                ->where('status', FeePayment::STATUS_CONFIRMED)
                ->whereYear('paid_at', $year)
                ->whereMonth('paid_at', $m)
                ->sum('amount');

            $monthly[] = [
                'month' => $m,
                'expected' => round($expected, 2),
                'actual' => round($actual, 2),
                'efficiency' => $expected > 0 ? round($actual / $expected * 100, 2) : 0,
            ];
        }

        $totalExpected = round((float) StudentFeeBill::where('tenant_id', $tenant->id)->where('bill_year', $year)->sum('total_amount'), 2);
        $totalActual = round((float) FeePayment::where('tenant_id', $tenant->id)->where('status', FeePayment::STATUS_CONFIRMED)->whereYear('paid_at', $year)->sum('amount'), 2);

        $refundSummary = [
            'total_refunded' => round((float) FeeRefund::where('tenant_id', $tenant->id)->where('status', FeeRefund::STATUS_PAID)->whereYear('paid_at', $year)->sum('net_amount'), 2),
            'count' => FeeRefund::where('tenant_id', $tenant->id)->where('status', FeeRefund::STATUS_PAID)->whereYear('paid_at', $year)->count(),
        ];

        $fineSummary = [
            'total_fine_billed' => round((float) StudentFeeBill::where('tenant_id', $tenant->id)->where('bill_year', $year)->sum('fine_amount'), 2),
            'total_fine_collected' => round((float) BillItem::where('tenant_id', $tenant->id)->where('item_type', BillItem::TYPE_FINE)->whereHas('bill', fn ($q) => $q->where('tenant_id', $tenant->id)->where('bill_year', $year))->sum('paid_amount'), 2),
        ];

        return response()->json([
            'status' => 'success',
            'data' => [
                'year' => $year,
                'monthly' => $monthly,
                'year_to_date' => [
                    'expected' => $totalExpected,
                    'actual' => $totalActual,
                    'collection_efficiency' => $totalExpected > 0 ? round($totalActual / $totalExpected * 100, 2) : 0,
                ],
                'refund_summary' => $refundSummary,
                'fine_summary' => $fineSummary,
            ],
        ]);
    }
}
