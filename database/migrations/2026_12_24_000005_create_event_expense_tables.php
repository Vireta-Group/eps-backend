<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 15 (Event Management) - Phase 4: Event Expense Management
     * Budget vs actual & variance analysis, vendor management with payment approval
     * workflow and disputes, expense records, petty cash and other income.
     */
    public function up(): void
    {
        Schema::create('event_vendors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('name', 200);
            $table->string('category', 30)->default('custom');
            $table->string('contact_person', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->text('address')->nullable();
            $table->string('agreement_path', 500)->nullable();
            $table->string('payment_terms', 30)->default('advance_balance');
            $table->decimal('advance_percent', 5, 2)->nullable();
            $table->decimal('contract_amount', 14, 2)->nullable();
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->decimal('rating', 3, 2)->nullable();
            $table->boolean('is_blacklisted')->default(false);
            $table->text('blacklist_reason')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id']);
            $table->index(['tenant_id', 'category']);
        });

        Schema::create('event_petty_cashes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('title', 150)->nullable();
            $table->decimal('fund_amount', 14, 2)->default(0);
            $table->decimal('spent_amount', 14, 2)->default(0);
            $table->decimal('replenished_amount', 14, 2)->default(0);
            $table->decimal('returned_amount', 14, 2)->default(0);
            $table->decimal('balance', 14, 2)->default(0);
            $table->string('custodian_name', 150)->nullable();
            $table->foreignUuid('custodian_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('active');
            $table->foreignUuid('allocated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('allocated_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'status']);
        });

        Schema::create('event_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('budget_item_id')->nullable()->constrained('event_budget_items')->nullOnDelete();
            $table->foreignUuid('vendor_id')->nullable()->constrained('event_vendors')->nullOnDelete();
            $table->foreignUuid('petty_cash_id')->nullable()->constrained('event_petty_cashes')->nullOnDelete();
            $table->string('expense_number', 40);
            $table->date('expense_date');
            $table->string('category', 40);
            $table->string('sub_category', 150)->nullable();
            $table->text('description');
            $table->decimal('amount', 14, 2);
            $table->string('payment_method', 30)->default('cash');
            $table->string('paid_to', 200);
            $table->string('payee_type', 20)->default('vendor');
            $table->string('invoice_receipt_path', 500);
            $table->string('invoice_number', 100)->nullable();
            $table->string('approval_status', 20)->default('pending');
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('paid_by', 150)->nullable();
            $table->boolean('is_petty_cash')->default(false);
            $table->string('expense_phase', 20)->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'expense_number']);
            $table->index(['tenant_id', 'event_id', 'category']);
            $table->index(['tenant_id', 'event_id', 'approval_status']);
            $table->index(['tenant_id', 'event_id', 'expense_date']);
        });

        Schema::create('event_petty_cash_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('petty_cash_id')->constrained('event_petty_cashes')->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('expense_id')->nullable()->constrained('event_expenses')->nullOnDelete();
            $table->string('transaction_type', 20);
            $table->string('voucher_number', 40)->nullable();
            $table->date('transaction_date');
            $table->decimal('amount', 14, 2);
            $table->string('description', 500)->nullable();
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'voucher_number']);
            $table->index(['tenant_id', 'petty_cash_id', 'transaction_type']);
        });

        Schema::create('event_vendor_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('event_vendors')->cascadeOnDelete();
            $table->foreignUuid('expense_id')->nullable()->constrained('event_expenses')->nullOnDelete();
            $table->string('payment_number', 40);
            $table->text('service_description');
            $table->string('invoice_number', 100)->nullable();
            $table->decimal('invoice_amount', 14, 2);
            $table->string('invoice_path', 500)->nullable();
            $table->string('payment_type', 20)->default('advance');
            $table->string('payment_method', 30)->nullable();
            $table->string('budget_category', 40)->nullable();
            $table->string('approval_status', 20)->default('pending');
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('requested_at')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->text('approval_notes')->nullable();
            $table->foreignUuid('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignUuid('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('paid_at')->nullable();
            $table->string('transaction_id', 120)->nullable();
            $table->string('receipt_number', 60)->nullable();
            $table->text('receipt_html')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'payment_number']);
            $table->index(['tenant_id', 'event_id', 'approval_status']);
            $table->index(['tenant_id', 'vendor_id']);
        });

        Schema::create('event_vendor_disputes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('event_vendors')->cascadeOnDelete();
            $table->foreignUuid('vendor_payment_id')->nullable()->constrained('event_vendor_payments')->nullOnDelete();
            $table->string('dispute_number', 40);
            $table->text('issue_description');
            $table->jsonb('issue_documents')->nullable();
            $table->text('vendor_response')->nullable();
            $table->timestampTz('responded_at')->nullable();
            $table->text('final_decision')->nullable();
            $table->string('status', 20)->default('open');
            $table->boolean('blacklist_vendor')->default(false);
            $table->unsignedTinyInteger('rating')->nullable();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'dispute_number']);
            $table->index(['tenant_id', 'event_id', 'status']);
            $table->index(['tenant_id', 'vendor_id']);
        });

        Schema::create('event_other_incomes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('income_number', 40);
            $table->string('income_type', 30);
            $table->string('source_name', 200)->nullable();
            $table->text('description')->nullable();
            $table->decimal('amount', 14, 2);
            $table->date('received_date');
            $table->string('payment_method', 30)->default('cash');
            $table->string('reference_number', 100)->nullable();
            $table->string('receipt_path', 500)->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'income_number']);
            $table->index(['tenant_id', 'event_id', 'income_type']);
        });

        Schema::create('event_variance_analyses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('budget_item_id')->nullable()->constrained('event_budget_items')->nullOnDelete();
            $table->string('category', 40);
            $table->decimal('budget_amount', 14, 2)->default(0);
            $table->decimal('actual_amount', 14, 2)->default(0);
            $table->decimal('variance_amount', 14, 2)->default(0);
            $table->decimal('variance_percent', 8, 2)->default(0);
            $table->string('variance_type', 20)->default('on_budget');
            $table->text('variance_reason')->nullable();
            $table->text('lesson_learned')->nullable();
            $table->text('action_plan')->nullable();
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_variance_analyses');
        Schema::dropIfExists('event_other_incomes');
        Schema::dropIfExists('event_vendor_disputes');
        Schema::dropIfExists('event_vendor_payments');
        Schema::dropIfExists('event_petty_cash_transactions');
        Schema::dropIfExists('event_expenses');
        Schema::dropIfExists('event_petty_cashes');
        Schema::dropIfExists('event_vendors');
    }
};
