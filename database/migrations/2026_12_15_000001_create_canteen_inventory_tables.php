<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 10 (Canteen Management) — Section 4: Inventory Management:
     * raw materials, stock entries (batch/expiry/QC), adjustments,
     * recipes (+ ingredients), production entries, variance, purchase orders.
     */
    public function up(): void
    {
        // ── Raw Material (সবজি / Meat / Dry Goods / Dairy / Spices ...) ──
        Schema::create('canteen_raw_materials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name_bn', 150);
            $table->string('name_en', 150);
            $table->string('category', 40); // vegetables|meat_fish|dry_goods|dairy|spices|beverages|packaging|custom
            $table->string('custom_category', 100)->nullable();
            $table->string('unit', 20); // kg|gram|liter|ml|piece|dozen|packet|box
            $table->decimal('current_stock', 12, 3)->default(0);
            $table->decimal('min_stock_level', 12, 3)->default(0); // Reorder Point
            $table->decimal('max_stock_level', 12, 3)->nullable();
            $table->decimal('avg_cost_per_unit', 12, 2)->default(0); // গড় cost
            $table->string('storage_location', 100)->nullable();
            $table->boolean('is_perishable')->default(false);
            $table->integer('shelf_life_days')->nullable();
            $table->string('supplier_name', 150)->nullable(); // Supplier তথ্য
            $table->string('supplier_phone', 20)->nullable();
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'category']);
        });

        // ── Stock Entry (Purchase — batch, mfg, expiry, QC) ─────────
        Schema::create('canteen_stock_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('raw_material_id')->constrained('canteen_raw_materials')->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('total_cost', 12, 2);
            $table->string('batch_number', 50)->nullable();
            $table->date('manufacturing_date')->nullable();
            $table->date('expiry_date')->nullable(); // Perishable এ mandatory
            $table->string('supplier_name', 150)->nullable();
            $table->string('invoice_number', 50)->nullable();
            $table->string('invoice_path', 255)->nullable(); // Invoice Upload
            $table->string('quality_check', 10)->default('pass'); // pass|fail — fail হলে return process
            $table->string('quality_notes', 500)->nullable();
            $table->string('storage_location', 100)->nullable();
            $table->string('status', 20)->default('pending'); // pending|approved|rejected — নির্দিষ্ট Amount এর উপরে approve
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->decimal('remaining_quantity', 12, 3)->nullable(); // FIFO consumption tracking
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['raw_material_id', 'expiry_date']);
        });

        // ── Stock Adjustment (wastage / theft / correction) ─────────
        Schema::create('canteen_stock_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('raw_material_id')->constrained('canteen_raw_materials')->cascadeOnDelete();
            $table->string('adjustment_type', 30); // wastage|spillage|theft_suspected|quality_loss|correction
            $table->decimal('quantity', 12, 3);
            $table->string('direction', 10)->default('decrease'); // increase|decrease
            $table->decimal('cost_impact', 12, 2)->default(0); // Wastage ৳ হিসেবে
            $table->string('reason', 500); // কারণ Mandatory
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'adjustment_type']);
        });

        // ── Recipe (item → ingredients) ────────────────────────────
        Schema::create('canteen_recipes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->string('serving_size', 50); // ১ প্লেট, ১ কাপ
            $table->integer('yield_quantity')->default(1); // Recipe Yield
            $table->decimal('computed_cost', 12, 2)->default(0); // Raw Material Cost থেকে
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('item_id');
            $table->index('tenant_id');
        });

        // ── Recipe Ingredient (raw material + qty per serving) ─────
        Schema::create('canteen_recipe_ingredients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('recipe_id')->constrained('canteen_recipes')->cascadeOnDelete();
            $table->foreignUuid('raw_material_id')->constrained('canteen_raw_materials')->cascadeOnDelete();
            $table->decimal('quantity_per_serving', 12, 3); // ১ কাপ চা = চা পাতা ৫g
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['recipe_id', 'raw_material_id']);
            $table->index('raw_material_id');
        });

        // ── Production Entry (Bulk Cook — সকালে ১০০টি Samosa) ─────
        Schema::create('canteen_production_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('recipe_id')->constrained('canteen_recipes')->cascadeOnDelete();
            $table->integer('quantity_produced');
            $table->decimal('total_material_cost', 12, 2)->default(0);
            $table->string('note', 255)->nullable();
            $table->uuid('produced_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'created_at']);
            $table->index('recipe_id');
        });

        // ── Stock Usage Log (FIFO deduction trail) ─────────────────
        Schema::create('canteen_stock_usages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('raw_material_id')->constrained('canteen_raw_materials')->cascadeOnDelete();
            $table->foreignUuid('stock_entry_id')->nullable()->constrained('canteen_stock_entries')->nullOnDelete(); // FIFO batch
            $table->foreignUuid('production_entry_id')->nullable()->constrained('canteen_production_entries')->nullOnDelete();
            $table->uuid('pos_sale_item_id')->nullable(); // sale-driven deduction
            $table->string('usage_type', 20)->default('recipe'); // recipe|manual
            $table->decimal('quantity', 12, 3);
            $table->decimal('cost_at_usage', 12, 2)->default(0); // FIFO batch cost
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['raw_material_id', 'created_at']);
            $table->index('stock_entry_id');
        });

        // ── Variance Record (Theoretical vs Actual) ────────────────
        Schema::create('canteen_stock_variances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('raw_material_id')->constrained('canteen_raw_materials')->cascadeOnDelete();
            $table->date('variance_date');
            $table->decimal('theoretical_usage', 12, 3); // Recipe অনুযায়ী
            $table->decimal('actual_usage', 12, 3); // Physical Count
            $table->decimal('variance_qty', 12, 3);
            $table->decimal('variance_cost', 12, 2)->default(0);
            $table->boolean('is_high_variance')->default(false); // High Variance Alert
            $table->string('reason_documented', 500)->nullable(); // কারণ Document
            $table->uuid('recorded_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'variance_date']);
            $table->index('raw_material_id');
        });

        // ── Purchase Order (Auto draft → approve → supplier email) ─
        Schema::create('canteen_purchase_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('po_number', 30);
            $table->string('supplier_name', 150)->nullable();
            $table->string('supplier_email', 150)->nullable();
            $table->string('supplier_phone', 20)->nullable();
            $table->string('source', 20)->default('auto'); // auto (low stock) | manual
            $table->date('order_date');
            $table->string('status', 20)->default('draft'); // draft|approved|sent|received|cancelled
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->timestampTz('approved_at')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('sent_at')->nullable(); // Supplier কে Email
            $table->string('notes', 500)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'po_number']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Purchase Order Item ────────────────────────────────────
        Schema::create('canteen_purchase_order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('purchase_order_id')->constrained('canteen_purchase_orders')->cascadeOnDelete();
            $table->foreignUuid('raw_material_id')->constrained('canteen_raw_materials')->cascadeOnDelete();
            $table->decimal('quantity', 12, 3); // Reorder Suggestion
            $table->decimal('estimated_unit_price', 12, 2)->nullable();
            $table->decimal('line_total', 12, 2)->default(0);
            $table->string('reason', 255)->nullable(); // low stock trigger reason
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('purchase_order_id');
            $table->index('raw_material_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canteen_purchase_order_items');
        Schema::dropIfExists('canteen_purchase_orders');
        Schema::dropIfExists('canteen_stock_variances');
        Schema::dropIfExists('canteen_stock_usages');
        Schema::dropIfExists('canteen_production_entries');
        Schema::dropIfExists('canteen_recipe_ingredients');
        Schema::dropIfExists('canteen_recipes');
        Schema::dropIfExists('canteen_stock_adjustments');
        Schema::dropIfExists('canteen_stock_entries');
        Schema::dropIfExists('canteen_raw_materials');
    }
};
