<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 12 (Accounting & Finance) — Phase 2:
     * Expense Management (salary auto posting, utility bills, maintenance,
     * academic/admin expense, petty cash imprest, recurring expenses,
     * multi-level approval workflow, warranty claims) and
     * Vendor Management (profiles, documents, ratings, purchase orders,
     * goods receipt, purchase returns, 3-way invoice matching, payments,
     * payment schedules, outstanding & aging).
     */
    public function up(): void
    {
        // ── Vendors ─────────────────────────────────────────────────
        Schema::create('vendors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name', 200);
            $table->string('vendor_type', 30)->default('supplier'); // supplier|service_provider|contractor|utility_provider|custom
            $table->string('contact_person', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->text('address')->nullable();
            $table->string('tin_number', 60)->nullable();
            $table->string('business_registration_number', 80)->nullable();
            $table->string('bank_name', 150)->nullable();
            $table->string('bank_account_name', 150)->nullable();
            $table->string('bank_account_number', 60)->nullable();
            $table->string('bank_branch', 150)->nullable();
            $table->string('payment_terms', 30)->default('net_30');
            $table->decimal('credit_limit', 14, 2)->default(0);
            $table->string('category', 100)->nullable();
            $table->string('status', 20)->default('active'); // active|inactive
            $table->decimal('average_rating', 3, 2)->default(0);
            $table->unsignedInteger('total_ratings')->default(0);
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'vendor_type']);
        });

        // ── Vendor Documents ────────────────────────────────────────
        Schema::create('vendor_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->string('document_type', 40); // trade_license|tin_certificate|vat_certificate|bank_verification|other
            $table->string('title', 150)->nullable();
            $table->string('file_path', 500);
            $table->date('expiry_date')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'vendor_id']);
            $table->index(['tenant_id', 'document_type']);
        });

        // ── Purchase Orders ─────────────────────────────────────────
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->restrictOnDelete();
            $table->string('po_number', 40);
            $table->date('po_date');
            $table->date('expected_delivery_date')->nullable();
            $table->string('payment_terms', 30)->nullable();
            $table->text('delivery_address')->nullable();
            $table->text('special_instructions')->nullable();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->string('status', 30)->default('pending_approval'); // pending_approval|approved|rejected|sent|partially_received|received|cancelled
            $table->text('rejection_reason')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->string('sent_to_email', 150)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'po_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'vendor_id']);
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->string('item_description', 255);
            $table->string('unit', 30)->nullable();
            $table->decimal('quantity', 12, 2)->default(1);
            $table->decimal('received_quantity', 12, 2)->default(0);
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignUuid('canteen_item_id')->nullable()->constrained('canteen_items')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'purchase_order_id']);
        });

        // ── Vendor Ratings ──────────────────────────────────────────
        Schema::create('vendor_ratings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->foreignUuid('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $table->decimal('quality', 3, 2);
            $table->decimal('delivery_time', 3, 2);
            $table->decimal('price', 3, 2);
            $table->decimal('service', 3, 2);
            $table->decimal('overall_rating', 3, 2);
            $table->text('comment')->nullable();
            $table->uuid('rated_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'vendor_id']);
        });

        // ── Goods Receipt Notes ─────────────────────────────────────
        Schema::create('goods_receipt_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->restrictOnDelete();
            $table->foreignUuid('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->string('grn_number', 40);
            $table->date('receipt_date');
            $table->string('received_by', 150)->nullable();
            $table->string('condition', 30)->nullable(); // good|damaged|partial
            $table->string('delivery_note_number', 100)->nullable();
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->foreignUuid('payable_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'grn_number']);
            $table->index(['tenant_id', 'purchase_order_id']);
            $table->index(['tenant_id', 'vendor_id']);
        });

        Schema::create('goods_receipt_note_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('goods_receipt_note_id')->constrained('goods_receipt_notes')->cascadeOnDelete();
            $table->foreignUuid('purchase_order_item_id')->constrained('purchase_order_items')->restrictOnDelete();
            $table->string('item_description', 255);
            $table->decimal('ordered_quantity', 12, 2)->default(0);
            $table->decimal('received_quantity', 12, 2)->default(0);
            $table->decimal('returned_quantity', 12, 2)->default(0);
            $table->string('condition', 30)->default('good');
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->foreignUuid('canteen_item_id')->nullable()->constrained('canteen_items')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'goods_receipt_note_id']);
        });

        // ── Purchase Returns ────────────────────────────────────────
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->restrictOnDelete();
            $table->foreignUuid('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $table->foreignUuid('goods_receipt_note_id')->constrained('goods_receipt_notes')->restrictOnDelete();
            $table->string('return_number', 40);
            $table->date('return_date');
            $table->text('reason')->nullable();
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->string('status', 20)->default('posted');
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'return_number']);
            $table->index(['tenant_id', 'vendor_id']);
        });

        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('purchase_return_id')->constrained('purchase_returns')->cascadeOnDelete();
            $table->foreignUuid('purchase_order_item_id')->nullable()->constrained('purchase_order_items')->nullOnDelete();
            $table->foreignUuid('goods_receipt_note_item_id')->nullable()->constrained('goods_receipt_note_items')->nullOnDelete();
            $table->string('item_description', 255);
            $table->decimal('quantity', 12, 2)->default(0);
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->timestampsTz();

            $table->index(['tenant_id', 'purchase_return_id']);
        });

        // ── Vendor Invoices ─────────────────────────────────────────
        Schema::create('vendor_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->restrictOnDelete();
            $table->foreignUuid('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $table->foreignUuid('goods_receipt_note_id')->nullable()->constrained('goods_receipt_notes')->nullOnDelete();
            $table->string('invoice_number', 100);
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->decimal('balance_amount', 14, 2)->default(0);
            $table->string('status', 30)->default('pending_matching'); // pending_matching|matched|discrepancy|partial|paid|cancelled
            $table->boolean('is_on_hold')->default(false);
            $table->text('discrepancy_notes')->nullable();
            $table->jsonb('matching_result')->nullable();
            $table->string('invoice_file_path', 500)->nullable();
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'vendor_id', 'invoice_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'due_date']);
            $table->index(['tenant_id', 'purchase_order_id']);
        });

        Schema::create('vendor_invoice_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vendor_invoice_id')->constrained('vendor_invoices')->cascadeOnDelete();
            $table->foreignUuid('purchase_order_item_id')->nullable()->constrained('purchase_order_items')->nullOnDelete();
            $table->string('description', 255);
            $table->decimal('quantity', 12, 2)->default(0);
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->timestampsTz();

            $table->index(['tenant_id', 'vendor_invoice_id']);
        });

        // ── Vendor Payments ─────────────────────────────────────────
        Schema::create('vendor_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->restrictOnDelete();
            $table->foreignUuid('vendor_invoice_id')->nullable()->constrained('vendor_invoices')->restrictOnDelete();
            $table->string('payment_number', 40);
            $table->date('payment_date');
            $table->decimal('amount', 14, 2);
            $table->string('payment_method', 30); // cash|cheque|bank_transfer|bkash|nagad|rocket|card
            $table->string('reference_number', 100)->nullable();
            $table->text('note')->nullable();
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->boolean('email_sent')->default(false);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'payment_number']);
            $table->index(['tenant_id', 'vendor_id']);
            $table->index(['tenant_id', 'vendor_invoice_id']);
        });

        // ── Vendor Payment Schedules ────────────────────────────────
        Schema::create('vendor_payment_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->restrictOnDelete();
            $table->foreignUuid('vendor_invoice_id')->nullable()->constrained('vendor_invoices')->nullOnDelete();
            $table->date('scheduled_date');
            $table->decimal('amount', 14, 2);
            $table->string('status', 20)->default('pending'); // pending|cancelled
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'scheduled_date']);
            $table->index(['tenant_id', 'vendor_id']);
        });

        // ── Expense Approval Levels (customizable slabs) ────────────
        Schema::create('accounting_approval_levels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('level_order');
            $table->decimal('min_amount', 14, 2)->default(0);
            $table->decimal('max_amount', 14, 2)->nullable();
            $table->string('approver_role', 50)->nullable();
            $table->foreignUuid('approver_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('sla_days')->default(2);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'level_order']);
            $table->index(['tenant_id', 'is_active']);
        });

        // ── Recurring Expenses ──────────────────────────────────────
        Schema::create('accounting_recurring_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('name', 200)->nullable();
            $table->string('expense_type', 30)->default('administrative');
            $table->string('category', 80)->nullable();
            $table->string('amount_type', 20)->default('fixed'); // fixed|variable
            $table->decimal('amount', 14, 2)->nullable();
            $table->string('frequency', 20)->default('monthly'); // monthly|quarterly|yearly
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->boolean('auto_post')->default(true);
            $table->boolean('approval_required')->default(true);
            $table->string('payment_method', 30)->nullable();
            $table->date('next_run_date')->nullable();
            $table->timestampTz('last_processed_at')->nullable();
            $table->timestampTz('last_reminded_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('description')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_active', 'next_run_date']);
        });

        // ── Petty Cash Funds (Imprest) ──────────────────────────────
        Schema::create('accounting_petty_cash_funds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150)->nullable();
            $table->foreignUuid('custodian_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->decimal('imprest_amount', 14, 2);
            $table->decimal('replenishment_limit', 14, 2)->default(0);
            $table->decimal('current_balance', 14, 2)->default(0);
            $table->foreignUuid('opening_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->string('status', 20)->default('active'); // active|inactive
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('accounting_petty_cash_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fund_id')->constrained('accounting_petty_cash_funds')->cascadeOnDelete();
            $table->string('request_number', 40);
            $table->decimal('amount', 14, 2);
            $table->text('purpose');
            $table->foreignUuid('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('requested_by')->nullable();
            $table->string('status', 20)->default('pending'); // pending|approved|rejected|cancelled
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'request_number']);
            $table->index(['tenant_id', 'fund_id', 'status']);
        });

        // ── Expenses (unified expense register) ─────────────────────
        Schema::create('accounting_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('expense_number', 40);
            $table->string('expense_type', 30); // salary|utility|maintenance|academic|administrative|petty_cash|other
            $table->string('category', 80)->nullable();
            $table->string('maintenance_type', 40)->nullable();
            $table->date('expense_date');
            $table->date('due_date')->nullable();
            $table->decimal('amount', 14, 2);
            $table->text('description')->nullable();
            $table->string('payment_method', 30)->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->string('invoice_path', 500)->nullable();
            $table->string('provider_name', 200)->nullable();
            $table->string('bill_month', 7)->nullable();
            $table->decimal('units_consumed', 12, 2)->nullable();
            $table->string('cost_center', 150)->nullable();
            $table->foreignUuid('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('vendor_name', 200)->nullable();
            $table->foreignUuid('vendor_invoice_id')->nullable()->constrained('vendor_invoices')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignUuid('liability_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignUuid('recurring_expense_id')->nullable()->constrained('accounting_recurring_expenses')->nullOnDelete();
            $table->date('recurrence_date')->nullable();
            $table->foreignUuid('petty_cash_fund_id')->nullable()->constrained('accounting_petty_cash_funds')->nullOnDelete();
            $table->string('source_type', 60)->nullable();
            $table->uuid('source_id')->nullable();
            $table->foreignUuid('approval_level_id')->nullable()->constrained('accounting_approval_levels')->nullOnDelete();
            $table->string('required_approver_role', 50)->nullable();
            $table->foreignUuid('approver_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 30)->default('pending_approval'); // pending_approval|approved|rejected|sent_back|paid|cancelled
            $table->text('rejection_reason')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('sla_due_at')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->uuid('paid_by')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->string('payment_reference', 100)->nullable();
            $table->foreignUuid('payment_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'expense_number']);
            $table->index(['tenant_id', 'expense_type']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'expense_date']);
            $table->index(['tenant_id', 'bill_month']);
            $table->index(['tenant_id', 'recurring_expense_id']);
            $table->index(['tenant_id', 'source_type', 'source_id']);
        });

        // ── Expense Approval History ────────────────────────────────
        Schema::create('accounting_expense_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('expense_id')->constrained('accounting_expenses')->cascadeOnDelete();
            $table->string('action', 30); // submitted|resubmitted|approved|rejected|sent_back|paid
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->uuid('by_user_id')->nullable();
            $table->text('remarks')->nullable();
            $table->unsignedInteger('level_order')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'expense_id']);
        });

        // ── Petty Cash Vouchers ─────────────────────────────────────
        Schema::create('accounting_petty_cash_vouchers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fund_id')->constrained('accounting_petty_cash_funds')->cascadeOnDelete();
            $table->foreignUuid('request_id')->nullable()->constrained('accounting_petty_cash_requests')->nullOnDelete();
            $table->foreignUuid('expense_id')->nullable()->constrained('accounting_expenses')->nullOnDelete();
            $table->string('voucher_number', 40);
            $table->date('voucher_date');
            $table->decimal('amount', 14, 2);
            $table->text('purpose');
            $table->string('receipt_path', 500)->nullable();
            $table->foreignUuid('expense_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'voucher_number']);
            $table->index(['tenant_id', 'fund_id']);
        });

        // ── Petty Cash Replenishments ───────────────────────────────
        Schema::create('accounting_petty_cash_replenishments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fund_id')->constrained('accounting_petty_cash_funds')->cascadeOnDelete();
            $table->string('replenishment_number', 40);
            $table->decimal('amount', 14, 2);
            $table->date('request_date');
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->string('payment_method', 30)->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->text('notes')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'replenishment_number']);
            $table->index(['tenant_id', 'fund_id', 'status']);
        });

        // ── Petty Cash Reconciliations ──────────────────────────────
        Schema::create('accounting_petty_cash_reconciliations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fund_id')->constrained('accounting_petty_cash_funds')->cascadeOnDelete();
            $table->date('reconciliation_date');
            $table->decimal('book_balance', 14, 2)->default(0);
            $table->decimal('physical_cash', 14, 2)->default(0);
            $table->decimal('discrepancy', 14, 2)->default(0);
            $table->text('notes')->nullable();
            $table->uuid('reconciled_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'fund_id']);
        });

        // ── Warranty Claims ─────────────────────────────────────────
        Schema::create('accounting_warranty_claims', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('expense_id')->nullable()->constrained('accounting_expenses')->nullOnDelete();
            $table->foreignUuid('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('item_name', 200);
            $table->text('issue_description');
            $table->date('claim_date');
            $table->date('warranty_expiry_date')->nullable();
            $table->string('status', 20)->default('open'); // open|in_progress|resolved|rejected
            $table->text('resolution_notes')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'expense_id']);
        });

        // ── Salary Expense Records (department / staff-type allocation) ──
        Schema::create('accounting_salary_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source_type', 40); // payroll_process|teacher_payslip|driver_payslip
            $table->uuid('source_id');
            $table->string('staff_type', 30); // teaching|non_teaching|part_time|contract
            $table->uuid('staff_id')->nullable();
            $table->string('department', 120)->nullable();
            $table->decimal('gross_amount', 14, 2)->default(0);
            $table->decimal('pf_amount', 14, 2)->default(0);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->decimal('other_deductions', 14, 2)->default(0);
            $table->decimal('net_amount', 14, 2)->default(0);
            $table->date('expense_date');
            $table->date('paid_date')->nullable();
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->foreignUuid('payment_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->timestampsTz();

            $table->index(['tenant_id', 'expense_date']);
            $table->index(['tenant_id', 'department']);
            $table->index(['tenant_id', 'staff_type']);
            $table->index(['tenant_id', 'source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_salary_expenses');
        Schema::dropIfExists('accounting_warranty_claims');
        Schema::dropIfExists('accounting_petty_cash_reconciliations');
        Schema::dropIfExists('accounting_petty_cash_replenishments');
        Schema::dropIfExists('accounting_petty_cash_vouchers');
        Schema::dropIfExists('accounting_expense_approvals');
        Schema::dropIfExists('accounting_expenses');
        Schema::dropIfExists('accounting_petty_cash_requests');
        Schema::dropIfExists('accounting_petty_cash_funds');
        Schema::dropIfExists('accounting_recurring_expenses');
        Schema::dropIfExists('accounting_approval_levels');
        Schema::dropIfExists('vendor_payment_schedules');
        Schema::dropIfExists('vendor_payments');
        Schema::dropIfExists('vendor_invoice_items');
        Schema::dropIfExists('vendor_invoices');
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
        Schema::dropIfExists('goods_receipt_note_items');
        Schema::dropIfExists('goods_receipt_notes');
        Schema::dropIfExists('vendor_ratings');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('vendor_documents');
        Schema::dropIfExists('vendors');
    }
};
