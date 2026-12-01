<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FineWaiver;
use App\Models\LateFineSetting;
use App\Models\StudentFeeBill;
use App\Services\Fee\LateFineService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Fee Management', description: 'Late fine calculation, settings, and waivers.', weight: 74)]
class FeeFineController extends Controller
{
    public function __construct(private LateFineService $fines)
    {
    }

    public function showSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $settings = LateFineSetting::firstOrCreate(['tenant_id' => $tenant->id]);

        return response()->json([
            'status' => 'success',
            'data' => $settings,
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'calc_type' => ['sometimes', 'in:fixed_daily,percentage_daily,slab_based'],
            'daily_rate' => ['sometimes', 'numeric', 'min:0'],
            'daily_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'slabs' => ['sometimes', 'array'],
            'slabs.*.from_day' => ['required_with:slabs', 'integer', 'min:1'],
            'slabs.*.to_day' => ['nullable', 'integer'],
            'slabs.*.amount' => ['required_with:slabs', 'numeric', 'min:0'],
            'applies_to' => ['sometimes', 'in:tuition_only,all_fees'],
            'grace_period_days' => ['sometimes', 'integer', 'min:0'],
            'count_weekends' => ['sometimes', 'boolean'],
            'count_holidays' => ['sometimes', 'boolean'],
            'cap_type' => ['sometimes', 'in:none,fixed,percentage'],
            'cap_value' => ['sometimes', 'numeric', 'min:0'],
            'notify_on_cap' => ['sometimes', 'boolean'],
        ]);

        $settings = LateFineSetting::firstOrCreate(['tenant_id' => $tenant->id]);
        $settings->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Late fine settings updated.',
            'data' => $settings->fresh(),
        ]);
    }

    /**
     * Recalculate fines for a month (or all months) — Fine প্রতিদিন Bill এ Update হবে.
     */
    public function recalculate(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'year' => ['nullable', 'integer'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $result = $this->fines->recalculateForTenant(
            $tenant->id,
            $validated['year'] ?? null,
            $validated['month'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Late fines recalculated.',
            'data' => $result,
        ]);
    }

    /**
     * Waive fine on a bill: full / partial / date-range (কারণ Mandatory).
     */
    public function waive(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bill_id' => ['required', 'uuid'],
            'waive_type' => ['required', 'in:full,partial,date_range'],
            'amount' => ['required_if:waive_type,partial', 'nullable', 'numeric', 'min:0'],
            'from_date' => ['required_if:waive_type,date_range', 'nullable', 'date'],
            'to_date' => ['required_if:waive_type,date_range', 'nullable', 'date'],
            'reason' => ['required', 'string'],
        ]);

        $bill = StudentFeeBill::where('tenant_id', $tenant->id)
            ->where('id', $validated['bill_id'])
            ->firstOrFail();

        if ((float) $bill->fine_amount <= 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'No fine on this bill to waive.',
            ], 422);
        }

        try {
            $waiver = $this->fines->waive(
                $bill,
                $validated['waive_type'],
                isset($validated['amount']) ? (float) $validated['amount'] : null,
                $validated['from_date'] ?? null,
                $validated['to_date'] ?? null,
                $validated['reason'],
                $request->user()->id
            );
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Fine waived. Audit log recorded.',
            'data' => [
                'waiver' => $waiver,
                'bill' => $bill->fresh(),
            ],
        ], 201);
    }

    /**
     * Bulk fine waive (Natural Disaster এর মতো পরিস্থিতিতে).
     */
    public function bulkWaive(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bill_ids' => ['required', 'array', 'min:1'],
            'bill_ids.*' => ['uuid'],
            'reason' => ['required', 'string'],
        ]);

        $waived = $this->fines->bulkWaive($tenant->id, $validated['bill_ids'], $validated['reason'], $request->user()->id);

        return response()->json([
            'status' => 'success',
            'message' => count($waived).' bill fine(s) waived.',
            'data' => ['waived_bill_numbers' => $waived],
        ]);
    }

    public function waiverHistory(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $waivers = FineWaiver::where('tenant_id', $tenant->id)
            ->with(['student:id,student_id,name_en,name_bn', 'bill:id,bill_number,bill_month,bill_year'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $waivers,
        ]);
    }
}
