<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CanteenCombo;
use App\Models\CanteenComboItem;
use App\Models\CanteenItem;
use App\Models\CanteenPriceChange;
use App\Models\CanteenSpecialPrice;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Canteen Management')]
class CanteenPriceController extends Controller
{
    /**
     * নির্দিষ্ট % বেশি বাড়লে Admin Confirm করতে হবে — threshold.
     */
    private const ADMIN_CONFIRM_THRESHOLD = 20.0;

    // ── ৬. Price Change Process ───────────────────────────────────

    public function indexPriceChanges(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $changes = CanteenPriceChange::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('item_id'), fn ($q, $itemId) => $q->where('item_id', $itemId))
            ->with(['item:id,name_bn,name_en,student_price'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $changes,
        ]);
    }

    /**
     * Price Change create:
     * - Effective Date নির্ধারণ
     * - Reason Document mandatory
     * - Preview (পুরোনো vs নতুন)
     * - নির্দিষ্ট % বেশি হলে requires_admin_confirm.
     */
    public function storePriceChange(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'item_id' => ['required', 'uuid'],
            'new_student_price' => ['required', 'numeric', 'min:0'],
            'new_staff_price' => ['nullable', 'numeric', 'min:0'],
            'new_visitor_price' => ['nullable', 'numeric', 'min:0'],
            'effective_date' => ['required', 'date', 'after_or_equal:today'],
            'reason' => ['required', 'string', 'max:500'], // Reason Document করা mandatory
        ]);

        $item = CanteenItem::where('tenant_id', $tenant->id)
            ->where('id', $validated['item_id'])
            ->first();

        if (! $item) {
            return response()->json([
                'status' => 'error',
                'message' => 'Item not found.',
            ], 422);
        }

        $percentChange = $item->student_price > 0
            ? round((($validated['new_student_price'] - $item->student_price) / $item->student_price) * 100, 2)
            : 0.0;

        $requiresAdminConfirm = $percentChange > self::ADMIN_CONFIRM_THRESHOLD;

        // Pending change already ase ki
        $pendingExists = CanteenPriceChange::where('tenant_id', $tenant->id)
            ->where('item_id', $item->id)
            ->where('status', CanteenPriceChange::STATUS_PENDING)
            ->exists();

        if ($pendingExists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A pending price change for this item already exists — approve or reject it first.',
            ], 422);
        }

        $change = CanteenPriceChange::create([
            'tenant_id' => $tenant->id,
            'item_id' => $item->id,
            'old_student_price' => $item->student_price,
            'new_student_price' => $validated['new_student_price'],
            'old_staff_price' => $item->staff_price,
            'new_staff_price' => $validated['new_staff_price'] ?? $item->staff_price,
            'old_visitor_price' => $item->visitor_price,
            'new_visitor_price' => $validated['new_visitor_price'] ?? $item->visitor_price,
            'percent_change' => $percentChange,
            'effective_date' => $validated['effective_date'],
            'reason' => $validated['reason'],
            'status' => CanteenPriceChange::STATUS_PENDING,
            'requires_admin_confirm' => $requiresAdminConfirm,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Price change created (pending approval).',
            'data' => [
                'change' => $change,
                'preview' => [ // Preview (পুরোনো vs নতুন)
                    'item' => $item->name_bn,
                    'student_price' => ['old' => $item->student_price, 'new' => $validated['new_student_price']],
                    'staff_price' => ['old' => $item->staff_price, 'new' => $validated['new_staff_price'] ?? $item->staff_price],
                    'visitor_price' => ['old' => $item->visitor_price, 'new' => $validated['new_visitor_price'] ?? $item->visitor_price],
                    'percent_change' => $percentChange,
                ],
                'admin_confirmation_required' => $requiresAdminConfirm,
                'admin_confirmation_note' => $requiresAdminConfirm
                    ? 'দাম ' . self::ADMIN_CONFIRM_THRESHOLD . '% এর বেশি বাড়ছে — Admin confirmation লাগবে।'
                    : null,
            ],
        ], 201);
    }

    /**
     * Price Alert: নির্দিষ্ট % বেশি বাড়লে Admin Confirm করতে হবে।
     */
    public function approvePriceChange(Request $request, CanteenPriceChange $change): JsonResponse
    {
        if ($change->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($change->status !== CanteenPriceChange::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending price changes can be approved.',
            ], 422);
        }

        $change->update([
            'status' => CanteenPriceChange::STATUS_APPROVED,
            'approved_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Price change approved. It will auto-apply on the effective date (' . $change->effective_date->format('d-m-Y') . ').',
            'data' => $change->fresh(),
        ]);
    }

    public function rejectPriceChange(Request $request, CanteenPriceChange $change): JsonResponse
    {
        if ($change->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($change->status !== CanteenPriceChange::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending price changes can be rejected.',
            ], 422);
        }

        $change->update(['status' => CanteenPriceChange::STATUS_REJECTED]);

        return response()->json([
            'status' => 'success',
            'message' => 'Price change rejected.',
            'data' => $change->fresh(),
        ]);
    }

    /**
     * Effective Date এ Auto-apply (command থেকে ও ডাকা যায়)।
     */
    public function applyDuePriceChanges(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $applied = $this->applyEffectiveChanges($tenant->id);

        return response()->json([
            'status' => 'success',
            'message' => "{$applied} price change(s) applied.",
            'data' => ['applied_count' => $applied],
        ]);
    }

    /**
     * Price Change ইতিহাস রেকর্ড — per item.
     */
    public function itemPriceHistory(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'item' => $item->only(['id', 'name_bn', 'name_en', 'student_price', 'staff_price', 'visitor_price']),
                'history' => $item->priceChanges()
                    ->orderByDesc('effective_date')
                    ->get(['old_student_price', 'new_student_price', 'percent_change', 'effective_date', 'reason', 'status', 'applied_at']),
            ],
        ]);
    }

    // ── ৭. Special Pricing ────────────────────────────────────────

    public function indexSpecialPrices(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $today = now()->toDateString();

        $specials = CanteenSpecialPrice::where('tenant_id', $tenant->id)
            ->when($request->query('item_id'), fn ($q, $itemId) => $q->where('item_id', $itemId))
            ->when($request->query('active_only'), fn ($q) => $q->where('start_date', '<=', $today)->where('end_date', '>=', $today))
            ->with(['item:id,name_bn,name_en,student_price'])
            ->orderByDesc('start_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $specials,
        ]);
    }

    /**
     * Special Day তে Special Price (Eid / Anniversary / Custom Event / End of Day).
     */
    public function storeSpecialPrice(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'item_id' => ['required', 'uuid'],
            'occasion' => ['required', 'string', 'max:150'],
            'price_type' => ['required', Rule::in(CanteenSpecialPrice::PRICE_TYPES)],
            'special_price' => ['required_if:price_type,discounted_price', 'nullable', 'numeric', 'min:0'],
            'percent_off' => ['required_if:price_type,percent_off', 'nullable', 'numeric', 'min:0', 'max:100'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'time_slot' => ['nullable', 'string', 'max:40'], // End of Day (বিকাল ৫টার পর)
        ]);

        $item = CanteenItem::where('tenant_id', $tenant->id)
            ->where('id', $validated['item_id'])
            ->first();

        if (! $item) {
            return response()->json([
                'status' => 'error',
                'message' => 'Item not found.',
            ], 422);
        }

        if ($validated['price_type'] === 'discounted_price' && $validated['special_price'] >= $item->student_price) {
            return response()->json([
                'status' => 'error',
                'message' => 'Special price must be lower than the regular student price.',
            ], 422);
        }

        $special = CanteenSpecialPrice::create($validated + [
            'tenant_id' => $tenant->id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Special price created.',
            'data' => $special->load('item:id,name_bn,name_en,student_price'),
        ], 201);
    }

    public function deleteSpecialPrice(Request $request, CanteenSpecialPrice $special): JsonResponse
    {
        if ($special->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $special->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Special price deleted.',
        ]);
    }

    /**
     * কোনো item এর আজকের effective price (special price apply হয়ে থাকলে).
     */
    public function effectivePrice(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'customer_type' => ['nullable', Rule::in(['student', 'staff', 'visitor', 'bulk'])],
            'quantity' => ['nullable', 'numeric', 'min:1'],
        ]);

        $customerType = $validated['customer_type'] ?? 'student';
        $today = now()->toDateString();

        $basePrice = match ($customerType) {
            'staff' => $item->staff_price ?? $item->student_price,
            'visitor' => $item->visitor_price ?? $item->student_price,
            default => $item->student_price,
        };

        // Bulk price (৫+ কিনলে discount)
        $quantity = $validated['quantity'] ?? 1;
        $bulkApplied = $customerType === 'bulk'
            || ($item->bulk_min_qty && $quantity >= $item->bulk_min_qty);

        if ($bulkApplied && $item->bulk_price !== null) {
            $basePrice = $item->bulk_price;
        }

        // Special price (আজকের date range এ পড়লে)
        $special = CanteenSpecialPrice::where('tenant_id', $item->tenant_id)
            ->where('item_id', $item->id)
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->orderByDesc('start_date')
            ->first();

        $finalPrice = $basePrice;
        $specialApplied = null;

        if ($special) {
            $finalPrice = $special->price_type === 'discounted_price'
                ? $special->special_price
                : round($basePrice * (1 - $special->percent_off / 100), 2);

            $specialApplied = [
                'occasion' => $special->occasion,
                'price_type' => $special->price_type,
                'special_price' => $special->special_price,
                'percent_off' => $special->percent_off,
                'time_slot' => $special->time_slot,
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'item' => $item->only(['id', 'name_bn', 'name_en', 'unit']),
                'customer_type' => $customerType,
                'base_price' => $basePrice,
                'bulk_price_applied' => $bulkApplied,
                'special_applied' => $specialApplied,
                'final_price' => $finalPrice,
                'tax_rate' => $item->tax_rate,
                'price_with_tax' => round($finalPrice * (1 + $item->tax_rate / 100), 2),
            ],
        ]);
    }

    // ── ৮. Combo / Bundle ─────────────────────────────────────────

    public function indexCombos(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $combos = CanteenCombo::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with(['comboItems.item:id,name_bn,name_en,student_price,photo_path', 'comboItems.variant:id,item_id,variant_name,price'])
            ->get()
            ->map(function ($combo) {
                // Combo discount = normal total - combo price
                $normalTotal = $combo->comboItems->sum(function ($ci) {
                    return ($ci->variant?->price ?? $ci->item->student_price) * $ci->quantity;
                });

                $combo->normal_total = $normalTotal;
                $combo->savings = round($normalTotal - $combo->combo_price, 2);

                return $combo;
            });

        return response()->json([
            'status' => 'success',
            'data' => $combos,
        ]);
    }

    /**
     * Bundle Offer: Lunch Set (Rice + Curry + Water) = কম দামে.
     */
    public function storeCombo(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name_bn' => ['required', 'string', 'max:150'],
            'name_en' => ['required', 'string', 'max:150'],
            'combo_price' => ['required', 'numeric', 'min:0'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in([CanteenCombo::STATUS_ACTIVE, CanteenCombo::STATUS_INACTIVE])],
            'items' => ['required', 'array', 'min:2'],
            'items.*.item_id' => ['required', 'uuid'],
            'items.*.variant_id' => ['nullable', 'uuid'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
        ]);

        $combo = DB::transaction(function () use ($validated, $tenant, $request) {
            $combo = CanteenCombo::create([
                'tenant_id' => $tenant->id,
                'name_bn' => $validated['name_bn'],
                'name_en' => $validated['name_en'],
                'combo_price' => $validated['combo_price'],
                'photo_path' => $validated['photo_path'] ?? null,
                'status' => $validated['status'] ?? CanteenCombo::STATUS_ACTIVE,
                'created_by' => $request->user()->id,
            ]);

            foreach ($validated['items'] as $entry) {
                $item = CanteenItem::where('tenant_id', $tenant->id)
                    ->where('id', $entry['item_id'])
                    ->firstOrFail();

                CanteenComboItem::create([
                    'tenant_id' => $tenant->id,
                    'combo_id' => $combo->id,
                    'item_id' => $entry['item_id'],
                    'variant_id' => $entry['variant_id'] ?? null,
                    'quantity' => $entry['quantity'] ?? 1,
                    'created_by' => $request->user()->id,
                ]);
            }

            return $combo;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Combo created.',
            'data' => $combo->load(['comboItems.item:id,name_bn,name_en,student_price', 'comboItems.variant:id,item_id,variant_name,price']),
        ], 201);
    }

    public function updateCombo(Request $request, CanteenCombo $combo): JsonResponse
    {
        if ($combo->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'name_bn' => ['sometimes', 'required', 'string', 'max:150'],
            'name_en' => ['sometimes', 'required', 'string', 'max:150'],
            'combo_price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'required', Rule::in([CanteenCombo::STATUS_ACTIVE, CanteenCombo::STATUS_INACTIVE])],
        ]);

        $combo->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Combo updated.',
            'data' => $combo->fresh()->load(['comboItems.item:id,name_bn,name_en,student_price', 'comboItems.variant:id,item_id,variant_name,price']),
        ]);
    }

    public function deleteCombo(Request $request, CanteenCombo $combo): JsonResponse
    {
        if ($combo->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $combo->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Combo deleted.',
        ]);
    }

    // ── shared static (command reuse) ─────────────────────────────

    /**
     * Effective date পার হয়ে যাওয়া approved change গুলো apply করে।
     * ApplyCanteenPriceChanges command থেকেও ব্যবহার হয়।
     */
    public static function applyEffectiveChanges(string $tenantId): int
    {
        $today = Carbon::today()->toDateString();

        $due = CanteenPriceChange::where('tenant_id', $tenantId)
            ->where('status', CanteenPriceChange::STATUS_APPROVED)
            ->whereDate('effective_date', '<=', $today)
            ->get();

        $count = 0;

        DB::transaction(function () use ($due, &$count) {
            foreach ($due as $change) {
                $change->item->update([
                    'student_price' => $change->new_student_price,
                    'staff_price' => $change->new_staff_price,
                    'visitor_price' => $change->new_visitor_price,
                ]);

                $change->update([
                    'status' => CanteenPriceChange::STATUS_APPLIED,
                    'applied_at' => now(),
                ]);

                $count++;
            }
        });

        return $count;
    }
}
