<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 12 (Accounting & Finance) — Phase 1:
     * Chart of Accounts, double-entry ledger (vouchers + entries),
     * Income Management (manual income, custom categories, restricted funds,
     * recurring incomes) and alerts support.
     */
    public function up(): void
    {
        // ── Accounting settings (code format ranges) ────────────────
        Schema::create('accounting_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->jsonb('code_ranges')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();
        });

        // ── Chart of Accounts (5-level hierarchy) ───────────────────
        Schema::create('accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('parent_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignUuid('merged_into_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('code', 20);
            $table->string('name_bn', 200)->nullable();
            $table->string('name_en', 200);
            $table->string('account_group', 20); // asset|liability|equity|income|expense
            $table->string('account_category', 50)->nullable();
            $table->string('sub_category', 100)->nullable();
            $table->unsignedTinyInteger('level')->default(1); // 1..5
            $table->string('account_type', 20)->default('debit_normal'); // debit_normal|credit_normal
            $table->text('description')->nullable();
            $table->jsonb('tags')->nullable();
            $table->string('status', 20)->default('active'); // active|inactive
            $table->decimal('opening_balance', 14, 2)->default(0);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'account_group']);
            $table->index(['tenant_id', 'parent_id']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Default Account Mapping (module/type → account) ─────────
        Schema::create('account_mappings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('mapping_key', 80);
            $table->string('label', 150)->nullable();
            $table->foreignUuid('account_id')->constrained('accounts')->restrictOnDelete();
            $table->text('description')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'mapping_key']);
            $table->index(['tenant_id', 'account_id']);
        });

        // ── Vouchers (journal/receipt/payment/contra) ───────────────
        Schema::create('accounting_vouchers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('voucher_number', 40);
            $table->string('voucher_type', 20); // receipt|payment|journal|contra
            $table->date('voucher_date');
            $table->text('narration');
            $table->string('module', 40)->nullable(); // fee|transport|canteen|hostel|donation|...
            $table->string('reference_type', 60)->nullable();
            $table->uuid('reference_id')->nullable();
            $table->string('reference_action', 40)->nullable();
            $table->string('status', 20)->default('posted'); // posted|reversed
            $table->decimal('total_debit', 14, 2)->default(0);
            $table->decimal('total_credit', 14, 2)->default(0);
            $table->string('supporting_document_path', 500)->nullable();
            $table->uuid('prepared_by')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->foreignUuid('reversal_of_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'voucher_number']);
            $table->unique(['tenant_id', 'reference_type', 'reference_id', 'reference_action'], 'acct_voucher_ref_unique');
            $table->index(['tenant_id', 'voucher_date']);
            $table->index(['tenant_id', 'module']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Voucher entries (double-entry lines) ────────────────────
        Schema::create('accounting_voucher_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('voucher_id')->constrained('accounting_vouchers')->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('accounts')->restrictOnDelete();
            $table->decimal('debit', 14, 2)->default(0);
            $table->decimal('credit', 14, 2)->default(0);
            $table->string('description', 255)->nullable();
            $table->timestampsTz();

            $table->index('voucher_id');
            $table->index(['tenant_id', 'account_id']);
        });

        // ── Custom Income Categories ────────────────────────────────
        Schema::create('accounting_income_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->foreignUuid('account_id')->constrained('accounts')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'name']);
            $table->index(['tenant_id', 'account_id']);
        });

        // ── Restricted Funds (Scholarship / Infrastructure / Custom) ─
        Schema::create('accounting_restricted_funds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 200);
            $table->string('fund_type', 30)->default('custom'); // scholarship|infrastructure|custom
            $table->foreignUuid('account_id')->constrained('accounts')->restrictOnDelete();
            $table->text('purpose')->nullable();
            $table->decimal('total_received', 14, 2)->default(0);
            $table->decimal('total_used', 14, 2)->default(0);
            $table->decimal('balance', 14, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'name']);
            $table->index(['tenant_id', 'fund_type']);
        });

        // ── Restricted Fund Usage ───────────────────────────────────
        Schema::create('accounting_restricted_fund_usages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fund_id')->constrained('accounting_restricted_funds')->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('usage_date');
            $table->string('purpose', 255);
            $table->text('description')->nullable();
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'fund_id']);
            $table->index(['tenant_id', 'usage_date']);
        });

        // ── Recurring Incomes ───────────────────────────────────────
        Schema::create('accounting_recurring_incomes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('income_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignUuid('income_category_id')->nullable()->constrained('accounting_income_categories')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('frequency', 20); // monthly|quarterly|yearly
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->boolean('auto_record')->default(true);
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

        // ── Income Entries (donation, grant, bank interest, event, custom) ──
        Schema::create('accounting_income_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('income_kind', 30); // donation|government_grant|bank_interest|event|custom|other
            $table->foreignUuid('income_category_id')->nullable()->constrained('accounting_income_categories')->nullOnDelete();
            $table->foreignUuid('income_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignUuid('received_in_account_id')->constrained('accounts')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->decimal('tds_amount', 14, 2)->default(0);
            $table->foreignUuid('tds_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->date('entry_date');
            $table->string('payment_method', 30)->nullable();
            $table->string('receipt_number', 60)->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->string('donor_name', 200)->nullable();
            $table->text('donor_info')->nullable();
            $table->string('donation_type', 40)->nullable(); // general|restricted|scholarship_fund|infrastructure_fund|custom_purpose
            $table->foreignUuid('fund_id')->nullable()->constrained('accounting_restricted_funds')->nullOnDelete();
            $table->string('grant_authority', 200)->nullable();
            $table->text('grant_purpose')->nullable();
            $table->string('documentation_path', 500)->nullable();
            $table->decimal('utilization_amount', 14, 2)->default(0);
            $table->text('utilization_report')->nullable();
            $table->timestampTz('utilization_submitted_at')->nullable();
            $table->string('event_name', 200)->nullable();
            $table->string('event_income_type', 30)->nullable(); // ticket_sale|stall_rent|sponsorship|registration_fee
            $table->uuid('bank_account_id')->nullable();
            $table->foreignUuid('recurring_income_id')->nullable()->constrained('accounting_recurring_incomes')->nullOnDelete();
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'receipt_number']);
            $table->index(['tenant_id', 'income_kind']);
            $table->index(['tenant_id', 'entry_date']);
            $table->index(['tenant_id', 'fund_id']);
            $table->index(['tenant_id', 'event_name']);
            $table->index(['tenant_id', 'income_category_id']);
            $table->index(['tenant_id', 'bank_account_id']);
        });

        // ── Accounting Alerts (mapping mismatch, restriction violation, etc.) ──
        Schema::create('accounting_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('alert_type', 60);
            $table->string('severity', 20)->default('warning'); // info|warning|critical
            $table->text('message');
            $table->jsonb('context')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestampTz('read_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_read']);
            $table->index(['tenant_id', 'alert_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_alerts');
        Schema::dropIfExists('accounting_income_entries');
        Schema::dropIfExists('accounting_recurring_incomes');
        Schema::dropIfExists('accounting_restricted_fund_usages');
        Schema::dropIfExists('accounting_restricted_funds');
        Schema::dropIfExists('accounting_income_categories');
        Schema::dropIfExists('accounting_voucher_entries');
        Schema::dropIfExists('accounting_vouchers');
        Schema::dropIfExists('account_mappings');
        Schema::dropIfExists('accounts');
        Schema::dropIfExists('accounting_settings');
    }
};
