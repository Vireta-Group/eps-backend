<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 10 (Canteen Management) — Section 7: Canteen P&L:
     * expense ledger + daily day-end (cash count + P&L) records.
     */
    public function up(): void
    {
        // ── Canteen Expense (Staff Salary / Utility / Cleaning / ...) ──
        Schema::create('canteen_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('expense_date');
            $table->string('category', 40); // raw_material|staff_salary|utility|cleaning_sanitation|equipment_maintenance|packaging|wastage|other
            $table->decimal('amount', 12, 2);
            $table->string('description', 500)->nullable();
            $table->string('paid_to', 150)->nullable();
            $table->string('payment_method', 20)->nullable(); // cash|bank_transfer|bkash|nagad
            $table->string('reference_no', 100)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'expense_date']);
            $table->index(['tenant_id', 'category']);
        });

        // ── Day End (cash count + daily P&L) ────────────────────────
        Schema::create('canteen_day_ends', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('day_date'); // unique per day
            $table->decimal('cash_sales', 12, 2)->default(0); // system
            $table->decimal('wallet_sales', 12, 2)->default(0); // system
            $table->decimal('guest_meal_income', 12, 2)->default(0);
            $table->decimal('vendor_rent_income', 12, 2)->default(0); // daily allocation
            $table->decimal('total_income', 12, 2)->default(0);
            $table->decimal('raw_material_used', 12, 2)->default(0); // recipe-based
            $table->decimal('staff_salary', 12, 2)->default(0); // daily allocation
            $table->decimal('utility', 12, 2)->default(0);
            $table->decimal('wastage_cost', 12, 2)->default(0);
            $table->decimal('other_expense', 12, 2)->default(0);
            $table->decimal('total_expense', 12, 2)->default(0);
            $table->decimal('profit_loss', 12, 2)->default(0);
            $table->decimal('profit_margin_percent', 6, 2)->default(0);
            $table->decimal('system_cash_total', 12, 2)->default(0); // system থেকে আসা cash
            $table->decimal('cash_counted', 12, 2)->default(0); // Closing Cash count
            $table->decimal('cash_discrepancy', 12, 2)->default(0); // Discrepancy Record
            $table->string('discrepancy_note', 500)->nullable();
            $table->string('status', 20)->default('pending'); // pending|confirmed
            $table->uuid('confirmed_by')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'day_date']);
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canteen_day_ends');
        Schema::dropIfExists('canteen_expenses');
    }
};
