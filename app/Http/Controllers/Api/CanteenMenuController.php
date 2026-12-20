<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Allergy;
use App\Models\CanteenCategory;
use App\Models\CanteenItem;
use App\Models\CanteenItemAllergen;
use App\Models\CanteenItemNutrition;
use App\Models\CanteenItemVariant;
use App\Models\Student;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Canteen Management', description: 'Canteen menu (categories, items, nutrition, allergens), daily menus, weekly meal plans, pricing, digital wallet, POS, inventory, vendors, residential meals, and P&L.', weight: 100)]
class CanteenMenuController extends Controller
{
    // ── ১. Categories ─────────────────────────────────────────────

    public function indexCategories(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $categories = CanteenCategory::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->withCount(['items'])
            ->orderBy('display_order')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $categories,
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name_bn' => ['required', 'string', 'max:100'],
            'name_en' => ['required', 'string', 'max:100'],
            'icon' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:20'],
            'display_order' => ['nullable', 'integer', 'min:0'],
            'available_from' => ['nullable', 'date_format:H:i'],
            'available_to' => ['nullable', 'date_format:H:i'],
            'status' => ['nullable', Rule::in([CanteenCategory::STATUS_ACTIVE, CanteenCategory::STATUS_INACTIVE])],
        ]);

        $exists = CanteenCategory::where('tenant_id', $tenant->id)
            ->where('name_en', $validated['name_en'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A category with this English name already exists.',
            ], 422);
        }

        $category = CanteenCategory::create($validated + [
            'tenant_id' => $tenant->id,
            'display_order' => $validated['display_order'] ?? (int) CanteenCategory::where('tenant_id', $tenant->id)->max('display_order') + 1,
            'status' => $validated['status'] ?? CanteenCategory::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Category created.',
            'data' => $category,
        ], 201);
    }

    public function showCategory(Request $request, CanteenCategory $category): JsonResponse
    {
        if ($category->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $category->loadCount('items'),
        ]);
    }

    public function updateCategory(Request $request, CanteenCategory $category): JsonResponse
    {
        if ($category->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'name_bn' => ['sometimes', 'required', 'string', 'max:100'],
            'name_en' => ['sometimes', 'required', 'string', 'max:100'],
            'icon' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:20'],
            'display_order' => ['nullable', 'integer', 'min:0'],
            'available_from' => ['nullable', 'date_format:H:i'],
            'available_to' => ['nullable', 'date_format:H:i'],
            'status' => ['sometimes', 'required', Rule::in([CanteenCategory::STATUS_ACTIVE, CanteenCategory::STATUS_INACTIVE])],
        ]);

        if (($validated['name_en'] ?? null) && $validated['name_en'] !== $category->name_en) {
            $exists = CanteenCategory::where('tenant_id', $category->tenant_id)
                ->where('name_en', $validated['name_en'])
                ->where('id', '!=', $category->id)
                ->exists();

            if ($exists) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'A category with this English name already exists.',
                ], 422);
            }
        }

        $category->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Category updated.',
            'data' => $category->fresh(),
        ]);
    }

    public function deleteCategory(Request $request, CanteenCategory $category): JsonResponse
    {
        if ($category->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $itemCount = CanteenItem::where('category_id', $category->id)->count();

        if ($itemCount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete: {$itemCount} items belong to this category. Move or delete them first.",
            ], 422);
        }

        $category->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Category deleted.',
        ]);
    }

    /**
     * Drag-and-drop category reorder (ordered list of category IDs).
     */
    public function reorderCategories(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'category_ids' => ['required', 'array', 'min:1'],
            'category_ids.*' => ['required', 'uuid'],
        ]);

        $categories = CanteenCategory::where('tenant_id', $tenant->id)
            ->whereIn('id', $validated['category_ids'])
            ->get();

        if ($categories->count() !== count($validated['category_ids'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Some categories were not found for this tenant.',
            ], 422);
        }

        DB::transaction(function () use ($validated, $categories) {
            foreach ($validated['category_ids'] as $index => $categoryId) {
                $categories->firstWhere('id', $categoryId)->update(['display_order' => $index + 1]);
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Category order updated.',
        ]);
    }

    // ── ২. Items ──────────────────────────────────────────────────

    public function indexItems(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $items = CanteenItem::where('tenant_id', $tenant->id)
            ->whereHas('category', function ($q) use ($request) {
                // Category inactive হলে সব Item hide
                if (! $request->query('include_inactive_category')) {
                    $q->where('status', CanteenCategory::STATUS_ACTIVE);
                }
            })
            ->when($request->query('category_id'), fn ($q, $categoryId) => $q->where('category_id', $categoryId))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('item_type'), fn ($q, $type) => $q->where('item_type', $type))
            ->when($request->query('food_type'), fn ($q, $type) => $q->where('food_type', $type))
            ->when($request->query('search'), function ($q, $search) {
                $q->where(function ($w) use ($search) {
                    $w->where('name_bn', 'ilike', "%{$search}%")
                        ->orWhere('name_en', 'ilike', "%{$search}%")
                        ->orWhere('sku', 'ilike', "%{$search}%")
                        ->orWhere('barcode', $search);
                });
            })
            ->with(['category:id,name_bn,name_en,color,icon', 'allergens:id,item_id,allergen,custom_name'])
            ->withCount('variants')
            ->orderBy('name_en')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    public function storeItem(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'category_id' => ['required', 'uuid'],
            'name_bn' => ['required', 'string', 'max:150'],
            'name_en' => ['required', 'string', 'max:150'],
            'sku' => ['nullable', 'string', 'max:50'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'item_type' => ['required', Rule::in(CanteenItem::ITEM_TYPES)],
            'food_type' => ['required', Rule::in(CanteenItem::FOOD_TYPES)],
            'unit' => ['required', Rule::in(CanteenItem::UNITS)],
            'student_price' => ['required', 'numeric', 'min:0'],
            'staff_price' => ['nullable', 'numeric', 'min:0'],
            'visitor_price' => ['nullable', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:50'],
            'barcode_format' => ['nullable', Rule::in(['EAN13', 'CODE128', 'QR'])],
            'min_stock_alert' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in([
                CanteenItem::STATUS_AVAILABLE, CanteenItem::STATUS_OUT_OF_STOCK,
                CanteenItem::STATUS_SEASONAL, CanteenItem::STATUS_DISCONTINUED,
            ])],
            'available_days' => ['nullable', 'array'],
            'available_days.*' => ['string', Rule::in(['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'])],
            'available_from' => ['nullable', 'date_format:H:i'],
            'available_to' => ['nullable', 'date_format:H:i'],
            'bulk_min_qty' => ['nullable', 'numeric', 'min:1'],
            'bulk_price' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $category = CanteenCategory::where('tenant_id', $tenant->id)
            ->where('id', $validated['category_id'])
            ->first();

        if (! $category) {
            return response()->json([
                'status' => 'error',
                'message' => 'Category not found.',
            ], 422);
        }

        if (($validated['sku'] ?? null) !== null) {
            $exists = CanteenItem::where('tenant_id', $tenant->id)
                ->where('sku', $validated['sku'])
                ->exists();

            if ($exists) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'An item with this SKU already exists.',
                ], 422);
            }
        }

        $item = CanteenItem::create($validated + [
            'tenant_id' => $tenant->id,
            'status' => $validated['status'] ?? CanteenItem::STATUS_AVAILABLE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Item created.',
            'data' => $item,
        ], 201);
    }

    public function showItem(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $item->load([
                'category:id,name_bn,name_en,color,icon',
                'variants',
                'nutrition',
                'allergens:id,item_id,allergen,custom_name',
                'priceChanges' => fn ($q) => $q->orderByDesc('created_at')->limit(20),
            ]),
        ]);
    }

    public function updateItem(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'category_id' => ['sometimes', 'required', 'uuid'],
            'name_bn' => ['sometimes', 'required', 'string', 'max:150'],
            'name_en' => ['sometimes', 'required', 'string', 'max:150'],
            'sku' => ['nullable', 'string', 'max:50'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'item_type' => ['sometimes', 'required', Rule::in(CanteenItem::ITEM_TYPES)],
            'food_type' => ['sometimes', 'required', Rule::in(CanteenItem::FOOD_TYPES)],
            'unit' => ['sometimes', 'required', Rule::in(CanteenItem::UNITS)],
            'student_price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'staff_price' => ['nullable', 'numeric', 'min:0'],
            'visitor_price' => ['nullable', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:50'],
            'barcode_format' => ['nullable', Rule::in(['EAN13', 'CODE128', 'QR'])],
            'min_stock_alert' => ['nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', 'required', Rule::in([
                CanteenItem::STATUS_AVAILABLE, CanteenItem::STATUS_OUT_OF_STOCK,
                CanteenItem::STATUS_SEASONAL, CanteenItem::STATUS_DISCONTINUED,
            ])],
            'available_days' => ['nullable', 'array'],
            'available_days.*' => ['string', Rule::in(['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'])],
            'available_from' => ['nullable', 'date_format:H:i'],
            'available_to' => ['nullable', 'date_format:H:i'],
            'bulk_min_qty' => ['nullable', 'numeric', 'min:1'],
            'bulk_price' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        if (isset($validated['category_id'])) {
            $category = CanteenCategory::where('tenant_id', $item->tenant_id)
                ->where('id', $validated['category_id'])
                ->first();

            if (! $category) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Category not found.',
                ], 422);
            }
        }

        if (($validated['sku'] ?? null) !== null && $validated['sku'] !== $item->sku) {
            $exists = CanteenItem::where('tenant_id', $item->tenant_id)
                ->where('sku', $validated['sku'])
                ->where('id', '!=', $item->id)
                ->exists();

            if ($exists) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'An item with this SKU already exists.',
                ], 422);
            }
        }

        $item->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Item updated.',
            'data' => $item->fresh(),
        ]);
    }

    public function deleteItem(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $item->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Item deleted.',
        ]);
    }

    /**
     * Barcode lookup — POS scan support.
     */
    public function lookupBarcode(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'barcode' => ['required', 'string', 'max:50'],
        ]);

        $item = CanteenItem::where('tenant_id', $tenant->id)
            ->where('barcode', $validated['barcode'])
            ->with(['variants', 'allergens:id,item_id,allergen,custom_name'])
            ->first();

        if (! $item) {
            // Variant barcode check
            $variant = CanteenItemVariant::where('tenant_id', $tenant->id)
                ->where('barcode', $validated['barcode'])
                ->with(['item', 'item.allergens:id,item_id,allergen,custom_name'])
                ->first();

            if ($variant) {
                return response()->json([
                    'status' => 'success',
                    'data' => [
                        'match_type' => 'variant',
                        'item' => $variant->item,
                        'variant' => $variant,
                    ],
                ]);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Unknown barcode — no item found.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'match_type' => 'item',
                'item' => $item,
            ],
        ]);
    }

    // ── ৩. Item Variants ──────────────────────────────────────────

    public function indexVariants(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $item->variants()->orderBy('display_order')->get(),
        ]);
    }

    public function storeVariant(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'variant_name' => ['required', 'string', 'max:100'],
            'price' => ['required', 'numeric', 'min:0'],
            'staff_price' => ['nullable', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'sku' => ['nullable', 'string', 'max:50'],
            'barcode' => ['nullable', 'string', 'max:50'],
            'is_available' => ['nullable', 'boolean'],
            'display_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $exists = $item->variants()->where('variant_name', $validated['variant_name'])->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'This variant already exists for the item.',
            ], 422);
        }

        $variant = CanteenItemVariant::create($validated + [
            'tenant_id' => $item->tenant_id,
            'item_id' => $item->id,
            'is_available' => $validated['is_available'] ?? true,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Variant created.',
            'data' => $variant,
        ], 201);
    }

    public function updateVariant(Request $request, CanteenItemVariant $variant): JsonResponse
    {
        if ($variant->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'variant_name' => ['sometimes', 'required', 'string', 'max:100'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'staff_price' => ['nullable', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'sku' => ['nullable', 'string', 'max:50'],
            'barcode' => ['nullable', 'string', 'max:50'],
            'is_available' => ['nullable', 'boolean'],
            'display_order' => ['nullable', 'integer', 'min:0'],
        ]);

        if (($validated['variant_name'] ?? null) && $validated['variant_name'] !== $variant->variant_name) {
            $exists = CanteenItemVariant::where('item_id', $variant->item_id)
                ->where('variant_name', $validated['variant_name'])
                ->where('id', '!=', $variant->id)
                ->exists();

            if ($exists) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This variant already exists for the item.',
                ], 422);
            }
        }

        $variant->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Variant updated.',
            'data' => $variant->fresh(),
        ]);
    }

    public function deleteVariant(Request $request, CanteenItemVariant $variant): JsonResponse
    {
        if ($variant->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $variant->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Variant deleted.',
        ]);
    }

    // ── ৪. Nutrition (upsert per item) ────────────────────────────

    public function showNutrition(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $item->nutrition,
        ]);
    }

    public function updateNutrition(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'serving_size' => ['nullable', 'string', 'max:50'],
            'calories_kcal' => ['nullable', 'numeric', 'min:0'],
            'protein_g' => ['nullable', 'numeric', 'min:0'],
            'carbohydrates_g' => ['nullable', 'numeric', 'min:0'],
            'fat_g' => ['nullable', 'numeric', 'min:0'],
            'fiber_g' => ['nullable', 'numeric', 'min:0'],
            'sugar_g' => ['nullable', 'numeric', 'min:0'],
            'sodium_mg' => ['nullable', 'numeric', 'min:0'],
            'vitamins' => ['nullable', 'array'],
            'vitamins.*' => ['string', 'max:100'],
        ]);

        $nutrition = CanteenItemNutrition::updateOrCreate(
            ['item_id' => $item->id, 'tenant_id' => $item->tenant_id],
            $validated + ['created_by' => $request->user()->id],
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Nutrition info saved.',
            'data' => $nutrition->fresh(),
        ]);
    }

    // ── ৫. Allergens ──────────────────────────────────────────────

    public function storeAllergen(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'allergen' => ['required', Rule::in(CanteenItem::ALLERGENS)],
            'custom_name' => ['required_if:allergen,custom', 'nullable', 'string', 'max:100'],
        ]);

        $exists = $item->allergens()
            ->where('allergen', $validated['allergen'])
            ->where('custom_name', $validated['custom_name'] ?? null)
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'This allergen is already marked on the item.',
            ], 422);
        }

        $allergen = CanteenItemAllergen::create($validated + [
            'tenant_id' => $item->tenant_id,
            'item_id' => $item->id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Allergen marked.',
            'data' => $allergen,
        ], 201);
    }

    public function deleteAllergen(Request $request, CanteenItemAllergen $allergen): JsonResponse
    {
        if ($allergen->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $allergen->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Allergen removed.',
        ]);
    }

    /**
     * Student Health Record এর Allergy এর সাথে Item এর Allergen match করলে Alert.
     */
    public function checkAllergenMatch(Request $request, CanteenItem $item): JsonResponse
    {
        if ($item->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
        ]);

        $student = Student::where('tenant_id', $item->tenant_id)
            ->where('id', $validated['student_id'])
            ->first();

        if (! $student) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student not found.',
            ], 422);
        }

        // Item allergen keyword map (English + বাংলা)
        $keywordMap = [
            'gluten' => ['gluten', 'wheat', 'গম'],
            'dairy' => ['milk', 'dairy', 'lactose', 'দুধ'],
            'eggs' => ['egg', 'ডিম'],
            'nuts' => ['nut', 'peanut', 'cashew', 'almond', 'বাদাম'],
            'fish_seafood' => ['fish', 'seafood', 'shrimp', 'prawn', 'মাছ', 'চিংড়ি'],
            'soy' => ['soy', 'soya', 'সয়া'],
            'sesame' => ['sesame', 'তিল'],
        ];

        $itemAllergens = $item->allergens;

        $studentAllergies = Allergy::where('student_id', $student->id)
            ->where('is_active', true)
            ->get();

        $matches = [];

        foreach ($itemAllergens as $itemAllergen) {
            $keywords = $itemAllergen->allergen === 'custom'
                ? [mb_strtolower($itemAllergen->custom_name ?? '')]
                : ($keywordMap[$itemAllergen->allergen] ?? []);

            foreach ($studentAllergies as $allergy) {
                $haystack = mb_strtolower(($allergy->allergy_name ?? '') . ' ' . ($allergy->allergy_type ?? ''));

                foreach ($keywords as $keyword) {
                    if ($keyword !== '' && str_contains($haystack, $keyword)) {
                        $matches[] = [
                            'item_allergen' => $itemAllergen->allergen === 'custom' ? $itemAllergen->custom_name : $itemAllergen->allergen,
                            'student_allergy' => $allergy->allergy_name,
                            'severity' => $allergy->severity,
                            'reaction' => $allergy->reaction,
                        ];

                        break 2;
                    }
                }
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'student' => ['id' => $student->id, 'name' => $student->name_en],
                'item' => ['id' => $item->id, 'name' => $item->name_bn],
                'has_match' => count($matches) > 0,
                'matches' => $matches,
                'warning' => count($matches) > 0
                    ? "সতর্কতা: {$student->name_en} এর allergy এর সাথে এই item এর allergen match করছে।"
                    : null,
            ],
        ]);
    }
}
