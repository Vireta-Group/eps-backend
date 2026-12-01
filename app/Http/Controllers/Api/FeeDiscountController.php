<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeeWaiver;
use App\Models\Scholarship;
use App\Models\Student;
use App\Models\StudentDiscount;
use App\Models\StudentFeeBill;
use App\Models\StudentScholarship;
use App\Services\Fee\DiscountService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

#[Group('Fee Management', description: 'Scholarships, discounts, and waivers.', weight: 71)]
class FeeDiscountController extends Controller
{
    public function __construct(private DiscountService $discounts)
    {
    }

    // ── Scholarships ──────────────────────────────────────────────────

    public function indexScholarships(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $scholarships = Scholarship::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->withCount('assignments')
            ->orderBy('scholarship_name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $scholarships,
        ]);
    }

    public function storeScholarship(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'scholarship_name' => ['required', 'string', 'max:150'],
            'scholarship_name_bn' => ['nullable', 'string', 'max:250'],
            'description' => ['nullable', 'string'],
            'scholarship_type' => ['required', 'in:merit_based,need_based,special_category,sports,external,custom'],
            'discount_type' => ['required', 'in:percentage,fixed_amount,full_waiver'],
            'discount_value' => ['required_if:discount_type,percentage,fixed_amount', 'numeric', 'min:0'],
            'applicable_heads' => ['nullable', 'array'],
            'applicable_heads.*' => ['uuid'],
            'max_beneficiaries' => ['nullable', 'integer', 'min:1'],
            'duration_months' => ['nullable', 'integer', 'min:1'],
            'renewal_policy' => ['nullable', 'in:manual,auto'],
            'eligibility_criteria' => ['nullable', 'string'],
        ]);

        $scholarship = Scholarship::create([
            'tenant_id' => $tenant->id,
            'scholarship_name' => $validated['scholarship_name'],
            'scholarship_name_bn' => $validated['scholarship_name_bn'] ?? null,
            'description' => $validated['description'] ?? null,
            'scholarship_type' => $validated['scholarship_type'],
            'discount_type' => $validated['discount_type'],
            'discount_value' => $validated['discount_type'] === 'full_waiver' ? 100 : ($validated['discount_value'] ?? 0),
            'applicable_heads' => $validated['applicable_heads'] ?? null,
            'max_beneficiaries' => $validated['max_beneficiaries'] ?? null,
            'duration_months' => $validated['duration_months'] ?? null,
            'renewal_policy' => $validated['renewal_policy'] ?? 'manual',
            'eligibility_criteria' => $validated['eligibility_criteria'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Scholarship created.',
            'data' => $scholarship,
        ], 201);
    }

    public function updateScholarship(Request $request, Scholarship $scholarship): JsonResponse
    {
        if ($scholarship->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'scholarship_name' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'discount_type' => ['sometimes', 'in:percentage,fixed_amount,full_waiver'],
            'discount_value' => ['sometimes', 'numeric', 'min:0'],
            'applicable_heads' => ['sometimes', 'nullable', 'array'],
            'max_beneficiaries' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'duration_months' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'renewal_policy' => ['sometimes', 'in:manual,auto'],
            'eligibility_criteria' => ['nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $scholarship->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Scholarship updated.',
            'data' => $scholarship->fresh(),
        ]);
    }

    public function deleteScholarship(Request $request, Scholarship $scholarship): JsonResponse
    {
        if ($scholarship->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $scholarship->update(['is_active' => false]);

        // Revoke active assignments
        StudentScholarship::where('scholarship_id', $scholarship->id)
            ->where('status', StudentScholarship::STATUS_ACTIVE)
            ->update(['status' => StudentScholarship::STATUS_REVOKED]);

        return response()->json([
            'status' => 'success',
            'message' => 'Scholarship deactivated and assignments revoked.',
        ]);
    }

    // ── Scholarship Assignment ──────────────────────────────────────────

    public function assignScholarship(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'scholarship_id' => ['required', 'uuid'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'document_reference' => ['nullable', 'string', 'max:255'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();
        $scholarship = Scholarship::where('tenant_id', $tenant->id)->where('id', $validated['scholarship_id'])->firstOrFail();

        // Max beneficiary limit
        if ($scholarship->max_beneficiaries) {
            $count = StudentScholarship::where('scholarship_id', $scholarship->id)
                ->where('status', StudentScholarship::STATUS_ACTIVE)
                ->count();

            if ($count >= $scholarship->max_beneficiaries) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Maximum beneficiary limit ('.$scholarship->max_beneficiaries.') reached for this scholarship.',
                ], 422);
            }
        }

        // Duration: end date auto-set from duration_months
        $endDate = $validated['end_date'] ?? null;

        if (! $endDate && $scholarship->duration_months) {
            $endDate = Carbon::parse($validated['start_date'])->addMonths($scholarship->duration_months)->toDateString();
        }

        $assignment = StudentScholarship::create([
            'tenant_id' => $tenant->id,
            'student_id' => $student->id,
            'scholarship_id' => $scholarship->id,
            'start_date' => $validated['start_date'],
            'end_date' => $endDate,
            'approved_by' => $request->user()->id,
            'document_reference' => $validated['document_reference'] ?? null,
            'status' => StudentScholarship::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Scholarship assigned to student.',
            'data' => $assignment->load('scholarship'),
        ], 201);
    }

    public function removeScholarshipAssignment(Request $request, StudentScholarship $assignment): JsonResponse
    {
        if ($assignment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $assignment->update(['status' => StudentScholarship::STATUS_REVOKED]);

        return response()->json([
            'status' => 'success',
            'message' => 'Scholarship assignment revoked.',
        ]);
    }

    public function scholarshipReminders(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        // Renewal reminder + auto-deactivate expired
        $today = Carbon::today();

        $expiringSoon = StudentScholarship::where('tenant_id', $tenant->id)
            ->where('status', StudentScholarship::STATUS_ACTIVE)
            ->whereBetween('end_date', [$today->toDateString(), $today->copy()->addDays(30)->toDateString()])
            ->with(['student:id,student_id,name_en,name_bn', 'scholarship:id,scholarship_name,renewal_policy'])
            ->get();

        $expiredCount = StudentScholarship::where('tenant_id', $tenant->id)
            ->where('status', StudentScholarship::STATUS_ACTIVE)
            ->whereDate('end_date', '<', $today->toDateString())
            ->update(['status' => StudentScholarship::STATUS_EXPIRED]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'renewal_reminders' => $expiringSoon,
                'auto_deactivated' => $expiredCount,
            ],
        ]);
    }

    // ── Discounts (custom / sibling / staff child) ─────────────────────

    public function indexDiscounts(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $discounts = StudentDiscount::where('tenant_id', $tenant->id)
            ->with('student:id,student_id,name_en,name_bn')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $discounts,
        ]);
    }

    public function storeDiscount(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'discount_category' => ['required', 'in:custom,sibling,staff_child'],
            'discount_type' => ['required', 'in:percentage,fixed_amount,full_waiver'],
            'discount_value' => ['required_if:discount_type,percentage,fixed_amount', 'numeric', 'min:0'],
            'applicable_heads' => ['nullable', 'array'],
            'applicable_heads.*' => ['uuid'],
            'reason' => ['required_unless:discount_category,custom', 'nullable', 'string'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'linked_staff_id' => ['nullable', 'uuid'],
            'linked_staff_type' => ['nullable', 'in:teacher,employee'],
            'one_time_month' => ['nullable', 'date_format:Y-m'], // one-time: single month only
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        // One-time discount (শুধু এক মাস) vs recurring
        $endDate = $validated['end_date'] ?? null;

        if (isset($validated['one_time_month'])) {
            $endDate = Carbon::parse($validated['one_time_month'].'-01')->endOfMonth()->toDateString();
        }

        $discount = StudentDiscount::create([
            'tenant_id' => $tenant->id,
            'student_id' => $student->id,
            'discount_category' => $validated['discount_category'],
            'discount_type' => $validated['discount_type'],
            'discount_value' => $validated['discount_type'] === 'full_waiver' ? 100 : ($validated['discount_value'] ?? 0),
            'applicable_heads' => $validated['applicable_heads'] ?? null,
            'reason' => $validated['reason'] ?? null,
            'start_date' => $validated['start_date'],
            'end_date' => $endDate,
            'linked_staff_id' => $validated['linked_staff_id'] ?? null,
            'linked_staff_type' => $validated['linked_staff_type'] ?? null,
            'status' => StudentDiscount::STATUS_ACTIVE,
            'approved_by' => $request->user()->id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Discount created.',
            'data' => $discount,
        ], 201);
    }

    public function updateDiscount(Request $request, StudentDiscount $discount): JsonResponse
    {
        if ($discount->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'discount_type' => ['sometimes', 'in:percentage,fixed_amount,full_waiver'],
            'discount_value' => ['sometimes', 'numeric', 'min:0'],
            'applicable_heads' => ['sometimes', 'nullable', 'array'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'in:active,expired,revoked'],
            'reason' => ['sometimes', 'nullable', 'string'],
        ]);

        $discount->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Discount updated.',
            'data' => $discount->fresh(),
        ]);
    }

    public function deleteDiscount(Request $request, StudentDiscount $discount): JsonResponse
    {
        if ($discount->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $discount->update(['status' => StudentDiscount::STATUS_REVOKED]);

        return response()->json([
            'status' => 'success',
            'message' => 'Discount revoked.',
        ]);
    }

    /**
     * Recalculate sibling discounts (auto-detect via shared parent accounts).
     */
    public function recalculateSiblings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $result = $this->discounts->recalculateSiblingDiscounts($tenant->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Sibling discounts recalculated.',
            'data' => $result,
        ]);
    }

    /**
     * Recalculate staff-child discounts (expire after grace period when staff leaves).
     */
    public function recalculateStaffChild(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $result = $this->discounts->recalculateStaffChildDiscounts($tenant->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Staff-child discounts recalculated.',
            'data' => $result,
        ]);
    }

    // ── Waiver Management ─────────────────────────────────────────────

    public function indexWaivers(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $waivers = FeeWaiver::where('tenant_id', $tenant->id)
            ->with('student:id,student_id,name_en,name_bn')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $waivers,
        ]);
    }

    public function storeWaiver(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'waiver_type' => ['required', 'in:full,partial,late_fine,temporary'],
            'waiver_amount' => ['required_if:waiver_type,partial', 'nullable', 'numeric', 'min:0'],
            'waiver_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'waiver_months' => ['required_if:waiver_type,temporary', 'nullable', 'array'],
            'waiver_months.*' => ['date_format:Y-m'],
            'applicable_heads' => ['nullable', 'array'],
            'applicable_heads.*' => ['uuid'],
            'reason' => ['required', 'string'],
            'document_path' => ['nullable', 'string', 'max:255'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        // Waiver limit check (Limit পার হলে Alert, Override সিনিয়র অ্যাডমিন)
        $settings = \App\Models\FeeSetting::firstOrCreate(['tenant_id' => $tenant->id]);
        $currentMonthTotal = (float) FeeWaiver::where('tenant_id', $tenant->id)
            ->where('status', FeeWaiver::STATUS_APPROVED)
            ->whereMonth('created_at', now()->month)
            ->sum('waiver_amount');

        $overLimit = false;

        if ($settings->max_monthly_waiver_amount && isset($validated['waiver_amount'])
            && ($currentMonthTotal + (float) $validated['waiver_amount']) > (float) $settings->max_monthly_waiver_amount) {
            $overLimit = true;
        }

        $waiver = FeeWaiver::create([
            'tenant_id' => $tenant->id,
            'student_id' => $student->id,
            'waiver_type' => $validated['waiver_type'],
            'waiver_amount' => $validated['waiver_amount'] ?? null,
            'waiver_percentage' => $validated['waiver_percentage'] ?? null,
            'waiver_months' => $validated['waiver_months'] ?? null,
            'applicable_heads' => $validated['applicable_heads'] ?? null,
            'reason' => $validated['reason'],
            'document_path' => $validated['document_path'] ?? null,
            'status' => FeeWaiver::STATUS_PENDING,
            'requested_by' => $request->user()->id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Waiver application submitted.'.($overLimit ? ' WARNING: monthly waiver limit exceeded — senior admin override required for approval.' : ''),
            'data' => $waiver,
        ], 201);
    }

    public function reviewWaiver(Request $request, FeeWaiver $waiver): JsonResponse
    {
        if ($waiver->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'rejection_reason' => ['required_if:decision,rejected', 'nullable', 'string'],
        ]);

        if ($waiver->status !== FeeWaiver::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Waiver has already been reviewed.',
            ], 422);
        }

        $waiver->update([
            'status' => $validated['decision'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'rejection_reason' => $validated['decision'] === 'rejected' ? $validated['rejection_reason'] : null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Waiver '.$validated['decision'].'.',
            'data' => $waiver->fresh(),
        ]);
    }
}
