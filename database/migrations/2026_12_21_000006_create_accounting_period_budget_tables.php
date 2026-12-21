<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 12 (Accounting & Finance) - Phase 4 (part 1):
     * Monthly accounts period close/reopen, Audit / final accounts year-end close,
     * Auditor read-only access, and Budget management.
     */
    public function up(): void
    {
        // -- Month end closings ---------------------------------------------
        Schema::create('accounting_month_closings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('period_month', 7); // YYYY-MM
            $table->date('period_start');
            $table->date('period_end');
            $table->string('status', 20)->default('closed'); // closed|reopened
            $table->jsonb('checklist')->nullable();
            $table->boolean('checklist_complete')->default(false);
            $table->boolean('override_used')->default(false);
            $table->text('override_reason')->nullable();
            $table->uuid('override_by')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->uuid('closed_by')->nullable();
            $table->string('archive_path', 500)->nullable();
            $table->jsonb('report_snapshot')->nullable();
            $table->jsonb('opening_balance_snapshot')->nullable();
            $table->timestampTz('reopened_at')->nullable();
            $table->uuid('reopened_by')->nullable();
            $table->text('reopen_reason')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'period_month']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('accounting_month_closing_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('closing_id')->nullable()->constrained('accounting_month_closings')->cascadeOnDelete();
            $table->string('action', 30); // closed|reopened|override|close_blocked
            $table->text('reason')->nullable();
            $table->uuid('user_id')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'closing_id']);
            $table->index(['tenant_id', 'action']);
        });

        // -- Budget management ----------------------------------------------
        Schema::create('accounting_budgets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('fiscal_year');
            $table->string('title', 200)->nullable();
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('department_name', 150)->nullable();
            $table->string('cost_center', 150)->nullable();
            $table->string('budget_method', 20)->default('incremental'); // incremental|zero_based
            $table->string('status', 20)->default('proposed'); // proposed|consolidated|approved|locked|rejected
            $table->decimal('total_expected_income', 14, 2)->default(0);
            $table->decimal('total_planned_expense', 14, 2)->default(0);
            $table->string('carry_forward_rule', 40)->nullable(); // none|next_month|next_year|custom
            $table->text('carry_forward_note')->nullable();
            $table->unsignedInteger('revision_number')->default(0);
            $table->uuid('proposed_by')->nullable();
            $table->timestampTz('proposed_at')->nullable();
            $table->uuid('consolidated_by')->nullable();
            $table->timestampTz('consolidated_at')->nullable();
            $table->text('consolidation_comments')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->text('approval_comments')->nullable();
            $table->timestampTz('locked_at')->nullable();
            $table->uuid('locked_by')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'fiscal_year']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'department_id']);
        });

        Schema::create('accounting_budget_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('budget_id')->constrained('accounting_budgets')->cascadeOnDelete();
            $table->string('line_type', 10); // income|expense
            $table->foreignUuid('account_id')->constrained('accounts')->restrictOnDelete();
            $table->decimal('annual_amount', 14, 2)->default(0);
            $table->decimal('previous_year_actual', 14, 2)->default(0);
            $table->decimal('growth_rate', 8, 2)->nullable();
            $table->boolean('zero_based')->default(false);
            $table->text('justification')->nullable();
            $table->string('allocation_method', 20)->default('equal'); // equal|seasonal|manual
            $table->jsonb('seasonal_weights')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['budget_id', 'line_type', 'account_id']);
            $table->index(['tenant_id', 'budget_id']);
            $table->index(['tenant_id', 'account_id']);
        });

        Schema::create('accounting_budget_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('budget_id')->constrained('accounting_budgets')->cascadeOnDelete();
            $table->foreignUuid('budget_item_id')->constrained('accounting_budget_items')->cascadeOnDelete();
            $table->unsignedTinyInteger('month'); // 1..12
            $table->decimal('amount', 14, 2)->default(0);
            $table->timestampsTz();

            $table->unique(['budget_item_id', 'month']);
            $table->index(['tenant_id', 'budget_id', 'month']);
        });

        Schema::create('accounting_budget_revisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('budget_id')->constrained('accounting_budgets')->cascadeOnDelete();
            $table->unsignedInteger('revision_number');
            $table->text('reason');
            $table->jsonb('requested_changes')->nullable();
            $table->jsonb('before_snapshot')->nullable();
            $table->jsonb('after_snapshot')->nullable();
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->uuid('requested_by')->nullable();
            $table->timestampTz('requested_at')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('comments')->nullable();
            $table->timestampsTz();

            $table->unique(['budget_id', 'revision_number']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('accounting_budget_exceptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('budget_id')->nullable()->constrained('accounting_budgets')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignUuid('expense_id')->nullable()->constrained('accounting_expenses')->nullOnDelete();
            $table->unsignedSmallInteger('fiscal_year')->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->text('reason');
            $table->string('document_path', 500)->nullable();
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->uuid('requested_by')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('approval_comments')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'budget_id']);
            $table->index(['tenant_id', 'account_id']);
        });

        // -- Year end closing -----------------------------------------------
        Schema::create('accounting_year_closings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('fiscal_year');
            $table->date('period_start');
            $table->date('period_end');
            $table->string('status', 20)->default('closed'); // processing|closed
            $table->jsonb('checklist')->nullable();
            $table->boolean('checklist_complete')->default(false);
            $table->decimal('total_income', 14, 2)->default(0);
            $table->decimal('total_expense', 14, 2)->default(0);
            $table->decimal('net_surplus', 14, 2)->default(0);
            $table->foreignUuid('closing_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->foreignUuid('income_summary_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignUuid('retained_surplus_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->timestampTz('closed_at')->nullable();
            $table->uuid('closed_by')->nullable();
            $table->string('archive_path', 500)->nullable();
            $table->string('audit_package_path', 500)->nullable();
            $table->jsonb('report_snapshot')->nullable();
            $table->jsonb('closing_entries')->nullable();
            $table->jsonb('opening_balance_snapshot')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'fiscal_year']);
            $table->index(['tenant_id', 'status']);
        });

        // -- External auditor read-only access ------------------------------
        Schema::create('accounting_auditor_accesses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('access_code', 40);
            $table->string('auditor_name', 200);
            $table->string('organization', 200)->nullable();
            $table->string('email', 254)->nullable();
            $table->string('phone', 30)->nullable();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('access_start');
            $table->date('access_end');
            $table->string('status', 20)->default('active'); // active|revoked|expired
            $table->boolean('read_only')->default(true);
            $table->timestampTz('last_access_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->uuid('revoked_by')->nullable();
            $table->text('revoke_reason')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'access_code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'user_id']);
        });

        Schema::create('accounting_auditor_activity_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('auditor_access_id')->constrained('accounting_auditor_accesses')->cascadeOnDelete();
            $table->uuid('user_id')->nullable();
            $table->string('action', 100);
            $table->string('method', 10)->nullable();
            $table->string('path', 500)->nullable();
            $table->string('entity_type', 100)->nullable();
            $table->uuid('entity_id')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->text('user_agent')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'auditor_access_id']);
            $table->index(['tenant_id', 'created_at']);
        });

        Schema::create('accounting_audit_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('auditor_access_id')->constrained('accounting_auditor_accesses')->cascadeOnDelete();
            $table->uuid('user_id')->nullable();
            $table->string('note_type', 30)->default('general'); // general|finding|observation|question
            $table->string('title', 200)->nullable();
            $table->text('note');
            $table->string('entity_type', 100)->nullable();
            $table->uuid('entity_id')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'auditor_access_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_audit_notes');
        Schema::dropIfExists('accounting_auditor_activity_logs');
        Schema::dropIfExists('accounting_auditor_accesses');
        Schema::dropIfExists('accounting_year_closings');
        Schema::dropIfExists('accounting_budget_exceptions');
        Schema::dropIfExists('accounting_budget_revisions');
        Schema::dropIfExists('accounting_budget_allocations');
        Schema::dropIfExists('accounting_budget_items');
        Schema::dropIfExists('accounting_budgets');
        Schema::dropIfExists('accounting_month_closing_logs');
        Schema::dropIfExists('accounting_month_closings');
    }
};
