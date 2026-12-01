<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\BillItem;
use App\Models\FeeHead;
use App\Models\FeeSetting;
use App\Models\FeeStructure;
use App\Models\FeeStructureItem;
use App\Models\Student;
use App\Models\StudentFeeBill;
use App\Models\StudentFeeProfile;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

#[Group('Fee Management', description: 'Fee structures, rates, discounts, bills, payments, fines, refunds, blocks, and reports.', weight: 70)]
class FeeStructureController extends Controller
{
    // ── Fee Structures (Academic Year অনুযায়ী, Draft → Publish) ───────────

    public function indexStructures(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $structures = FeeStructure::where('tenant_id', $tenant->id)
            ->with('academicYear:id,year_name')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $structures,
        ]);
    }

    public function storeStructure(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'academic_year_id' => ['required', 'uuid'],
            'structure_name' => ['required', 'string', 'max:100'],
            'structure_name_bn' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'copy_from_structure_id' => ['nullable', 'uuid'],
        ]);

        $year = AcademicYear::where('tenant_id', $tenant->id)
            ->where('id', $validated['academic_year_id'])
            ->firstOrFail();

        $structure = DB::transaction(function () use ($tenant, $validated, $request) {
            $structure = FeeStructure::create([
                'tenant_id' => $tenant->id,
                'academic_year_id' => $validated['academic_year_id'],
                'structure_name' => $validated['structure_name'],
                'structure_name_bn' => $validated['structure_name_bn'] ?? null,
                'description' => $validated['description'] ?? null,
                'status' => FeeStructure::STATUS_DRAFT,
                'copied_from_id' => $validated['copy_from_structure_id'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            // Copy previous year structure (নতুন Year এ আগের Structure Copy)
            if ($validated['copy_from_structure_id'] ?? null) {
                $source = FeeStructure::where('tenant_id', $tenant->id)
                    ->where('id', $validated['copy_from_structure_id'])
                    ->first();

                if ($source) {
                    foreach ($source->items as $item) {
                        FeeStructureItem::create([
                            'tenant_id' => $tenant->id,
                            'fee_structure_id' => $structure->id,
                            'fee_head_id' => $item->fee_head_id,
                            'school_class_id' => $item->school_class_id,
                            'school_section_id' => $item->school_section_id,
                            'shift' => $item->shift,
                            'room_type' => $item->room_type,
                            'meal_plan' => $item->meal_plan,
                            'exam_type_id' => $item->exam_type_id,
                            'amount' => $item->amount,
                            'note' => $item->note,
                            'created_by' => $request->user()->id,
                        ]);
                    }
                }
            }

            return $structure;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Fee structure created as draft.',
            'data' => $structure->fresh(['items']),
        ], 201);
    }

    public function showStructure(Request $request, FeeStructure $structure): JsonResponse
    {
        if ($structure->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $structure->load(['academicYear:id,year_name', 'items.feeHead', 'items.schoolClass:id,class_name', 'items.schoolSection:id,section_name']),
        ]);
    }

    public function updateStructure(Request $request, FeeStructure $structure): JsonResponse
    {
        if ($structure->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($structure->status === FeeStructure::STATUS_PUBLISHED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Published structure cannot be edited directly. Create a new draft with mid-year effective-date changes.',
            ], 422);
        }

        $validated = $request->validate([
            'structure_name' => ['sometimes', 'required', 'string', 'max:100'],
            'structure_name_bn' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
        ]);

        $structure->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Fee structure updated.',
            'data' => $structure->fresh(),
        ]);
    }

    public function publishStructure(Request $request, FeeStructure $structure): JsonResponse
    {
        if ($structure->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($structure->status !== FeeStructure::STATUS_DRAFT) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only draft structures can be published.',
            ], 422);
        }

        // একটি Academic Year এ একটি Active Structure থাকবে
        $already = FeeStructure::where('tenant_id', $structure->tenant_id)
            ->where('academic_year_id', $structure->academic_year_id)
            ->where('status', FeeStructure::STATUS_PUBLISHED)
            ->where('id', '!=', $structure->id)
            ->exists();

        if ($already) {
            return response()->json([
                'status' => 'error',
                'message' => 'A published structure already exists for this academic year. Archive it first.',
            ], 422);
        }

        if ($structure->items()->count() === 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Structure has no fee items. Add rates before publishing.',
            ], 422);
        }

        $structure->update([
            'status' => FeeStructure::STATUS_PUBLISHED,
            'published_at' => now(),
            'published_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Fee structure published. Bills can now be generated.',
            'data' => $structure->fresh(),
        ]);
    }

    public function archiveStructure(Request $request, FeeStructure $structure): JsonResponse
    {
        if ($structure->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $structure->update(['status' => FeeStructure::STATUS_ARCHIVED]);

        return response()->json([
            'status' => 'success',
            'message' => 'Fee structure archived. Historical fee data remains read-only accessible.',
            'data' => $structure->fresh(),
        ]);
    }

    // ── Fee Heads (fee categories) ─────────────────────────────────────

    public function indexHeads(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $heads = FeeHead::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->orderBy('head_type')
            ->orderBy('head_name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $heads,
        ]);
    }

    public function storeHead(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'head_code' => ['required', 'string', 'max:30'],
            'head_name' => ['required', 'string', 'max:100'],
            'head_name_bn' => ['nullable', 'string', 'max:200'],
            'head_type' => ['required', 'in:admission,tuition,exam,transport,residential,meal,lab,library_fine,custom'],
            'description' => ['nullable', 'string'],
            'frequency' => ['nullable', 'in:one_time,monthly,yearly,on_demand'],
            'is_refundable' => ['nullable', 'boolean'],
            'is_taxable' => ['nullable', 'boolean'],
            'is_mandatory' => ['nullable', 'boolean'],
            'refund_policy_note' => ['nullable', 'string', 'max:255'],
        ]);

        $exists = FeeHead::where('tenant_id', $tenant->id)
            ->where('head_code', $validated['head_code'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fee head code already exists.',
            ], 422);
        }

        $head = FeeHead::create([
            'tenant_id' => $tenant->id,
            'head_code' => $validated['head_code'],
            'head_name' => $validated['head_name'],
            'head_name_bn' => $validated['head_name_bn'] ?? null,
            'head_type' => $validated['head_type'],
            'description' => $validated['description'] ?? null,
            'frequency' => $validated['frequency'] ?? 'monthly',
            'is_refundable' => $validated['is_refundable'] ?? false,
            'is_taxable' => $validated['is_taxable'] ?? false,
            'is_mandatory' => $validated['is_mandatory'] ?? true,
            'refund_policy_note' => $validated['refund_policy_note'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Fee head created.',
            'data' => $head,
        ], 201);
    }

    public function updateHead(Request $request, FeeHead $head): JsonResponse
    {
        if ($head->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'head_name' => ['sometimes', 'required', 'string', 'max:100'],
            'head_name_bn' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'frequency' => ['nullable', 'in:one_time,monthly,yearly,on_demand'],
            'is_refundable' => ['nullable', 'boolean'],
            'is_taxable' => ['nullable', 'boolean'],
            'is_mandatory' => ['nullable', 'boolean'],
            'refund_policy_note' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $head->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Fee head updated.',
            'data' => $head->fresh(),
        ]);
    }

    public function deleteHead(Request $request, FeeHead $head): JsonResponse
    {
        if ($head->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $usedInStructure = FeeStructureItem::where('fee_head_id', $head->id)->exists();

        if ($usedInStructure) {
            $head->update(['is_active' => false]);

            return response()->json([
                'status' => 'success',
                'message' => 'Fee head is used in fee structures — deactivated instead of deleted.',
            ]);
        }

        $head->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Fee head deleted.',
        ]);
    }

    // ── Fee Structure Items (Fee Matrix: head × class/section/shift/room/meal) ──

    public function indexItems(Request $request, FeeStructure $structure): JsonResponse
    {
        if ($structure->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $items = $structure->items()
            ->with(['feeHead:id,head_code,head_name,head_type,frequency', 'schoolClass:id,class_name', 'schoolSection:id,section_name,shift', 'examType:id,type_name'])
            ->orderBy('fee_head_id')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    public function storeItems(Request $request, FeeStructure $structure): JsonResponse
    {
        if ($structure->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        // Single item or bulk matrix rows / Excel-parsed rows (Bulk Update + Import)
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.fee_head_id' => ['required', 'uuid'],
            'items.*.school_class_id' => ['nullable', 'uuid'],
            'items.*.school_section_id' => ['nullable', 'uuid'],
            'items.*.shift' => ['nullable', 'in:morning,day,evening'],
            'items.*.room_type' => ['nullable', 'string', 'max:50'],
            'items.*.meal_plan' => ['nullable', 'string', 'max:50'],
            'items.*.exam_type_id' => ['nullable', 'uuid'],
            'items.*.amount' => ['required', 'numeric', 'min:0'],
            'items.*.effective_date' => ['nullable', 'date'],
            'items.*.applies_to_existing' => ['nullable', 'boolean'],
            'items.*.note' => ['nullable', 'string'],
        ]);

        $created = [];

        DB::transaction(function () use ($validated, $structure, $request, &$created) {
            foreach ($validated['items'] as $row) {
                $created[] = FeeStructureItem::create([
                    'tenant_id' => $structure->tenant_id,
                    'fee_structure_id' => $structure->id,
                    'fee_head_id' => $row['fee_head_id'],
                    'school_class_id' => $row['school_class_id'] ?? null,
                    'school_section_id' => $row['school_section_id'] ?? null,
                    'shift' => $row['shift'] ?? null,
                    'room_type' => $row['room_type'] ?? null,
                    'meal_plan' => $row['meal_plan'] ?? null,
                    'exam_type_id' => $row['exam_type_id'] ?? null,
                    'amount' => $row['amount'],
                    'effective_date' => $row['effective_date'] ?? null,
                    'applies_to_existing' => $row['applies_to_existing'] ?? false,
                    'note' => $row['note'] ?? null,
                    'created_by' => $request->user()->id,
                ]);
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => count($created).' fee rate(s) added.',
            'data' => $created,
        ], 201);
    }

    public function updateItem(Request $request, FeeStructureItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'amount' => ['sometimes', 'required', 'numeric', 'min:0'],
            'effective_date' => ['nullable', 'date'],
            'applies_to_existing' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string'],
            'school_class_id' => ['sometimes', 'nullable', 'uuid'],
            'school_section_id' => ['sometimes', 'nullable', 'uuid'],
            'shift' => ['sometimes', 'nullable', 'in:morning,day,evening'],
            'room_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'meal_plan' => ['sometimes', 'nullable', 'string', 'max:50'],
            'exam_type_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        // Mid-year fee change (Effective Date সহ); optional propagation to existing unpaid bills
        $propagate = (bool) ($validated['applies_to_existing'] ?? $item->applies_to_existing);
        $newAmount = isset($validated['amount']) ? (float) $validated['amount'] : (float) $item->amount;

        DB::transaction(function () use ($item, $validated, $propagate, $newAmount) {
            $item->update($validated);

            if ($propagate) {
                BillItem::where('fee_head_id', $item->fee_head_id)
                    ->where('item_type', BillItem::TYPE_FEE)
                    ->whereHas('bill', function ($q) use ($item) {
                        $q->where('tenant_id', $item->tenant_id)
                            ->where('status', '!=', StudentFeeBill::STATUS_PAID)
                            ->where('status', '!=', StudentFeeBill::STATUS_CANCELLED)
                            ->where('is_locked', false);
                    })
                    ->get()
                    ->each(function ($billItem) use ($newAmount) {
                        $bill = $billItem->bill;

                        if (! $bill) {
                            return;
                        }

                        $delta = $newAmount - (float) $billItem->amount;

                        if (abs($delta) < 0.001) {
                            return;
                        }

                        $billItem->amount = $newAmount;
                        $billItem->save();

                        $bill->subtotal = round((float) $bill->subtotal + $delta, 2);
                        $bill->total_amount = round((float) $bill->subtotal - (float) $bill->discount_amount + (float) $bill->carry_forward_amount + (float) $bill->fine_amount, 2);
                        $bill->due_amount = round(max((float) $bill->total_amount - (float) $bill->paid_amount, 0), 2);
                        $bill->save();
                    });
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Fee rate updated.'.($propagate ? ' Existing unpaid bills updated.' : ''),
            'data' => $item->fresh(),
        ]);
    }

    public function deleteItem(Request $request, FeeStructureItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $item->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Fee rate deleted. Previously billed amounts remain intact.',
        ]);
    }

    /**
     * Bulk percentage increase across classes (Bulk Update: সব Class এ একই Percentage Increase).
     */
    public function bulkUpdateItems(Request $request, FeeStructure $structure): JsonResponse
    {
        if ($structure->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'percentage' => ['required', 'numeric', 'min:-100', 'max:500'],
            'fee_head_id' => ['nullable', 'uuid'],
        ]);

        $query = $structure->items();

        if ($validated['fee_head_id'] ?? null) {
            $query->where('fee_head_id', $validated['fee_head_id']);
        }

        $count = 0;

        DB::transaction(function () use ($query, $validated, &$count) {
            $count = $query->get()->each(function ($item) use ($validated) {
                $item->amount = round((float) $item->amount * (1 + ((float) $validated['percentage'] / 100)), 2);
                $item->save();
            })->count();
        });

        return response()->json([
            'status' => 'success',
            'message' => $count.' rate(s) increased by '.$validated['percentage'].'%.',
        ]);
    }

    // ── Fee Settings ──────────────────────────────────────────────────

    public function showSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $settings = FeeSetting::firstOrCreate(['tenant_id' => $tenant->id]);

        return response()->json([
            'status' => 'success',
            'data' => $settings,
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'generation_day' => ['sometimes', 'integer', 'min:1', 'max:28'],
            'due_day' => ['sometimes', 'integer', 'min:1', 'max:28'],
            'proration_basis' => ['sometimes', 'in:calendar_days,working_days'],
            'exclude_holidays_in_proration' => ['sometimes', 'boolean'],
            'allow_partial_payment' => ['sometimes', 'boolean'],
            'min_payment_amount' => ['sometimes', 'numeric', 'min:0'],
            'allocation_method' => ['sometimes', 'in:fifo,lifo,manual'],
            'partial_payment_unblocks' => ['sometimes', 'boolean'],
            'result_block_months' => ['sometimes', 'integer', 'min:1'],
            'result_block_min_due' => ['sometimes', 'numeric', 'min:0'],
            'admit_card_block_heads' => ['sometimes', 'array'],
            'admit_card_block_heads.*' => ['uuid'],
            'report_card_block_months' => ['sometimes', 'integer', 'min:1'],
            'carry_forward_enabled' => ['sometimes', 'boolean'],
            'late_fine_enabled' => ['sometimes', 'boolean'],
            'bkash_fee_borne_by' => ['sometimes', 'in:school,parent'],
            'max_total_discount_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'online_application_fee' => ['sometimes', 'numeric', 'min:0'],
            'admission_test_fee' => ['sometimes', 'numeric', 'min:0'],
            'session_charge' => ['sometimes', 'numeric', 'min:0'],
            'readmission_fee' => ['sometimes', 'numeric', 'min:0'],
            'sibling_discounts' => ['sometimes', 'array'],
            'sibling_discounts.*.position' => ['required_with:sibling_discounts', 'integer', 'min:2'],
            'sibling_discounts.*.percentage' => ['required_with:sibling_discounts', 'numeric', 'min:0', 'max:100'],
            'staff_child_discounts' => ['sometimes', 'array'],
            'staff_child_discounts.*.staff_type' => ['required_with:staff_child_discounts', 'string'],
            'staff_child_discounts.*.percentage' => ['required_with:staff_child_discounts', 'numeric', 'min:0', 'max:100'],
            'staff_child_grace_days' => ['sometimes', 'integer', 'min:0'],
            'max_monthly_waiver_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'max_student_waiver_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        $settings = FeeSetting::firstOrCreate(['tenant_id' => $tenant->id]);
        $settings->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Fee settings updated.',
            'data' => $settings->fresh(),
        ]);
    }

    // ── Student Fee Profiles (residential / meal / transport applicability) ──

    public function showFeeProfile(Request $request, Student $student): JsonResponse
    {
        if ($student->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $profile = StudentFeeProfile::firstOrCreate(
            ['student_id' => $student->id, 'tenant_id' => $student->tenant_id],
            ['meal_plan' => StudentFeeProfile::MEAL_NO_MEAL]
        );

        return response()->json([
            'status' => 'success',
            'data' => $profile,
        ]);
    }

    /**
     * Update student fee profile. Mid-month changes auto-adjust from the effective date.
     */
    public function updateFeeProfile(Request $request, Student $student): JsonResponse
    {
        if ($student->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'residential_status' => ['sometimes', 'in:day,residential'],
            'room_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'meal_plan' => ['sometimes', 'in:full_board,half_board,lunch_only,no_meal'],
            'meal_effective_date' => ['sometimes', 'nullable', 'date'],
            'transport_opt_in' => ['sometimes', 'boolean'],
            'transport_route' => ['sometimes', 'nullable', 'string', 'max:100'],
            'transport_stop' => ['sometimes', 'nullable', 'string', 'max:100'],
            'transport_plan' => ['sometimes', 'nullable', 'in:one_way,two_way'],
            'transport_fee_head_id' => ['sometimes', 'nullable', 'uuid'],
            'transport_fee_override' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'transport_effective_date' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $profile = StudentFeeProfile::firstOrCreate(
            ['student_id' => $student->id, 'tenant_id' => $student->tenant_id],
            ['meal_plan' => StudentFeeProfile::MEAL_NO_MEAL]
        );

        $profile->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Student fee profile updated. Fee changes apply from the next bill / effective date.',
            'data' => $profile->fresh(),
        ]);
    }
}
