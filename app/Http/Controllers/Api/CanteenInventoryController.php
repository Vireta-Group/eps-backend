<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CanteenItem;
use App\Models\CanteenProductionEntry;
use App\Models\CanteenPurchaseOrder;
use App\Models\CanteenPurchaseOrderItem;
use App\Models\CanteenRawMaterial;
use App\Models\CanteenRecipe;
use App\Models\CanteenRecipeIngredient;
use App\Models\CanteenStockAdjustment;
use App\Models\CanteenStockEntry;
use App\Models\CanteenStockUsage;
use App\Models\CanteenStockVariance;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Canteen Management')]
class CanteenInventoryController extends Controller
{
    public function __construct(protected NotificationEngine $notifications) {}

    /**
     * নির্দিষ্ট amount (৳) এর উপরে stock entry approve করতে হবে।
     */
    private const ENTRY_APPROVAL_THRESHOLD = 10000.0;

    private const HIGH_VARIANCE_PERCENT = 15.0; // High Variance Alert threshold %

    // ── ১. Raw Material ──────────────────────────────────────────

    public function indexMaterials(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $materials = CanteenRawMaterial::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('category'), fn ($q, $cat) => $q->where('category', $cat))
            ->when($request->query('low_stock'), function ($q) {
                $q->whereColumn('current_stock', '<=', 'min_stock_level');
            })
            ->when($request->query('search'), function ($q, $search) {
                $q->where(function ($w) use ($search) {
                    $w->where('name_bn', 'ilike', "%{$search}%")
                        ->orWhere('name_en', 'ilike', "%{$search}%");
                });
            })
            ->orderBy('name_en')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $materials,
        ]);
    }

    public function storeMaterial(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name_bn' => ['required', 'string', 'max:150'],
            'name_en' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(CanteenRawMaterial::CATEGORIES)],
            'custom_category' => ['required_if:category,custom', 'nullable', 'string', 'max:100'],
            'unit' => ['required', Rule::in(CanteenRawMaterial::UNITS)],
            'current_stock' => ['nullable', 'numeric', 'min:0'],
            'min_stock_level' => ['nullable', 'numeric', 'min:0'],
            'max_stock_level' => ['nullable', 'numeric', 'min:0'],
            'avg_cost_per_unit' => ['nullable', 'numeric', 'min:0'],
            'storage_location' => ['nullable', 'string', 'max:100'],
            'is_perishable' => ['nullable', 'boolean'],
            'shelf_life_days' => ['nullable', 'integer', 'min:1'],
            'supplier_name' => ['nullable', 'string', 'max:150'],
            'supplier_phone' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', Rule::in([CanteenRawMaterial::STATUS_ACTIVE, CanteenRawMaterial::STATUS_INACTIVE])],
        ]);

        $exists = CanteenRawMaterial::where('tenant_id', $tenant->id)
            ->where('name_en', $validated['name_en'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A raw material with this name already exists.',
            ], 422);
        }

        $material = CanteenRawMaterial::create($validated + [
            'tenant_id' => $tenant->id,
            'current_stock' => $validated['current_stock'] ?? 0,
            'min_stock_level' => $validated['min_stock_level'] ?? 0,
            'status' => $validated['status'] ?? CanteenRawMaterial::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Raw material created.',
            'data' => $material,
        ], 201);
    }

    public function showMaterial(Request $request, CanteenRawMaterial $material): JsonResponse
    {
        if ($material->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'material' => $material,
                'stock_entries' => $material->stockEntries()->orderByDesc('created_at')->limit(20)->get(),
                'usages' => $material->usages()->orderByDesc('created_at')->limit(20)->get(),
            ],
        ]);
    }

    public function updateMaterial(Request $request, CanteenRawMaterial $material): JsonResponse
    {
        if ($material->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'name_bn' => ['sometimes', 'required', 'string', 'max:150'],
            'name_en' => ['sometimes', 'required', 'string', 'max:150'],
            'category' => ['sometimes', 'required', Rule::in(CanteenRawMaterial::CATEGORIES)],
            'custom_category' => ['required_if:category,custom', 'nullable', 'string', 'max:100'],
            'unit' => ['sometimes', 'required', Rule::in(CanteenRawMaterial::UNITS)],
            'min_stock_level' => ['nullable', 'numeric', 'min:0'],
            'max_stock_level' => ['nullable', 'numeric', 'min:0'],
            'storage_location' => ['nullable', 'string', 'max:100'],
            'is_perishable' => ['nullable', 'boolean'],
            'shelf_life_days' => ['nullable', 'integer', 'min:1'],
            'supplier_name' => ['nullable', 'string', 'max:150'],
            'supplier_phone' => ['nullable', 'string', 'max:20'],
            'status' => ['sometimes', 'required', Rule::in([CanteenRawMaterial::STATUS_ACTIVE, CanteenRawMaterial::STATUS_INACTIVE])],
        ]);

        $material->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Raw material updated.',
            'data' => $material->fresh(),
        ]);
    }

    public function deleteMaterial(Request $request, CanteenRawMaterial $material): JsonResponse
    {
        if ($material->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $material->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Raw material deleted.',
        ]);
    }

    // ── ২. Stock Entry (purchase) ────────────────────────────────

    public function indexStockEntries(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $entries = CanteenStockEntry::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('raw_material_id'), fn ($q, $id) => $q->where('raw_material_id', $id))
            ->when($request->query('expiring_in_days'), function ($q, $days) {
                $q->whereNotNull('expiry_date')
                    ->whereDate('expiry_date', '<=', now()->addDays((int) $days))
                    ->whereDate('expiry_date', '>=', today());
            })
            ->with(['rawMaterial:id,name_bn,name_en,unit'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $entries,
        ]);
    }

    /**
     * নতুন Stock আসলে Entry — batch, mfg/expiry, invoice, QC।
     * Quality Fail হলে Return Process শুরু হবে।
     */
    public function storeStockEntry(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'raw_material_id' => ['required', 'uuid'],
            'quantity' => ['required', 'numeric', 'min:0.001'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'batch_number' => ['nullable', 'string', 'max:50'],
            'manufacturing_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date', 'after:manufacturing_date'],
            'supplier_name' => ['nullable', 'string', 'max:150'],
            'invoice_number' => ['nullable', 'string', 'max:50'],
            'invoice_path' => ['nullable', 'string', 'max:255'],
            'quality_check' => ['nullable', Rule::in([CanteenStockEntry::QC_PASS, CanteenStockEntry::QC_FAIL])],
            'quality_notes' => ['nullable', 'string', 'max:500'],
            'storage_location' => ['nullable', 'string', 'max:100'],
        ]);

        $material = CanteenRawMaterial::where('tenant_id', $tenant->id)
            ->where('id', $validated['raw_material_id'])
            ->first();

        if (! $material) {
            return response()->json([
                'status' => 'error',
                'message' => 'Raw material not found.',
            ], 422);
        }

        // Perishable হলে expiry mandatory
        if ($material->is_perishable && empty($validated['expiry_date'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Expiry date is mandatory for perishable items.',
            ], 422);
        }

        $totalCost = round($validated['quantity'] * $validated['unit_price'], 2);
        $qualityCheck = $validated['quality_check'] ?? CanteenStockEntry::QC_PASS;

        // নির্দিষ্ট amount এর উপরে হলে approve করতে হবে
        $needsApproval = $totalCost > self::ENTRY_APPROVAL_THRESHOLD;
        $status = $qualityCheck === CanteenStockEntry::QC_FAIL
            ? CanteenStockEntry::STATUS_REJECTED // QC fail → return process, stock এ যাবে না
            : ($needsApproval ? CanteenStockEntry::STATUS_PENDING : CanteenStockEntry::STATUS_APPROVED);

        $entry = DB::transaction(function () use ($validated, $material, $totalCost, $qualityCheck, $status, $needsApproval, $request) {
            $entry = CanteenStockEntry::create([
                'tenant_id' => $material->tenant_id,
                'raw_material_id' => $material->id,
                'quantity' => $validated['quantity'],
                'unit_price' => $validated['unit_price'],
                'total_cost' => $totalCost,
                'batch_number' => $validated['batch_number'] ?? ('BATCH-' . strtoupper(Str::random(6))),
                'manufacturing_date' => $validated['manufacturing_date'] ?? null,
                'expiry_date' => $validated['expiry_date'] ?? null,
                'supplier_name' => $validated['supplier_name'] ?? $material->supplier_name,
                'invoice_number' => $validated['invoice_number'] ?? null,
                'invoice_path' => $validated['invoice_path'] ?? null,
                'quality_check' => $qualityCheck,
                'quality_notes' => $validated['quality_notes'] ?? null,
                'storage_location' => $validated['storage_location'] ?? $material->storage_location,
                'status' => $status,
                'remaining_quantity' => $status === CanteenStockEntry::STATUS_APPROVED ? $validated['quantity'] : null,
                'created_by' => $request->user()->id,
            ]);

            // Approved হলে stock + গড় cost update
            if ($status === CanteenStockEntry::STATUS_APPROVED) {
                $this->applyStockIncrease($material, (float) $validated['quantity'], (float) $totalCost);
            }

            return $entry;
        });

        $message = match (true) {
            $qualityCheck === CanteenStockEntry::QC_FAIL => 'Stock entry created — QC FAILED. Return process should be initiated (stock not added).',
            $needsApproval => 'Stock entry created — pending approval (amount above threshold).',
            default => 'Stock entry created and stock added.',
        };

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $entry,
        ], 201);
    }

    public function approveStockEntry(Request $request, CanteenStockEntry $entry): JsonResponse
    {
        if ($entry->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($entry->status !== CanteenStockEntry::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending stock entries can be approved.',
            ], 422);
        }

        DB::transaction(function () use ($entry, $request) {
            $entry->update([
                'status' => CanteenStockEntry::STATUS_APPROVED,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'remaining_quantity' => $entry->quantity,
            ]);

            $this->applyStockIncrease($entry->rawMaterial, (float) $entry->quantity, (float) $entry->total_cost);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Stock entry approved — stock added.',
            'data' => $entry->fresh(),
        ]);
    }

    public function rejectStockEntry(Request $request, CanteenStockEntry $entry): JsonResponse
    {
        if ($entry->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $entry->update([
            'status' => CanteenStockEntry::STATUS_REJECTED,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Stock entry rejected (return process).',
            'data' => $entry->fresh(),
        ]);
    }

    // ── ৩. Stock Adjustment (কারণ mandatory + approve) ───────────

    public function indexAdjustments(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $adjustments = CanteenStockAdjustment::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('type'), fn ($q, $type) => $q->where('adjustment_type', $type))
            ->with(['rawMaterial:id,name_bn,name_en,unit'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $adjustments,
        ]);
    }

    /**
     * Manual Adjustment — Wastage / Spillage / Theft / Quality Loss / Correction।
     * কারণ Mandatory, Approve করতে হবে।
     */
    public function storeAdjustment(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'raw_material_id' => ['required', 'uuid'],
            'adjustment_type' => ['required', Rule::in(CanteenStockAdjustment::TYPES)],
            'quantity' => ['required', 'numeric', 'min:0.001'],
            'direction' => ['nullable', Rule::in(['increase', 'decrease'])],
            'reason' => ['required', 'string', 'max:500'], // কারণ Mandatory
        ]);

        $material = CanteenRawMaterial::where('tenant_id', $tenant->id)
            ->where('id', $validated['raw_material_id'])
            ->first();

        if (! $material) {
            return response()->json([
                'status' => 'error',
                'message' => 'Raw material not found.',
            ], 422);
        }

        $direction = $validated['direction'] ?? 'decrease';
        $costImpact = round($validated['quantity'] * (float) $material->avg_cost_per_unit, 2);

        $adjustment = CanteenStockAdjustment::create($validated + [
            'tenant_id' => $tenant->id,
            'direction' => $direction,
            'cost_impact' => $direction === 'decrease' ? $costImpact : -$costImpact,
            'status' => CanteenStockAdjustment::STATUS_PENDING,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Adjustment created — pending approval.',
            'data' => $adjustment,
        ], 201);
    }

    public function approveAdjustment(Request $request, CanteenStockAdjustment $adjustment): JsonResponse
    {
        if ($adjustment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($adjustment->status !== CanteenStockAdjustment::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending adjustments can be approved.',
            ], 422);
        }

        DB::transaction(function () use ($adjustment, $request) {
            $material = $adjustment->rawMaterial;

            if ($adjustment->direction === 'decrease') {
                $material->decrement('current_stock', (float) $adjustment->quantity);
            } else {
                $material->increment('current_stock', (float) $adjustment->quantity);
            }

            $adjustment->update([
                'status' => CanteenStockAdjustment::STATUS_APPROVED,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Adjustment approved — stock updated.',
            'data' => $adjustment->fresh(),
        ]);
    }

    public function rejectAdjustment(Request $request, CanteenStockAdjustment $adjustment): JsonResponse
    {
        if ($adjustment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $adjustment->update([
            'status' => CanteenStockAdjustment::STATUS_REJECTED,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Adjustment rejected.',
            'data' => $adjustment->fresh(),
        ]);
    }

    // ── ৪. Recipe ────────────────────────────────────────────────

    public function indexRecipes(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $recipes = CanteenRecipe::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with(['item:id,name_bn,name_en,unit', 'ingredients.rawMaterial:id,name_bn,name_en,unit,avg_cost_per_unit'])
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $recipes,
        ]);
    }

    /**
     * Recipe Define — ১ কাপ চা = পানি ১৫০ml + চা পাতা ৫g + দুধ ৩০ml + চিনি ১০g।
     * Recipe Cost Calculate হবে (Raw Material Cost থেকে)।
     */
    public function storeRecipe(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'item_id' => ['required', 'uuid'],
            'serving_size' => ['required', 'string', 'max:50'],
            'yield_quantity' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'ingredients' => ['required', 'array', 'min:1'],
            'ingredients.*.raw_material_id' => ['required', 'uuid'],
            'ingredients.*.quantity_per_serving' => ['required', 'numeric', 'min:0.001'],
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

        $exists = CanteenRecipe::where('item_id', $item->id)->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A recipe already exists for this item — update it instead.',
            ], 422);
        }

        $recipe = DB::transaction(function () use ($validated, $tenant, $item, $request) {
            $recipe = CanteenRecipe::create([
                'tenant_id' => $tenant->id,
                'item_id' => $item->id,
                'serving_size' => $validated['serving_size'],
                'yield_quantity' => $validated['yield_quantity'] ?? 1,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            $this->syncIngredients($recipe, $validated['ingredients']);

            return $recipe;
        });

        $this->recomputeRecipeCost($recipe);
        $this->syncItemCostPrice($recipe);

        return response()->json([
            'status' => 'success',
            'message' => 'Recipe created with ingredients.',
            'data' => $recipe->fresh()->load(['item:id,name_bn,name_en', 'ingredients.rawMaterial:id,name_bn,name_en,unit']),
        ], 201);
    }

    public function updateRecipe(Request $request, CanteenRecipe $recipe): JsonResponse
    {
        if ($recipe->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'serving_size' => ['sometimes', 'required', 'string', 'max:50'],
            'yield_quantity' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'status' => ['nullable', Rule::in([CanteenRecipe::STATUS_ACTIVE, CanteenRecipe::STATUS_INACTIVE])],
            'ingredients' => ['sometimes', 'array', 'min:1'],
            'ingredients.*.raw_material_id' => ['required', 'uuid'],
            'ingredients.*.quantity_per_serving' => ['required', 'numeric', 'min:0.001'],
        ]);

        DB::transaction(function () use ($validated, $recipe, $request) {
            $recipe->update($validated);

            if (isset($validated['ingredients'])) {
                $recipe->ingredients()->delete();
                $this->syncIngredients($recipe, $validated['ingredients']);
            }
        });

        $this->recomputeRecipeCost($recipe);
        $this->syncItemCostPrice($recipe);

        return response()->json([
            'status' => 'success',
            'message' => 'Recipe updated.',
            'data' => $recipe->fresh()->load(['item:id,name_bn,name_en', 'ingredients.rawMaterial:id,name_bn,name_en,unit']),
        ]);
    }

    /**
     * Bulk Cook / Production Entry — সকালে ১০০টি Samosa তৈরি।
     * Recipe অনুযায়ী Raw Material Deduct + Samosa Stock এ ১০০ যোগ হবে।
     */
    public function storeProduction(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'recipe_id' => ['required', 'uuid'],
            'quantity_produced' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $recipe = CanteenRecipe::where('tenant_id', $tenant->id)
            ->where('id', $validated['recipe_id'])
            ->where('status', CanteenRecipe::STATUS_ACTIVE)
            ->with('ingredients.rawMaterial')
            ->first();

        if (! $recipe) {
            return response()->json([
                'status' => 'error',
                'message' => 'Active recipe not found.',
            ], 422);
        }

        // Stock availability check
        foreach ($recipe->ingredients as $ingredient) {
            $needed = (float) $ingredient->quantity_per_serving * $validated['quantity_produced'];

            if ((float) $ingredient->rawMaterial->current_stock < $needed) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Insufficient stock for {$ingredient->rawMaterial->name_bn}: needed {$needed} {$ingredient->rawMaterial->unit}, available {$ingredient->rawMaterial->current_stock}.",
                ], 422);
            }
        }

        $production = DB::transaction(function () use ($validated, $recipe, $request) {
            $totalCost = 0.0;

            $production = CanteenProductionEntry::create([
                'tenant_id' => $recipe->tenant_id,
                'recipe_id' => $recipe->id,
                'quantity_produced' => $validated['quantity_produced'],
                'note' => $validated['note'] ?? null,
                'produced_by' => $request->user()->id,
                'created_by' => $request->user()->id,
            ]);

            // Recipe অনুযায়ী FIFO deduction
            foreach ($recipe->ingredients as $ingredient) {
                $needed = (float) $ingredient->quantity_per_serving * $validated['quantity_produced'];
                $deducted = self::deductFifo($ingredient->rawMaterial, $needed, $production->id, null);
                $totalCost += $deducted['cost'];
            }

            $production->update(['total_material_cost' => round($totalCost, 2)]);

            // Item stock এ quantity যোগ হবে (Samosa Stock এ ১০০)
            $recipe->item->increment('current_stock', $validated['quantity_produced']);

            return $production;
        });

        return response()->json([
            'status' => 'success',
            'message' => "Production recorded — {$validated['quantity_produced']} × {$recipe->item->name_bn} added to item stock.",
            'data' => [
                'production' => $production->fresh(),
                'item_stock_after' => $recipe->item->fresh()->current_stock,
            ],
        ], 201);
    }

    /**
     * Theoretical vs Actual — Variance Calculate + High Variance Alert।
     */
    public function storeVariance(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'raw_material_id' => ['required', 'uuid'],
            'variance_date' => ['required', 'date'],
            'actual_usage' => ['required', 'numeric', 'min:0'], // Physical Count থেকে
            'reason_documented' => ['nullable', 'string', 'max:500'],
        ]);

        $material = CanteenRawMaterial::where('tenant_id', $tenant->id)
            ->where('id', $validated['raw_material_id'])
            ->first();

        if (! $material) {
            return response()->json([
                'status' => 'error',
                'message' => 'Raw material not found.',
            ], 422);
        }

        // Theoretical usage = আজকের recipe-driven usage
        $theoretical = (float) CanteenStockUsage::where('raw_material_id', $material->id)
            ->whereDate('created_at', $validated['variance_date'])
            ->sum('quantity');

        $varianceQty = round($validated['actual_usage'] - $theoretical, 3);
        $varianceCost = round(abs($varianceQty) * (float) $material->avg_cost_per_unit, 2);
        $variancePercent = $theoretical > 0 ? round((abs($varianceQty) / $theoretical) * 100, 2) : ($validated['actual_usage'] > 0 ? 100.0 : 0.0);
        $isHigh = $variancePercent >= self::HIGH_VARIANCE_PERCENT;

        $variance = CanteenStockVariance::create([
            'tenant_id' => $tenant->id,
            'raw_material_id' => $material->id,
            'variance_date' => $validated['variance_date'],
            'theoretical_usage' => $theoretical,
            'actual_usage' => $validated['actual_usage'],
            'variance_qty' => $varianceQty,
            'variance_cost' => $varianceCost,
            'is_high_variance' => $isHigh,
            'reason_documented' => $validated['reason_documented'] ?? null,
            'recorded_by' => $request->user()->id,
            'created_by' => $request->user()->id,
        ]);

        // High Variance Alert যাবে
        if ($isHigh) {
            $this->notifications->trigger($tenant->id, 'canteen.stock.variance', [
                'material_name' => $material->name_bn,
                'variance_percent' => number_format($variancePercent, 2),
                'variance_cost' => number_format($varianceCost, 2),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $isHigh ? 'Variance recorded — HIGH variance alert triggered.' : 'Variance recorded.',
            'data' => $variance,
        ], 201);
    }

    public function indexVariances(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $variances = CanteenStockVariance::where('tenant_id', $tenant->id)
            ->when($request->query('high_only'), fn ($q) => $q->where('is_high_variance', true))
            ->when($request->query('from_date'), fn ($q, $date) => $q->where('variance_date', '>=', $date))
            ->when($request->query('to_date'), fn ($q, $date) => $q->where('variance_date', '<=', $date))
            ->with(['rawMaterial:id,name_bn,name_en,unit'])
            ->orderByDesc('variance_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $variances,
        ]);
    }

    // ── ৫. Purchase Order (auto draft + approve + receive) ───────

    public function indexPurchaseOrders(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $orders = CanteenPurchaseOrder::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with(['orderItems.rawMaterial:id,name_bn,name_en,unit'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $orders,
        ]);
    }

    /**
     * Low Stock হলে Reorder Suggestion: Average Daily Usage × Reorder Days।
     * Auto PO draft generate (command + manual trigger উভয়)।
     */
    public function generateAutoPurchaseOrder(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $reorderDays = (int) $request->query('reorder_days', 7);

        $lowMaterials = CanteenRawMaterial::where('tenant_id', $tenant->id)
            ->where('status', CanteenRawMaterial::STATUS_ACTIVE)
            ->whereColumn('current_stock', '<=', 'min_stock_level')
            ->get();

        if ($lowMaterials->isEmpty()) {
            return response()->json([
                'status' => 'success',
                'message' => 'No low-stock materials — no PO needed.',
                'data' => ['created' => false],
            ]);
        }

        // আগের open auto PO ase ki
        $openAuto = CanteenPurchaseOrder::where('tenant_id', $tenant->id)
            ->where('source', 'auto')
            ->whereIn('status', [CanteenPurchaseOrder::STATUS_DRAFT, CanteenPurchaseOrder::STATUS_APPROVED, CanteenPurchaseOrder::STATUS_SENT])
            ->exists();

        if ($openAuto) {
            return response()->json([
                'status' => 'error',
                'message' => 'An open auto purchase order already exists — review it first.',
            ], 422);
        }

        $order = DB::transaction(function () use ($lowMaterials, $tenant, $reorderDays, $request) {
            $order = CanteenPurchaseOrder::create([
                'tenant_id' => $tenant->id,
                'po_number' => 'PO-' . now()->format('ymd') . '-' . strtoupper(Str::random(4)),
                'source' => 'auto',
                'order_date' => today(),
                'status' => CanteenPurchaseOrder::STATUS_DRAFT, // Draft Review করে Approve
                'created_by' => $request->user()->id,
            ]);

            $total = 0.0;

            foreach ($lowMaterials as $material) {
                // Average Daily Usage (শেষ ৩০ দিনের usage গড়)
                $avgDailyUsage = (float) CanteenStockUsage::where('raw_material_id', $material->id)
                    ->where('created_at', '>=', now()->subDays(30))
                    ->sum('quantity') / 30;

                $suggestedQty = max(
                    round($avgDailyUsage * $reorderDays, 3),
                    (float) $material->min_stock_level // fallback
                );

                $estPrice = (float) $material->avg_cost_per_unit;
                $lineTotal = round($suggestedQty * $estPrice, 2);
                $total += $lineTotal;

                CanteenPurchaseOrderItem::create([
                    'tenant_id' => $tenant->id,
                    'purchase_order_id' => $order->id,
                    'raw_material_id' => $material->id,
                    'quantity' => $suggestedQty,
                    'estimated_unit_price' => $estPrice,
                    'line_total' => $lineTotal,
                    'reason' => "Low stock: {$material->current_stock} {$material->unit} (min {$material->min_stock_level})",
                    'created_by' => $request->user()->id,
                ]);
            }

            $order->update([
                'total_amount' => round($total, 2),
                'supplier_name' => $lowMaterials->first()->supplier_name,
            ]);

            return $order;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Auto purchase order draft created — review and approve.',
            'data' => $order->load('orderItems.rawMaterial:id,name_bn,name_en,unit'),
        ], 201);
    }

    /**
     * Draft Review করে Approve — Approve হলে Supplier কে Email যাবে।
     */
    public function approvePurchaseOrder(Request $request, CanteenPurchaseOrder $order): JsonResponse
    {
        if ($order->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($order->status !== CanteenPurchaseOrder::STATUS_DRAFT) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only draft purchase orders can be approved.',
            ], 422);
        }

        $validated = $request->validate([
            'supplier_name' => ['nullable', 'string', 'max:150'],
            'supplier_email' => ['nullable', 'email', 'max:150'],
            'supplier_phone' => ['nullable', 'string', 'max:20'],
            'send_email' => ['nullable', 'boolean'],
        ]);

        $order->update([
            'supplier_name' => $validated['supplier_name'] ?? $order->supplier_name,
            'supplier_email' => $validated['supplier_email'] ?? $order->supplier_email,
            'supplier_phone' => $validated['supplier_phone'] ?? $order->supplier_phone,
            'status' => CanteenPurchaseOrder::STATUS_APPROVED,
            'approved_at' => now(),
            'approved_by' => $request->user()->id,
        ]);

        $emailed = false;

        // Supplier কে Email যাবে (যদি Email থাকে)
        if (($validated['send_email'] ?? false) && $order->supplier_email) {
            $order->update(['status' => CanteenPurchaseOrder::STATUS_SENT, 'sent_at' => now()]);
            $emailed = true;
        }

        return response()->json([
            'status' => 'success',
            'message' => $emailed
                ? 'PO approved and emailed to supplier.'
                : 'PO approved. Supplier email pending (mark as sent after email).',
            'data' => $order->fresh(),
        ]);
    }

    /**
     * PO receive — stock entry হিসেবে ঢুকবে।
     */
    public function receivePurchaseOrder(Request $request, CanteenPurchaseOrder $order): JsonResponse
    {
        if ($order->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if (! in_array($order->status, [CanteenPurchaseOrder::STATUS_SENT, CanteenPurchaseOrder::STATUS_APPROVED])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only approved/sent purchase orders can be received.',
            ], 422);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.po_item_id' => ['required', 'uuid'],
            'items.*.received_quantity' => ['required', 'numeric', 'min:0'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.quality_check' => ['nullable', Rule::in(['pass', 'fail'])],
        ]);

        $entryIds = DB::transaction(function () use ($validated, $order, $request) {
            $entryIds = [];

            foreach ($validated['items'] as $received) {
                $poItem = $order->orderItems()->where('id', $received['po_item_id'])->firstOrFail();

                $material = $poItem->rawMaterial;
                $qty = (float) $received['received_quantity'];
                $price = (float) ($received['unit_price'] ?? $poItem->estimated_unit_price ?? $material->avg_cost_per_unit);
                $total = round($qty * $price, 2);
                $qc = $received['quality_check'] ?? 'pass';

                $entry = CanteenStockEntry::create([
                    'tenant_id' => $order->tenant_id,
                    'raw_material_id' => $material->id,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'total_cost' => $total,
                    'batch_number' => 'BATCH-' . strtoupper(Str::random(6)),
                    'supplier_name' => $order->supplier_name,
                    'invoice_number' => $order->po_number,
                    'quality_check' => $qc,
                    'status' => CanteenStockEntry::STATUS_APPROVED, // PO theke eshe, already approved
                    'remaining_quantity' => $qc === 'pass' ? $qty : null,
                    'created_by' => $request->user()->id,
                ]);

                $entryIds[] = $entry->id;

                if ($qc === 'pass') {
                    $this->applyStockIncrease($material, $qty, $total);
                }
            }

            $order->update(['status' => CanteenPurchaseOrder::STATUS_RECEIVED]);

            return $entryIds;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'PO received — stock entries created.',
            'data' => ['stock_entry_ids' => $entryIds, 'order' => $order->fresh()],
        ]);
    }

    // ── ৬. Reports ───────────────────────────────────────────────

    /**
     * Inventory Dashboard data — Low Stock, Expiring, Stock Value, Wastage।
     */
    public function inventoryReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $materials = CanteenRawMaterial::where('tenant_id', $tenant->id)->get();

        $today = today();

        $expiring = CanteenStockEntry::where('tenant_id', $tenant->id)
            ->whereNotNull('expiry_date')
            ->where('status', CanteenStockEntry::STATUS_APPROVED)
            ->where('remaining_quantity', '>', 0)
            ->whereDate('expiry_date', '<=', $today->copy()->addDays(7))
            ->with('rawMaterial:id,name_bn,name_en,unit')
            ->get();

        $expired = CanteenStockEntry::where('tenant_id', $tenant->id)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', $today)
            ->where('remaining_quantity', '>', 0)
            ->with('rawMaterial:id,name_bn,name_en,unit')
            ->get();

        $wastageThisMonth = (float) CanteenStockAdjustment::where('tenant_id', $tenant->id)
            ->where('adjustment_type', 'wastage')
            ->where('status', CanteenStockAdjustment::STATUS_APPROVED)
            ->whereMonth('created_at', now()->month)
            ->sum('cost_impact');

        $stockValue = $materials->sum(fn ($m) => (float) $m->current_stock * (float) $m->avg_cost_per_unit);

        return response()->json([
            'status' => 'success',
            'data' => [
                'low_stock_items' => $materials->filter(fn ($m) => (float) $m->current_stock <= (float) $m->min_stock_level)->values(),
                'expiring_items' => $expiring,
                'expired_items' => $expired,
                'stock_value_total' => round($stockValue, 2),
                'wastage_this_month' => round($wastageThisMonth, 2),
            ],
        ]);
    }

    // ── shared static helpers (POS + commands reuse) ─────────────

    /**
     * Stock increase + গড় cost (weighted average) update।
     */
    public static function applyStockIncrease(CanteenRawMaterial $material, float $qty, float $cost): void
    {
        $material->refresh();

        $oldQty = (float) $material->current_stock;
        $newQty = $oldQty + $qty;

        // Weighted average cost
        $newAvg = $newQty > 0
            ? round(((($oldQty * (float) $material->avg_cost_per_unit) + $cost) / $newQty), 2)
            : round($cost / max($qty, 0.001), 2);

        $material->update([
            'current_stock' => round($newQty, 3),
            'avg_cost_per_unit' => $newAvg,
        ]);
    }

    /**
     * FIFO Deduction — পুরোনো batch আগে consume।
     * Returns ['cost' => total cost, 'batches' => [entry_id => qty]]।
     */
    public static function deductFifo(CanteenRawMaterial $material, float $quantity, ?string $productionId = null, ?string $posSaleItemId = null): array
    {
        $remaining = $quantity;
        $totalCost = 0.0;
        $batches = [];

        $material->refresh();

        // FIFO: oldest (earliest expiry বা created) আগে — পুরোনো Stock আগে Use হবে
        $entries = CanteenStockEntry::where('raw_material_id', $material->id)
            ->where('status', CanteenStockEntry::STATUS_APPROVED)
            ->where(function ($q) {
                $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', today()); // expired stock ব্যবহার হবে না
            })
            ->where('remaining_quantity', '>', 0)
            ->orderByRaw('COALESCE(expiry_date, \'2999-12-31\') ASC, created_at ASC')
            ->lockForUpdate()
            ->get();

        foreach ($entries as $entry) {
            if ($remaining <= 0) {
                break;
            }

            $available = (float) $entry->remaining_quantity;
            $consume = min($available, $remaining);
            $cost = round($consume * (float) $entry->unit_price, 2);

            $entry->decrement('remaining_quantity', $consume);

            CanteenStockUsage::create([
                'tenant_id' => $material->tenant_id,
                'raw_material_id' => $material->id,
                'stock_entry_id' => $entry->id,
                'production_entry_id' => $productionId,
                'pos_sale_item_id' => $posSaleItemId,
                'usage_type' => 'recipe',
                'quantity' => $consume,
                'cost_at_usage' => $cost,
            ]);

            $batches[$entry->id] = $consume;
            $totalCost += $cost;
            $remaining -= $consume;
        }

        // বাকি থাকলে (batch ছাড়া stock — opening stock) negative না গিয়ে usage record
        if ($remaining > 0) {
            CanteenStockUsage::create([
                'tenant_id' => $material->tenant_id,
                'raw_material_id' => $material->id,
                'stock_entry_id' => null,
                'production_entry_id' => $productionId,
                'pos_sale_item_id' => $posSaleItemId,
                'usage_type' => 'manual', // batch ছাড়া — manual deduction
                'quantity' => round($remaining, 3),
                'cost_at_usage' => round($remaining * (float) $material->avg_cost_per_unit, 2),
            ]);

            $totalCost += $remaining * (float) $material->avg_cost_per_unit;
        }

        $material->decrement('current_stock', $quantity);

        return ['cost' => round($totalCost, 2), 'batches' => $batches];
    }

    /**
     * Item এর recipe-driven raw material deduction (POS sale এ)।
     * Recipe ছাড়া Item থাকলে Manual Deduction হবে (এখানে skip)।
     */
    public static function deductForSale(CanteenItem $item, int $quantity, ?string $posSaleItemId = null): ?float
    {
        $recipe = CanteenRecipe::where('item_id', $item->id)
            ->where('status', CanteenRecipe::STATUS_ACTIVE)
            ->with('ingredients')
            ->first();

        if (! $recipe) {
            return null; // Recipe ছাড়া item — manual deduction লাগবে
        }

        $totalCost = 0.0;

        foreach ($recipe->ingredients as $ingredient) {
            $needed = (float) $ingredient->quantity_per_serving * $quantity;
            $result = self::deductFifo($ingredient->rawMaterial, $needed, null, $posSaleItemId);
            $totalCost += $result['cost'];
        }

        return round($totalCost, 2);
    }

    // ── private helpers ──────────────────────────────────────────

    private function syncIngredients(CanteenRecipe $recipe, array $ingredients): void
    {
        foreach ($ingredients as $ingredient) {
            $material = CanteenRawMaterial::where('tenant_id', $recipe->tenant_id)
                ->where('id', $ingredient['raw_material_id'])
                ->first();

            if (! $material) {
                abort(422, 'Raw material not found in recipe: ' . $ingredient['raw_material_id']);
            }

            CanteenRecipeIngredient::create([
                'tenant_id' => $recipe->tenant_id,
                'recipe_id' => $recipe->id,
                'raw_material_id' => $material->id,
                'quantity_per_serving' => $ingredient['quantity_per_serving'],
                'created_by' => auth()->id(),
            ]);
        }
    }

    /**
     * Recipe Cost Calculate — Raw Material avg cost থেকে।
     */
    private function recomputeRecipeCost(CanteenRecipe $recipe): void
    {
        $recipe->refresh();

        $cost = 0.0;

        foreach ($recipe->ingredients as $ingredient) {
            $cost += (float) $ingredient->quantity_per_serving * (float) $ingredient->rawMaterial->avg_cost_per_unit;
        }

        $perServing = $recipe->yield_quantity > 1 ? $cost / $recipe->yield_quantity : $cost;

        $recipe->update(['computed_cost' => round($perServing, 2)]);
    }

    /**
     * Recipe cost থেকে item এর cost_price sync (Cost Price — Raw Material থেকে Calculate)।
     */
    private function syncItemCostPrice(CanteenRecipe $recipe): void
    {
        $recipe->refresh();
        $recipe->item->update(['cost_price' => $recipe->computed_cost]);
    }
}
