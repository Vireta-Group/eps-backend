<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CanteenDailyMenu;
use App\Models\CanteenDailyMenuItem;
use App\Models\CanteenItem;
use App\Models\CanteenWeeklyPlan;
use App\Models\CanteenWeeklyPlanItem;
use App\Models\CanteenWeeklyPlanTemplate;
use App\Models\CanteenWeeklyPlanTemplateItem;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Canteen Management')]
class CanteenDailyMenuController extends Controller
{
    public function __construct(protected NotificationEngine $notifications) {}

    // ── ৩. Daily Menu ─────────────────────────────────────────────

    public function indexMenus(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $menus = CanteenDailyMenu::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('from_date'), fn ($q, $date) => $q->where('menu_date', '>=', $date))
            ->when($request->query('to_date'), fn ($q, $date) => $q->where('menu_date', '<=', $date))
            ->withCount('menuItems')
            ->orderByDesc('menu_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $menus,
        ]);
    }

    public function storeMenu(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'menu_date' => ['required', 'date'],
            'special_offer' => ['nullable', 'string', 'max:255'],
            'show_on_display_board' => ['nullable', 'boolean'],
            'items' => ['nullable', 'array'],
            'items.*.item_id' => ['required_with:items', 'uuid'],
            'items.*.variant_id' => ['nullable', 'uuid'],
            'items.*.meal_type' => ['required_with:items', Rule::in(CanteenDailyMenu::MEAL_TYPES)],
            'items.*.display_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        $exists = CanteenDailyMenu::where('tenant_id', $tenant->id)
            ->where('menu_date', $validated['menu_date'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A menu for this date already exists.',
            ], 422);
        }

        $menu = DB::transaction(function () use ($validated, $tenant, $request) {
            $menu = CanteenDailyMenu::create([
                'tenant_id' => $tenant->id,
                'menu_date' => $validated['menu_date'],
                'special_offer' => $validated['special_offer'] ?? null,
                'show_on_display_board' => $validated['show_on_display_board'] ?? false,
                'created_by' => $request->user()->id,
            ]);

            foreach ($validated['items'] ?? [] as $entry) {
                $this->attachMenuItem($tenant->id, $menu->id, $entry, $request->user()->id);
            }

            return $menu;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Daily menu created (draft). Publish it to notify students and parents.',
            'data' => $menu->load(['menuItems.item:id,name_bn,name_en,student_price,photo_path,status', 'menuItems.variant:id,item_id,variant_name,price']),
        ], 201);
    }

    public function showMenu(Request $request, CanteenDailyMenu $menu): JsonResponse
    {
        if ($menu->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $menu->load([
                'menuItems.item:id,name_bn,name_en,student_price,photo_path,status,item_type',
                'menuItems.item.allergens:id,item_id,allergen,custom_name',
                'menuItems.variant:id,item_id,variant_name,price',
            ]),
        ]);
    }

    /**
     * Menu update করা যাবে (কারণসহ)।
     */
    public function updateMenu(Request $request, CanteenDailyMenu $menu): JsonResponse
    {
        if ($menu->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'special_offer' => ['nullable', 'string', 'max:255'],
            'show_on_display_board' => ['nullable', 'boolean'],
            'update_reason' => ['required', 'string', 'max:255'], // কারণসহ update
            'items' => ['nullable', 'array'],
            'items.*.item_id' => ['required_with:items', 'uuid'],
            'items.*.variant_id' => ['nullable', 'uuid'],
            'items.*.meal_type' => ['required_with:items', Rule::in(CanteenDailyMenu::MEAL_TYPES)],
            'items.*.display_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($validated, $menu, $request) {
            $menu->update([
                'special_offer' => $validated['special_offer'] ?? $menu->special_offer,
                'show_on_display_board' => $validated['show_on_display_board'] ?? $menu->show_on_display_board,
                'update_reason' => $validated['update_reason'],
            ]);

            if (isset($validated['items'])) {
                $menu->menuItems()->delete();

                foreach ($validated['items'] as $entry) {
                    $this->attachMenuItem($menu->tenant_id, $menu->id, $entry, $request->user()->id);
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Menu updated with reason.',
            'data' => $menu->fresh()->load(['menuItems.item:id,name_bn,name_en,student_price,photo_path,status']),
        ]);
    }

    public function deleteMenu(Request $request, CanteenDailyMenu $menu): JsonResponse
    {
        if ($menu->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $menu->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Daily menu deleted.',
        ]);
    }

    /**
     * Single item attach on a menu.
     */
    public function attachMenuItems(Request $request, CanteenDailyMenu $menu): JsonResponse
    {
        if ($menu->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', 'uuid'],
            'items.*.variant_id' => ['nullable', 'uuid'],
            'items.*.meal_type' => ['required', Rule::in(CanteenDailyMenu::MEAL_TYPES)],
            'items.*.display_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        $attached = DB::transaction(function () use ($validated, $menu, $request) {
            $count = 0;

            foreach ($validated['items'] as $entry) {
                $this->attachMenuItem($menu->tenant_id, $menu->id, $entry, $request->user()->id);
                $count++;
            }

            return $count;
        });

        return response()->json([
            'status' => 'success',
            'message' => "{$attached} item(s) added to menu.",
            'data' => $menu->fresh()->menuItems,
        ]);
    }

    public function detachMenuItem(Request $request, CanteenDailyMenuItem $menuItem): JsonResponse
    {
        if ($menuItem->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $menuItem->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Item removed from menu.',
        ]);
    }

    /**
     * Menu Publish হলে Student ও Parent কে Notification পাঠানো যাবে।
     */
    public function publishMenu(Request $request, CanteenDailyMenu $menu): JsonResponse
    {
        if ($menu->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($menu->status === CanteenDailyMenu::STATUS_PUBLISHED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Menu is already published.',
            ], 422);
        }

        if ($menu->menuItems()->count() === 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot publish an empty menu — add items first.',
            ], 422);
        }

        $menu->update(['status' => CanteenDailyMenu::STATUS_PUBLISHED]);

        $this->notifications->trigger($menu->tenant_id, 'canteen.menu.published', [
            'menu_date' => $menu->menu_date->format('d-m-Y'),
            'special_offer_line' => $menu->special_offer ? " Special Offer: {$menu->special_offer}।" : '',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Menu published — visible to students, parents, and display board.',
            'data' => $menu->fresh(),
        ]);
    }

    /**
     * Previous Day এর Menu Copy করার সুবিধা।
     */
    public function copyPreviousDay(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'menu_date' => ['required', 'date'], // নতুন যে date এ menu বানাতে হবে
        ]);

        $targetExists = CanteenDailyMenu::where('tenant_id', $tenant->id)
            ->where('menu_date', $validated['menu_date'])
            ->exists();

        if ($targetExists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A menu already exists for the target date.',
            ], 422);
        }

        $source = CanteenDailyMenu::where('tenant_id', $tenant->id)
            ->where('menu_date', '<', $validated['menu_date'])
            ->orderByDesc('menu_date')
            ->with('menuItems')
            ->first();

        if (! $source) {
            return response()->json([
                'status' => 'error',
                'message' => 'No previous menu found to copy.',
            ], 404);
        }

        $menu = DB::transaction(function () use ($validated, $tenant, $source, $request) {
            $menu = CanteenDailyMenu::create([
                'tenant_id' => $tenant->id,
                'menu_date' => $validated['menu_date'],
                'special_offer' => $source->special_offer,
                'show_on_display_board' => $source->show_on_display_board,
                'created_by' => $request->user()->id,
            ]);

            foreach ($source->menuItems as $sourceItem) {
                CanteenDailyMenuItem::create([
                    'tenant_id' => $tenant->id,
                    'daily_menu_id' => $menu->id,
                    'item_id' => $sourceItem->item_id,
                    'variant_id' => $sourceItem->variant_id,
                    'meal_type' => $sourceItem->meal_type,
                    'display_price' => $sourceItem->display_price,
                    'created_by' => $request->user()->id,
                ]);
            }

            return $menu;
        });

        return response()->json([
            'status' => 'success',
            'message' => "Menu copied from {$source->menu_date->format('d-m-Y')}.",
            'data' => $menu->loadCount('menuItems'),
        ], 201);
    }

    /**
     * Weekly Plan থেকে Auto-populate (doc: Item List থেকে / Weekly Plan থেকে).
     */
    public function populateFromPlan(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'menu_date' => ['required', 'date'],
            'plan_id' => ['required', 'uuid'],
        ]);

        $plan = CanteenWeeklyPlan::where('tenant_id', $tenant->id)
            ->where('id', $validated['plan_id'])
            ->first();

        if (! $plan) {
            return response()->json([
                'status' => 'error',
                'message' => 'Weekly plan not found.',
            ], 422);
        }

        $targetExists = CanteenDailyMenu::where('tenant_id', $tenant->id)
            ->where('menu_date', $validated['menu_date'])
            ->exists();

        if ($targetExists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A menu already exists for this date.',
            ], 422);
        }

        // PHP day-of-week: 0=Sunday … 6=Saturday; Plan: 1=সোম … 7=রবি
        $phpDow = Carbon::parse($validated['menu_date'])->dayOfWeek;
        $planDay = $phpDow === 0 ? 7 : $phpDow;

        $planItems = $plan->planItems()->where('day_of_week', $planDay)->get();

        $menu = DB::transaction(function () use ($validated, $tenant, $plan, $planItems, $request) {
            $menu = CanteenDailyMenu::create([
                'tenant_id' => $tenant->id,
                'menu_date' => $validated['menu_date'],
                'created_by' => $request->user()->id,
            ]);

            foreach ($planItems as $planItem) {
                CanteenDailyMenuItem::create([
                    'tenant_id' => $tenant->id,
                    'daily_menu_id' => $menu->id,
                    'item_id' => $planItem->item_id,
                    'meal_type' => $planItem->meal_type,
                    'created_by' => $request->user()->id,
                ]);
            }

            return $menu;
        });

        return response()->json([
            'status' => 'success',
            'message' => "Menu auto-populated from plan (day {$planDay}).",
            'data' => $menu->loadCount('menuItems'),
        ], 201);
    }

    /**
     * Student App এ আজকের Menu — category অনুযায়ী সাজানো, price স্পষ্ট,
     * out-of-stock grayed, allergen info সহ।
     */
    public function todayMenu(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $date = $request->query('date', now($tenant->timezone ?? config('app.timezone'))->toDateString());

        $menu = CanteenDailyMenu::where('tenant_id', $tenant->id)
            ->where('menu_date', $date)
            ->where('status', CanteenDailyMenu::STATUS_PUBLISHED)
            ->with([
                'menuItems.item:id,category_id,name_bn,name_en,student_price,photo_path,status,item_type,unit',
                'menuItems.item.allergens:id,item_id,allergen,custom_name',
                'menuItems.variant:id,item_id,variant_name,price',
            ])
            ->first();

        if (! $menu) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'date' => $date,
                    'published' => false,
                    'message' => 'আজকের কোনো menu publish করা হয়নি।',
                    'categories' => [],
                ],
            ]);
        }

        // Category অনুযায়ী group করা
        $items = $menu->menuItems->map(function ($menuItem) {
            $item = $menuItem->item;

            return [
                'menu_item_id' => $menuItem->id,
                'meal_type' => $menuItem->meal_type,
                'item_id' => $item->id,
                'name_bn' => $item->name_bn,
                'name_en' => $item->name_en,
                'category' => $item->category?->name_bn,
                'photo' => $item->photo_path,
                'price' => $menuItem->display_price
                    ?? ($menuItem->variant?->price ?? $item->student_price),
                'unit' => $item->unit,
                'item_type' => $item->item_type,
                'out_of_stock' => $item->status === CanteenItem::STATUS_OUT_OF_STOCK, // grayed out
                'variant' => $menuItem->variant?->variant_name,
                'allergens' => $item->allergens->map(fn ($a) => $a->allergen === 'custom' ? $a->custom_name : $a->allergen),
                'allergen_warning' => $item->allergens->isNotEmpty(),
            ];
        });

        $byMealType = $items->groupBy('meal_type')->map(fn ($group) => $group->values());

        return response()->json([
            'status' => 'success',
            'data' => [
                'date' => $date,
                'published' => true,
                'special_offer' => $menu->special_offer,
                'display_board' => $menu->show_on_display_board,
                'meal_types' => $byMealType,
                'items' => $items->values(),
            ],
        ]);
    }

    // ── ৪. Weekly Meal Plan ───────────────────────────────────────

    public function indexPlans(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $plans = CanteenWeeklyPlan::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('plan_type'), fn ($q, $type) => $q->where('plan_type', $type))
            ->withCount('planItems')
            ->orderByDesc('week_start')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $plans,
        ]);
    }

    public function storePlan(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'plan_name' => ['required', 'string', 'max:150'],
            'plan_type' => ['required', Rule::in(CanteenWeeklyPlan::PLAN_TYPES)],
            'week_start' => ['required', 'date'],
            'nutritional_checklist_done' => ['nullable', 'boolean'],
            'items' => ['nullable', 'array'],
            'items.*.day_of_week' => ['required_with:items', 'integer', 'min:1', 'max:7'],
            'items.*.meal_type' => ['required_with:items', Rule::in(['breakfast', 'lunch', 'snacks', 'dinner'])],
            'items.*.item_id' => ['required_with:items', 'uuid'],
        ]);

        $exists = CanteenWeeklyPlan::where('tenant_id', $tenant->id)
            ->where('week_start', $validated['week_start'])
            ->where('plan_type', $validated['plan_type'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A plan for this week + type already exists.',
            ], 422);
        }

        $plan = DB::transaction(function () use ($validated, $tenant, $request) {
            $plan = CanteenWeeklyPlan::create([
                'tenant_id' => $tenant->id,
                'plan_name' => $validated['plan_name'],
                'plan_type' => $validated['plan_type'],
                'week_start' => $validated['week_start'],
                'source' => 'manual',
                'nutritional_checklist_done' => $validated['nutritional_checklist_done'] ?? true,
                'created_by' => $request->user()->id,
            ]);

            foreach ($validated['items'] ?? [] as $entry) {
                $this->attachPlanItem($tenant->id, $plan->id, $entry, $request->user()->id);
            }

            return $plan;
        });

        $plan->update(['estimated_cost' => $this->calculatePlanCost($plan)]);

        return response()->json([
            'status' => 'success',
            'message' => 'Weekly plan created (draft).',
            'data' => $plan->fresh()->loadCount('planItems'),
        ], 201);
    }

    public function showPlan(Request $request, CanteenWeeklyPlan $plan): JsonResponse
    {
        if ($plan->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $planItems = $plan->planItems()
            ->with(['item:id,name_bn,name_en,student_price,item_type'])
            ->get()
            ->groupBy('day_of_week')
            ->map(fn ($day) => $day->groupBy('meal_type'));

        return response()->json([
            'status' => 'success',
            'data' => [
                'plan' => $plan,
                'days' => $planItems,
            ],
        ]);
    }

    public function updatePlan(Request $request, CanteenWeeklyPlan $plan): JsonResponse
    {
        if ($plan->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($plan->status === CanteenWeeklyPlan::STATUS_ARCHIVED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Archived plans cannot be edited.',
            ], 422);
        }

        $validated = $request->validate([
            'plan_name' => ['sometimes', 'required', 'string', 'max:150'],
            'nutritional_checklist_done' => ['nullable', 'boolean'],
            'items' => ['nullable', 'array'],
            'items.*.day_of_week' => ['required_with:items', 'integer', 'min:1', 'max:7'],
            'items.*.meal_type' => ['required_with:items', Rule::in(['breakfast', 'lunch', 'snacks', 'dinner'])],
            'items.*.item_id' => ['required_with:items', 'uuid'],
        ]);

        DB::transaction(function () use ($validated, $plan, $request) {
            $wasPublished = $plan->status === CanteenWeeklyPlan::STATUS_PUBLISHED;

            $plan->update([
                'plan_name' => $validated['plan_name'] ?? $plan->plan_name,
                'nutritional_checklist_done' => $validated['nutritional_checklist_done'] ?? $plan->nutritional_checklist_done,
            ]);

            if (isset($validated['items'])) {
                $plan->planItems()->delete();

                foreach ($validated['items'] as $entry) {
                    $this->attachPlanItem($plan->tenant_id, $plan->id, $entry, $request->user()->id);
                }
            }

            $plan->update(['estimated_cost' => $this->calculatePlanCost($plan->fresh())]);

            // Plan এ পরিবর্তন হলে Notification যাবে
            if ($wasPublished) {
                $this->notifications->trigger($plan->tenant_id, 'canteen.mealplan.published', [
                    'plan_name' => $plan->plan_name,
                    'plan_type' => $plan->plan_type === 'residential' ? 'রেসিডেনশিয়াল' : 'ডে স্টুডেন্ট',
                    'week_start' => $plan->week_start->format('d-m-Y'),
                ]);
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Weekly plan updated.',
            'data' => $plan->fresh()->loadCount('planItems'),
        ]);
    }

    public function deletePlan(Request $request, CanteenWeeklyPlan $plan): JsonResponse
    {
        if ($plan->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $plan->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Weekly plan deleted.',
        ]);
    }

    /**
     * Plan publish হলে Parent App এ দেখাবে + notification।
     */
    public function publishPlan(Request $request, CanteenWeeklyPlan $plan): JsonResponse
    {
        if ($plan->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($plan->status !== CanteenWeeklyPlan::STATUS_DRAFT) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only draft plans can be published.',
            ], 422);
        }

        $plan->update(['status' => CanteenWeeklyPlan::STATUS_PUBLISHED]);

        $this->notifications->trigger($plan->tenant_id, 'canteen.mealplan.published', [
            'plan_name' => $plan->plan_name,
            'plan_type' => $plan->plan_type === 'residential' ? 'রেসিডেনশিয়াল' : 'ডে স্টুডেন্ট',
            'week_start' => $plan->week_start->format('d-m-Y'),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Weekly plan published to parent app.',
            'data' => $plan->fresh(),
        ]);
    }

    /**
     * Plan Archive রাখা যাবে।
     */
    public function archivePlan(Request $request, CanteenWeeklyPlan $plan): JsonResponse
    {
        if ($plan->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $plan->update(['status' => CanteenWeeklyPlan::STATUS_ARCHIVED]);

        return response()->json([
            'status' => 'success',
            'message' => 'Weekly plan archived.',
            'data' => $plan->fresh(),
        ]);
    }

    /**
     * Plan অনুযায়ী Raw Material Requirement Calculate হবে (doc section 1-4)।
     * Inventory module (Phase 3) er recipe আসার আগে estimated item-based cost.
     */
    public function planRawMaterialEstimate(Request $request, CanteenWeeklyPlan $plan): JsonResponse
    {
        if ($plan->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $items = $plan->planItems()
            ->with('item:id,name_bn,name_en,unit,cost_price')
            ->get();

        $estimate = $items->groupBy('item_id')->map(function ($group) {
            $item = $group->first()->item;

            return [
                'item_id' => $item->id,
                'item_name' => $item->name_bn,
                'unit' => $item->unit,
                'servings_planned' => $group->count(),
                'cost_per_serving' => $item->cost_price,
                'estimated_cost' => (float) $item->cost_price * $group->count(),
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'plan_id' => $plan->id,
                'plan_name' => $plan->plan_name,
                'total_servings' => $items->count(),
                'total_estimated_cost' => $estimate->sum('estimated_cost'),
                'items' => $estimate,
            ],
        ]);
    }

    // ── ৫. Weekly Plan Templates ──────────────────────────────────

    public function indexTemplates(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $templates = CanteenWeeklyPlanTemplate::where('tenant_id', $tenant->id)
            ->when($request->query('plan_type'), fn ($q, $type) => $q->where('plan_type', $type))
            ->withCount('templateItems')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $templates,
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'template_name' => ['required', 'string', 'max:150'],
            'plan_type' => ['required', Rule::in(CanteenWeeklyPlan::PLAN_TYPES)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['nullable', 'array'],
            'items.*.day_of_week' => ['required_with:items', 'integer', 'min:1', 'max:7'],
            'items.*.meal_type' => ['required_with:items', Rule::in(['breakfast', 'lunch', 'snacks', 'dinner'])],
            'items.*.item_id' => ['required_with:items', 'uuid'],
        ]);

        $template = DB::transaction(function () use ($validated, $tenant, $request) {
            $template = CanteenWeeklyPlanTemplate::create($validated + [
                'tenant_id' => $tenant->id,
                'created_by' => $request->user()->id,
            ]);

            foreach ($validated['items'] ?? [] as $entry) {
                CanteenWeeklyPlanTemplateItem::create([
                    'tenant_id' => $tenant->id,
                    'template_id' => $template->id,
                    'day_of_week' => $entry['day_of_week'],
                    'meal_type' => $entry['meal_type'],
                    'item_id' => $entry['item_id'],
                    'created_by' => $request->user()->id,
                ]);
            }

            return $template;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Template created.',
            'data' => $template->loadCount('templateItems'),
        ], 201);
    }

    /**
     * Template থেকে Weekly Plan Generate করা যাবে।
     */
    public function generatePlanFromTemplate(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'template_id' => ['required', 'uuid'],
            'plan_name' => ['required', 'string', 'max:150'],
            'week_start' => ['required', 'date'],
        ]);

        $template = CanteenWeeklyPlanTemplate::where('tenant_id', $tenant->id)
            ->where('id', $validated['template_id'])
            ->with('templateItems')
            ->first();

        if (! $template) {
            return response()->json([
                'status' => 'error',
                'message' => 'Template not found.',
            ], 422);
        }

        $exists = CanteenWeeklyPlan::where('tenant_id', $tenant->id)
            ->where('week_start', $validated['week_start'])
            ->where('plan_type', $template->plan_type)
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A plan for this week + type already exists.',
            ], 422);
        }

        $plan = DB::transaction(function () use ($validated, $tenant, $template, $request) {
            $plan = CanteenWeeklyPlan::create([
                'tenant_id' => $tenant->id,
                'plan_name' => $validated['plan_name'],
                'plan_type' => $template->plan_type,
                'week_start' => $validated['week_start'],
                'source' => 'template',
                'created_by' => $request->user()->id,
            ]);

            foreach ($template->templateItems as $templateItem) {
                CanteenWeeklyPlanItem::create([
                    'tenant_id' => $tenant->id,
                    'weekly_plan_id' => $plan->id,
                    'day_of_week' => $templateItem->day_of_week,
                    'meal_type' => $templateItem->meal_type,
                    'item_id' => $templateItem->item_id,
                    'created_by' => $request->user()->id,
                ]);
            }

            return $plan;
        });

        $plan->update(['estimated_cost' => $this->calculatePlanCost($plan)]);

        return response()->json([
            'status' => 'success',
            'message' => 'Weekly plan generated from template.',
            'data' => $plan->fresh()->loadCount('planItems'),
        ], 201);
    }

    public function deleteTemplate(Request $request, CanteenWeeklyPlanTemplate $template): JsonResponse
    {
        if ($template->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $template->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Template deleted.',
        ]);
    }

    // ── helpers ───────────────────────────────────────────────────

    private function attachMenuItem(string $tenantId, string $menuId, array $entry, string $userId): CanteenDailyMenuItem
    {
        $item = CanteenItem::where('tenant_id', $tenantId)
            ->where('id', $entry['item_id'])
            ->firstOrFail();

        $exists = CanteenDailyMenuItem::where('daily_menu_id', $menuId)
            ->where('item_id', $entry['item_id'])
            ->where('variant_id', $entry['variant_id'] ?? null)
            ->where('meal_type', $entry['meal_type'])
            ->exists();

        if ($exists) {
            abort(422, 'Item already exists in this menu section.');
        }

        return CanteenDailyMenuItem::create([
            'tenant_id' => $tenantId,
            'daily_menu_id' => $menuId,
            'item_id' => $entry['item_id'],
            'variant_id' => $entry['variant_id'] ?? null,
            'meal_type' => $entry['meal_type'],
            'display_price' => $entry['display_price'] ?? null,
            'created_by' => $userId,
        ]);
    }

    private function attachPlanItem(string $tenantId, string $planId, array $entry, string $userId): CanteenWeeklyPlanItem
    {
        $exists = CanteenWeeklyPlanItem::where('weekly_plan_id', $planId)
            ->where('day_of_week', $entry['day_of_week'])
            ->where('meal_type', $entry['meal_type'])
            ->where('item_id', $entry['item_id'])
            ->exists();

        if ($exists) {
            abort(422, 'Item already exists in this plan slot.');
        }

        return CanteenWeeklyPlanItem::create([
            'tenant_id' => $tenantId,
            'weekly_plan_id' => $planId,
            'day_of_week' => $entry['day_of_week'],
            'meal_type' => $entry['meal_type'],
            'item_id' => $entry['item_id'],
            'created_by' => $userId,
        ]);
    }

    /**
     * Plan এর Estimated Cost Calculate (item cost price অনুযায়ী).
     */
    private function calculatePlanCost(CanteenWeeklyPlan $plan): float
    {
        return (float) $plan->planItems()
            ->join('canteen_items', 'canteen_items.id', '=', 'canteen_weekly_plan_items.item_id')
            ->sum(DB::raw('COALESCE(canteen_items.cost_price, 0)'));
    }
}
