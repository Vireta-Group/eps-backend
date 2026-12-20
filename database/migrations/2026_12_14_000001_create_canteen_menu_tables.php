<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 10 (Canteen Management) — Section 1: Menu Management:
     * categories, items (with variants, nutrition, allergens), daily menus,
     * weekly meal plans + templates, price management (change history,
     * special pricing, combos).
     */
    public function up(): void
    {
        // ── Category (সকালের নাশতা / দুপুরের খাবার / কাস্টম) ──────
        Schema::create('canteen_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name_bn', 100);
            $table->string('name_en', 100);
            $table->string('icon', 50)->nullable(); // icon বা color
            $table->string('color', 20)->nullable();
            $table->integer('display_order')->default(0); // drag-and-drop reorder
            $table->time('available_from')->nullable(); // সকাল ৭-১০
            $table->time('available_to')->nullable();
            $table->string('status', 20)->default('active'); // active|inactive — inactive হলে সব Item hide
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'display_order']);
        });

        // ── Item (খাবার/পানীয়/প্যাকেজড/স্টেশনারি) ─────────────────
        Schema::create('canteen_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('category_id')->constrained('canteen_categories')->cascadeOnDelete();
            $table->string('name_bn', 150);
            $table->string('name_en', 150);
            $table->string('sku', 50)->nullable(); // Item Code / SKU
            $table->string('photo_path', 255)->nullable();
            $table->string('item_type', 20)->default('food'); // food|beverage|packaged|stationery
            $table->string('food_type', 30)->default('vegetarian'); // vegetarian|non_vegetarian|vegan|halal
            $table->string('unit', 20)->default('piece'); // piece|plate|cup|glass|packet|bowl
            $table->decimal('student_price', 10, 2);
            $table->decimal('staff_price', 10, 2)->nullable(); // আলাদা হলে
            $table->decimal('visitor_price', 10, 2)->nullable(); // higher বা same
            $table->decimal('cost_price', 10, 2)->default(0); // recipe থেকে calculate (Inventory phase)
            $table->decimal('tax_rate', 5, 2)->default(0); // %
            $table->string('barcode', 50)->nullable(); // EAN-13 / Code128
            $table->string('barcode_format', 20)->nullable(); // EAN13|CODE128|QR
            $table->decimal('current_stock', 10, 2)->default(0); // item-level stock (production এ যোগ, sale এ deduct)
            $table->decimal('min_stock_alert', 10, 2)->default(0);
            $table->string('status', 20)->default('available'); // available|out_of_stock|seasonal|discontinued
            $table->json('available_days')->nullable(); // null = সব দিন, নাহলে ["friday"] ইত্যাদি
            $table->time('available_from')->nullable(); // Available Time Slot
            $table->time('available_to')->nullable();
            $table->decimal('bulk_min_qty', 8, 2)->nullable(); // ৫+ কিনলে
            $table->decimal('bulk_price', 10, 2)->nullable(); // bulk price (discounted)
            $table->text('description')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'sku']);
            $table->index(['tenant_id', 'status']);
            $table->index('category_id');
            $table->index('barcode');
        });

        // ── Item Variant (চা Small/Medium/Large, ভাত Half/Full) ────
        Schema::create('canteen_item_variants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->string('variant_name', 100); // Small / Medium / Half Plate
            $table->decimal('price', 10, 2); // Student price
            $table->decimal('staff_price', 10, 2)->nullable();
            $table->decimal('cost_price', 10, 2)->default(0);
            $table->string('sku', 50)->nullable();
            $table->string('barcode', 50)->nullable();
            $table->boolean('is_available')->default(true);
            $table->integer('display_order')->default(0);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['item_id', 'variant_name']);
            $table->index('tenant_id');
        });

        // ── Nutrition Info (per serving) ───────────────────────────
        Schema::create('canteen_item_nutritions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->unique()->constrained('canteen_items')->cascadeOnDelete();
            $table->string('serving_size', 50)->nullable(); // ১ প্লেট, ১ কাপ
            $table->decimal('calories_kcal', 8, 2)->nullable();
            $table->decimal('protein_g', 8, 2)->nullable();
            $table->decimal('carbohydrates_g', 8, 2)->nullable();
            $table->decimal('fat_g', 8, 2)->nullable();
            $table->decimal('fiber_g', 8, 2)->nullable();
            $table->decimal('sugar_g', 8, 2)->nullable();
            $table->decimal('sodium_mg', 8, 2)->nullable();
            $table->json('vitamins')->nullable(); // key vitamins
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('tenant_id');
        });

        // ── Allergen (Gluten/Dairy/Eggs/Nuts/Fish/Soy/Sesame/Custom) ─
        Schema::create('canteen_item_allergens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->string('allergen', 30); // gluten|dairy|eggs|nuts|fish_seafood|soy|sesame|custom
            $table->string('custom_name', 100)->nullable(); // custom হলে
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['item_id', 'allergen', 'custom_name']);
            $table->index('tenant_id');
        });

        // ── Daily Menu (তারিখ + breakfast/lunch/snack/special) ────
        Schema::create('canteen_daily_menus', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('menu_date');
            $table->string('status', 20)->default('draft'); // draft|published
            $table->string('special_offer', 255)->nullable(); // Special Offer (যদি থাকে)
            $table->string('update_reason', 255)->nullable(); // কারণসহ update
            $table->boolean('show_on_display_board')->default(false); // Digital Display Board
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'menu_date']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Daily Menu Item (menu + meal_type অনুযায়ী item list) ──
        Schema::create('canteen_daily_menu_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('daily_menu_id')->constrained('canteen_daily_menus')->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->foreignUuid('variant_id')->nullable()->constrained('canteen_item_variants')->nullOnDelete();
            $table->string('meal_type', 20); // breakfast|lunch|snacks|dinner|special
            $table->decimal('display_price', 10, 2)->nullable(); // menu এ যে price দেখাবে (item price থেকে আলাদা হলে)
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['daily_menu_id', 'item_id', 'variant_id', 'meal_type']);
            $table->index(['tenant_id', 'meal_type']);
        });

        // ── Weekly Meal Plan (residential full / day simplified) ───
        Schema::create('canteen_weekly_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('plan_name', 150);
            $table->string('plan_type', 20)->default('residential'); // residential|day_student
            $table->date('week_start'); // সোমবার থেকে শুরু
            $table->string('status', 20)->default('draft'); // draft|published|archived
            $table->decimal('estimated_cost', 12, 2)->default(0); // Estimated Cost
            $table->string('source', 20)->default('manual'); // manual|template
            $table->boolean('nutritional_checklist_done', default: true)->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'week_start', 'plan_type']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Weekly Plan Item (৭ দিন × meal_type) ───────────────────
        Schema::create('canteen_weekly_plan_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('weekly_plan_id')->constrained('canteen_weekly_plans')->cascadeOnDelete();
            $table->integer('day_of_week'); // 1=সোম … 7=রবি
            $table->string('meal_type', 20); // breakfast|lunch|snacks|dinner
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['weekly_plan_id', 'day_of_week', 'meal_type', 'item_id']);
            $table->index('tenant_id');
        });

        // ── Weekly Plan Template ────────────────────────────────────
        Schema::create('canteen_weekly_plan_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('template_name', 150);
            $table->string('plan_type', 20)->default('residential'); // residential|day_student
            $table->text('notes')->nullable(); // Seasonal variation note
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('tenant_id');
        });

        // ── Weekly Plan Template Item ──────────────────────────────
        Schema::create('canteen_weekly_plan_template_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('template_id')->constrained('canteen_weekly_plan_templates')->cascadeOnDelete();
            $table->integer('day_of_week'); // 1-7
            $table->string('meal_type', 20);
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['template_id', 'day_of_week', 'meal_type', 'item_id']);
            $table->index('tenant_id');
        });

        // ── Price Change (effective date + reason + history) ───────
        Schema::create('canteen_price_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->decimal('old_student_price', 10, 2);
            $table->decimal('new_student_price', 10, 2);
            $table->decimal('old_staff_price', 10, 2)->nullable();
            $table->decimal('new_staff_price', 10, 2)->nullable();
            $table->decimal('old_visitor_price', 10, 2)->nullable();
            $table->decimal('new_visitor_price', 10, 2)->nullable();
            $table->decimal('percent_change', 6, 2)->default(0); // student price %
            $table->date('effective_date');
            $table->string('reason', 500); // Reason Document করা mandatory
            $table->string('status', 20)->default('pending'); // pending|approved|applied|rejected
            $table->boolean('requires_admin_confirm', default: false)->default(false); // নির্দিষ্ট % বেশি হলে
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['item_id', 'effective_date']);
        });

        // ── Special Price (Eid discount, anniversary offer, EOD) ──
        Schema::create('canteen_special_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->string('occasion', 150); // Eid Special Discount / School Anniversary / Custom Event / End of Day
            $table->string('price_type', 20)->default('discounted_price'); // discounted_price|percent_off
            $table->decimal('special_price', 10, 2)->nullable(); // fixed price হলে
            $table->decimal('percent_off', 5, 2)->nullable(); // % off হলে
            $table->date('start_date');
            $table->date('end_date');
            $table->string('time_slot', 40)->nullable(); // End of Day (বিকাল ৫টার পর) ইত্যাদি
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'start_date', 'end_date']);
            $table->index('item_id');
        });

        // ── Combo / Bundle (Lunch Set = Rice + Curry + Water) ──────
        Schema::create('canteen_combos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name_bn', 150);
            $table->string('name_en', 150);
            $table->decimal('combo_price', 10, 2); // কম দামে (normal এর চেয়ে)
            $table->string('photo_path', 255)->nullable();
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        // ── Combo Item ─────────────────────────────────────────────
        Schema::create('canteen_combo_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('combo_id')->constrained('canteen_combos')->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->foreignUuid('variant_id')->nullable()->constrained('canteen_item_variants')->nullOnDelete();
            $table->integer('quantity')->default(1);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['combo_id', 'item_id', 'variant_id']);
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canteen_combo_items');
        Schema::dropIfExists('canteen_combos');
        Schema::dropIfExists('canteen_special_prices');
        Schema::dropIfExists('canteen_price_changes');
        Schema::dropIfExists('canteen_weekly_plan_template_items');
        Schema::dropIfExists('canteen_weekly_plan_templates');
        Schema::dropIfExists('canteen_weekly_plan_items');
        Schema::dropIfExists('canteen_weekly_plans');
        Schema::dropIfExists('canteen_daily_menu_items');
        Schema::dropIfExists('canteen_daily_menus');
        Schema::dropIfExists('canteen_item_allergens');
        Schema::dropIfExists('canteen_item_nutritions');
        Schema::dropIfExists('canteen_item_variants');
        Schema::dropIfExists('canteen_items');
        Schema::dropIfExists('canteen_categories');
    }
};
