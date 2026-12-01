<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillItem;
use App\Models\Student;
use App\Models\StudentFeeBill;
use App\Services\Fee\BillGenerationService;
use App\Services\Fee\LateFineService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

#[Group('Fee Management', description: 'Monthly bill generation, management, and aging.', weight: 72)]
class FeeBillController extends Controller
{
    public function __construct(
        private BillGenerationService $generator,
        private LateFineService $fines
    ) {
    }

    /**
     * List bills with filters (month/year/status/class/student).
     */
    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'year' => ['nullable', 'integer'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'status' => ['nullable', 'in:draft,issued,partially_paid,paid,cancelled'],
            'student_id' => ['nullable', 'uuid'],
            'class_id' => ['nullable', 'uuid'],
            'overdue' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = StudentFeeBill::where('tenant_id', $tenant->id)
            ->with([
                'student:id,tenant_id,student_id,name_en,name_bn,photo_url',
                'schoolClass:id,class_name',
                'schoolSection:id,section_name',
            ]);

        if ($validated['year'] ?? null) {
            $query->where('bill_year', $validated['year']);
        }

        if ($validated['month'] ?? null) {
            $query->where('bill_month', $validated['month']);
        }

        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }

        if ($validated['student_id'] ?? null) {
            $query->where('student_id', $validated['student_id']);
        }

        if ($validated['class_id'] ?? null) {
            $query->where('school_class_id', $validated['class_id']);
        }

        if ($validated['overdue'] ?? false) {
            $query->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
                ->whereDate('due_date', '<', Carbon::today());
        }

        $bills = $query->orderByDesc('bill_year')
            ->orderByDesc('bill_month')
            ->orderBy('bill_number')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $bills,
        ]);
    }

    public function show(Request $request, StudentFeeBill $bill): JsonResponse
    {
        if ($bill->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        // Real-time current fine (Parent Dashboard এ Current Fine দেখাবে)
        $currentFine = $this->fines->currentFine($bill);

        return response()->json([
            'status' => 'success',
            'data' => $bill->load([
                'student:id,tenant_id,student_id,name_en,name_bn',
                'schoolClass:id,class_name',
                'schoolSection:id,section_name',
                'items.feeHead:id,head_code,head_name,head_type',
            ]),
            'meta' => [
                'current_fine' => $currentFine,
                'fine_growing' => $currentFine > (float) $bill->fine_amount,
            ],
        ]);
    }

    /**
     * Preview bills for a month before generation (Generation এর আগে Preview).
     */
    public function generatePreview(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'year' => ['required', 'integer'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $preview = $this->generator->previewBills($tenant->id, $validated['year'], $validated['month']);

        $bills = $preview['bills']->map(function ($data) {
            return [
                'student' => [
                    'id' => $data['student']->id,
                    'student_id' => $data['student']->student_id,
                    'name_en' => $data['student']->name_en,
                    'name_bn' => $data['student']->name_bn,
                ],
                'bill_items' => collect($data['bill_items'])->map(fn ($i) => [
                    'description' => $i['description'],
                    'amount' => $i['amount'],
                    'discount_amount' => $i['discount_amount'],
                    'is_prorated' => $i['is_prorated'],
                ]),
                'subtotal' => $data['subtotal'],
                'discount_amount' => $data['discount_amount'],
                'carry_forward_amount' => $data['carry_forward_amount'],
                'total_amount' => $data['total_amount'],
                'due_date' => $data['due_date']->toDateString(),
                'is_prorated' => $data['is_prorated'],
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_students' => $preview['count'],
                'total_amount' => round($preview['bills']->sum(fn ($b) => $b['total_amount']), 2),
                'bills' => $bills,
                'failed' => $preview['failures'],
            ],
        ]);
    }

    /**
     * Generate bills for a month (Manual Generate যেকোনো সময়; auto via scheduler).
     */
    public function generate(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'year' => ['required', 'integer'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['uuid'],
        ]);

        $result = $this->generator->generateBills(
            $tenant->id,
            $validated['year'],
            $validated['month'],
            $request->user()->id,
            $validated['student_ids'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'message' => $result['generated'].' bill(s) generated. Notifications queued.',
            'data' => $result,
        ]);
    }

    /**
     * Add an extra item to a bill (Library Fine Manual Add, custom adjustments).
     */
    public function addBillItem(Request $request, StudentFeeBill $bill): JsonResponse
    {
        if ($bill->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($bill->is_locked) {
            return response()->json([
                'status' => 'error',
                'message' => 'Bill is locked and cannot be edited.',
            ], 422);
        }

        $validated = $request->validate([
            'fee_head_id' => ['nullable', 'uuid'],
            'description' => ['required', 'string', 'max:200'],
            'amount' => ['required', 'numeric', 'min:0'],
        ]);

        $item = BillItem::create([
            'tenant_id' => $bill->tenant_id,
            'bill_id' => $bill->id,
            'fee_head_id' => $validated['fee_head_id'] ?? null,
            'description' => $validated['description'],
            'item_type' => BillItem::TYPE_FEE,
            'amount' => $validated['amount'],
            'created_by' => $request->user()->id,
        ]);

        $this->recalculateBillTotals($bill);

        return response()->json([
            'status' => 'success',
            'message' => 'Bill item added.',
            'data' => $bill->fresh()->items,
        ], 201);
    }

    /**
     * Edit a bill item (Bill তৈরির পরে Edit করা যাবে — Admin).
     */
    public function updateBillItem(Request $request, StudentFeeBill $bill, BillItem $item): JsonResponse
    {
        if ($bill->tenant_id !== $request->user()->tenant->id || $item->bill_id !== $bill->id) {
            abort(404);
        }

        if ($bill->is_locked) {
            return response()->json([
                'status' => 'error',
                'message' => 'Bill is locked and cannot be edited.',
            ], 422);
        }

        $validated = $request->validate([
            'description' => ['sometimes', 'string', 'max:200'],
            'amount' => ['sometimes', 'numeric', 'min:0'],
            'discount_amount' => ['sometimes', 'numeric', 'min:0'],
        ]);

        $item->update($validated);
        $this->recalculateBillTotals($bill);

        return response()->json([
            'status' => 'success',
            'message' => 'Bill item updated.',
            'data' => $bill->fresh(),
        ]);
    }

    public function deleteBillItem(Request $request, StudentFeeBill $bill, BillItem $item): JsonResponse
    {
        if ($bill->tenant_id !== $request->user()->tenant->id || $item->bill_id !== $bill->id) {
            abort(404);
        }

        if ($bill->is_locked) {
            return response()->json([
                'status' => 'error',
                'message' => 'Bill is locked and cannot be edited.',
            ], 422);
        }

        if ((float) $item->paid_amount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Item has payments applied and cannot be deleted.',
            ], 422);
        }

        $item->delete();
        $this->recalculateBillTotals($bill);

        return response()->json([
            'status' => 'success',
            'message' => 'Bill item removed.',
            'data' => $bill->fresh(),
        ]);
    }

    /**
     * Lock a bill (Lock এর পরে Edit বন্ধ).
     */
    public function lockBill(Request $request, StudentFeeBill $bill): JsonResponse
    {
        if ($bill->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $bill->update([
            'is_locked' => true,
            'locked_by' => $request->user()->id,
            'locked_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Bill locked. Editing disabled.',
            'data' => $bill->fresh(),
        ]);
    }

    public function unlockBill(Request $request, StudentFeeBill $bill): JsonResponse
    {
        if ($bill->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $bill->update([
            'is_locked' => false,
            'locked_by' => null,
            'locked_at' => null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Bill unlocked.',
            'data' => $bill->fresh(),
        ]);
    }

    public function cancelBill(Request $request, StudentFeeBill $bill): JsonResponse
    {
        if ($bill->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ((float) $bill->paid_amount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Bill has payments applied. Cancel the payments first.',
            ], 422);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string'],
        ]);

        $bill->update([
            'status' => StudentFeeBill::STATUS_CANCELLED,
            'cancelled_reason' => $validated['reason'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Bill cancelled.',
            'data' => $bill->fresh(),
        ]);
    }

    /**
     * Student search for counter payment (Student ID / Roll / Name / Parent Mobile).
     */
    public function searchStudents(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        $q = $validated['q'];

        $students = Student::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->where(function ($query) use ($q) {
                $query->where('student_id', 'like', "%{$q}%")
                    ->orWhere('name_en', 'like', "%{$q}%")
                    ->orWhere('name_bn', 'like', "%{$q}%")
                    ->orWhere('mobile', 'like', "%{$q}%");
            })
            ->with(['currentAcademic.schoolClass:id,class_name', 'currentAcademic.schoolSection:id,section_name'])
            ->limit(20)
            ->get();

        // Include due bills per student
        $data = $students->map(function ($student) {
            $dueBills = StudentFeeBill::where('student_id', $student->id)
                ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
                ->orderBy('bill_year')
                ->orderBy('bill_month')
                ->get(['id', 'bill_number', 'bill_month', 'bill_year', 'total_amount', 'paid_amount', 'due_amount', 'due_date', 'status']);

            return [
                'id' => $student->id,
                'student_id' => $student->student_id,
                'name_en' => $student->name_en,
                'name_bn' => $student->name_bn,
                'roll_number' => $student->roll_number,
                'class' => $student->currentAcademic?->schoolClass?->class_name,
                'section' => $student->currentAcademic?->schoolSection?->section_name,
                'mobile' => $student->mobile,
                'total_due' => round((float) $dueBills->sum('due_amount'), 2),
                'due_bills' => $dueBills,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * Aging report: 0-30 / 31-60 / 61-90 / 90+ days buckets with export data.
     */
    public function agingReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $today = Carbon::today();

        $bills = StudentFeeBill::where('tenant_id', $tenant->id)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->whereDate('due_date', '<', $today)
            ->with('student:id,student_id,name_en,name_bn', 'schoolClass:id,class_name')
            ->get();

        $buckets = [
            ['label' => '0-30 days (সাধারণ বকেয়া)', 'min' => 0, 'max' => 30, 'count' => 0, 'amount' => 0.0, 'level' => 'normal'],
            ['label' => '31-60 days (প্রথম সতর্কতা)', 'min' => 31, 'max' => 60, 'count' => 0, 'amount' => 0.0, 'level' => 'warning_1'],
            ['label' => '61-90 days (দ্বিতীয় সতর্কতা)', 'min' => 61, 'max' => 90, 'count' => 0, 'amount' => 0.0, 'level' => 'warning_2'],
            ['label' => '90+ days (Critical বকেয়া)', 'min' => 91, 'max' => PHP_INT_MAX, 'count' => 0, 'amount' => 0.0, 'level' => 'critical'],
        ];

        $studentTotals = [];

        foreach ($bills as $bill) {
            $days = $today->diffInDays(Carbon::parse($bill->due_date));

            foreach ($buckets as &$bucket) {
                if ($days >= $bucket['min'] && $days <= $bucket['max']) {
                    $bucket['count']++;
                    $bucket['amount'] = round($bucket['amount'] + (float) $bill->due_amount, 2);

                    $sid = $bill->student_id;
                    $studentTotals[$sid] ??= [
                        'student' => $bill->student,
                        'class' => $bill->schoolClass?->class_name,
                        'total_due' => 0.0,
                        'oldest_overdue_days' => 0,
                    ];
                    $studentTotals[$sid]['total_due'] = round($studentTotals[$sid]['total_due'] + (float) $bill->due_amount, 2);
                    $studentTotals[$sid]['oldest_overdue_days'] = max($studentTotals[$sid]['oldest_overdue_days'], $days);

                    break;
                }
            }
        }

        // High priority collection list (90+ oldest first)
        $highPriority = collect($studentTotals)
            ->filter(fn ($s) => $s['oldest_overdue_days'] > 90)
            ->sortByDesc('oldest_overdue_days')
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'buckets' => $buckets,
                'total_outstanding' => round((float) $bills->sum('due_amount'), 2),
                'student_wise' => array_values($studentTotals),
                'high_priority_list' => $highPriority,
                'export_formats' => ['excel', 'pdf', 'csv'],
            ],
        ]);
    }

    protected function recalculateBillTotals(StudentFeeBill $bill): void
    {
        $items = $bill->items()->get();
        $subtotal = (float) $items->where('item_type', '!=', BillItem::TYPE_FINE)->sum('amount');
        $discount = (float) $items->sum('discount_amount');
        $carry = (float) $items->where('item_type', BillItem::TYPE_CARRY_FORWARD)->sum('amount');
        $fine = (float) $items->where('item_type', BillItem::TYPE_FINE)->sum('amount');

        $bill->subtotal = round($subtotal, 2);
        $bill->discount_amount = round($discount, 2);
        $bill->carry_forward_amount = round($carry, 2);
        $bill->fine_amount = round($fine, 2);
        $bill->total_amount = round($subtotal - $discount + $carry + $fine, 2);
        $bill->due_amount = round(max((float) $bill->total_amount - (float) $bill->paid_amount, 0), 2);
        $bill->status = $bill->due_amount <= 0 && $bill->total_amount > 0
            ? StudentFeeBill::STATUS_PAID
            : ($bill->paid_amount > 0 ? StudentFeeBill::STATUS_PARTIALLY_PAID : $bill->status);
        $bill->save();
    }
}
