<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 12 (Accounting & Finance) - Phase 3:
     * Bank Management (multiple bank/mobile accounts with dedicated GL codes,
     * bank transactions, statement import & auto matching, monthly bank
     * reconciliation, cheque book register, cheque issuance & cheque receipts)
     * and Daily Cashbook (day start/end with physical cash count,
     * denomination, running balance feed, balance trend, day lock and
     * minimum balance alert settings).
     */
    public function up(): void
    {
        // -- Bank / Mobile accounts ------------------------------------------
        Schema::create('accounting_bank_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('account_kind', 20)->default('bank'); // bank|mobile_banking
            $table->string('bank_name', 150);
            $table->string('branch_name', 150)->nullable();
            $table->string('account_number', 60);
            $table->string('account_name', 150)->nullable();
            $table->string('account_type', 30)->default('current'); // current|savings|fixed_deposit|merchant
            $table->string('routing_number', 30)->nullable();
            $table->string('swift_code', 30)->nullable();
            $table->string('mobile_provider', 30)->nullable(); // bkash|nagad|rocket
            $table->decimal('opening_balance', 14, 2)->default(0);
            $table->date('opening_date')->nullable();
            $table->decimal('current_balance', 14, 2)->default(0);
            $table->string('status', 20)->default('active'); // active|inactive
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'account_id']);
            $table->unique(['tenant_id', 'account_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'account_kind']);
        });

        // -- Cheque books ---------------------------------------------------
        Schema::create('accounting_cheque_books', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->constrained('accounting_bank_accounts')->restrictOnDelete();
            $table->string('book_number', 60);
            $table->string('start_cheque_number', 40);
            $table->string('end_cheque_number', 40);
            $table->unsignedInteger('total_cheques')->default(0);
            $table->unsignedInteger('used_cheques')->default(0);
            $table->unsignedInteger('remaining_cheques')->default(0);
            $table->date('issue_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('status', 20)->default('active'); // active|exhausted|expired
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'bank_account_id', 'book_number']);
            $table->index(['tenant_id', 'bank_account_id', 'status']);
        });

        // -- Cheque issues --------------------------------------------------
        Schema::create('accounting_cheque_issues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->constrained('accounting_bank_accounts')->restrictOnDelete();
            $table->foreignUuid('cheque_book_id')->nullable()->constrained('accounting_cheque_books')->nullOnDelete();
            $table->string('cheque_number', 40);
            $table->string('payee_name', 150);
            $table->decimal('amount', 14, 2);
            $table->date('issue_date');
            $table->string('purpose', 255)->nullable();
            $table->string('favoring', 20)->default('order'); // order|bearer
            $table->foreignUuid('counter_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('status', 20)->default('issued'); // issued|delivered|cleared|bounced|cancelled|stale
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('cleared_at')->nullable();
            $table->timestampTz('bounced_at')->nullable();
            $table->text('bounce_reason')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestampTz('stale_at')->nullable();
            $table->decimal('bank_charge', 14, 2)->default(0);
            $table->unsignedInteger('recollection_count')->default(0);
            $table->timestampTz('recollected_at')->nullable();
            $table->uuid('bank_transaction_id')->nullable();
            $table->string('related_module', 60)->nullable();
            $table->string('reference_number', 80)->nullable();
            $table->string('document_path', 500)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'bank_account_id', 'cheque_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'bank_account_id']);
        });

        // -- Cheque receipts ------------------------------------------------
        Schema::create('accounting_cheque_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->nullable()->constrained('accounting_bank_accounts')->nullOnDelete();
            $table->string('payer_name', 150);
            $table->string('payer_phone', 30)->nullable();
            $table->string('payer_email', 150)->nullable();
            $table->uuid('payer_user_id')->nullable();
            $table->string('payer_bank_name', 150)->nullable();
            $table->string('cheque_number', 40);
            $table->date('cheque_date')->nullable();
            $table->date('received_date');
            $table->date('deposit_date')->nullable();
            $table->decimal('amount', 14, 2);
            $table->foreignUuid('counter_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('status', 20)->default('received'); // received|deposited|cleared|bounced
            $table->timestampTz('cleared_at')->nullable();
            $table->timestampTz('bounced_at')->nullable();
            $table->text('bounce_reason')->nullable();
            $table->decimal('bank_charge', 14, 2)->default(0);
            $table->unsignedInteger('recollection_count')->default(0);
            $table->timestampTz('recollected_at')->nullable();
            $table->uuid('bank_transaction_id')->nullable();
            $table->string('related_module', 60)->nullable();
            $table->string('reference_number', 80)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'bank_account_id']);
        });

        // -- Monthly bank reconciliations -----------------------------------
        Schema::create('accounting_bank_reconciliations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->constrained('accounting_bank_accounts')->restrictOnDelete();
            $table->string('period_month', 7); // YYYY-MM
            $table->date('period_start');
            $table->date('period_end');
            $table->date('statement_date')->nullable();
            $table->decimal('opening_balance', 14, 2)->nullable();
            $table->decimal('statement_closing_balance', 14, 2)->default(0);
            $table->decimal('system_balance', 14, 2)->default(0);
            $table->decimal('adjusted_bank_balance', 14, 2)->default(0);
            $table->decimal('adjusted_book_balance', 14, 2)->default(0);
            $table->string('status', 20)->default('draft'); // draft|locked
            $table->text('notes')->nullable();
            $table->timestampTz('locked_at')->nullable();
            $table->uuid('locked_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'bank_account_id', 'period_month']);
            $table->index(['tenant_id', 'status']);
        });

        // -- Bank transactions ----------------------------------------------
        Schema::create('accounting_bank_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->constrained('accounting_bank_accounts')->restrictOnDelete();
            $table->foreignUuid('transfer_bank_account_id')->nullable()->constrained('accounting_bank_accounts')->nullOnDelete();
            $table->string('transaction_type', 30); // deposit|withdrawal|bank_transfer|bank_charge|interest_received|cheque_deposit|cheque_payment
            $table->date('txn_date');
            $table->decimal('amount', 14, 2);
            $table->string('direction', 10); // debit (bank increases)|credit (bank decreases)
            $table->foreignUuid('counter_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->text('narration');
            $table->string('reference_number', 80)->nullable();
            $table->string('related_module', 60)->nullable();
            $table->string('document_path', 500)->nullable();
            $table->foreignUuid('cheque_issue_id')->nullable()->constrained('accounting_cheque_issues')->nullOnDelete();
            $table->foreignUuid('cheque_receipt_id')->nullable()->constrained('accounting_cheque_receipts')->nullOnDelete();
            $table->string('status', 20)->default('pending'); // pending|approved|reversed
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->foreignUuid('reversal_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->uuid('reversed_by')->nullable();
            $table->timestampTz('reversed_at')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->boolean('is_reconciled')->default(false);
            $table->timestampTz('reconciled_at')->nullable();
            $table->foreignUuid('reconciliation_id')->nullable()->constrained('accounting_bank_reconciliations')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'bank_account_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'txn_date']);
            $table->index(['tenant_id', 'transaction_type']);
        });

        // -- Bank statements -------------------------------------------------
        Schema::create('accounting_bank_statements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->constrained('accounting_bank_accounts')->restrictOnDelete();
            $table->string('file_name', 255)->nullable();
            $table->string('file_path', 500)->nullable();
            $table->string('file_format', 10)->default('csv'); // csv|pdf
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->decimal('opening_balance', 14, 2)->nullable();
            $table->decimal('closing_balance', 14, 2)->nullable();
            $table->unsignedInteger('total_lines')->default(0);
            $table->unsignedInteger('matched_lines')->default(0);
            $table->unsignedInteger('unmatched_lines')->default(0);
            $table->string('status', 30)->default('imported'); // imported|partially_matched|matched
            $table->text('notes')->nullable();
            $table->uuid('imported_by')->nullable();
            $table->timestampTz('imported_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->timestampsTz();

            $table->index(['tenant_id', 'bank_account_id']);
            $table->index(['tenant_id', 'status']);
        });

        // -- Bank statement lines --------------------------------------------
        Schema::create('accounting_bank_statement_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bank_statement_id')->constrained('accounting_bank_statements')->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->constrained('accounting_bank_accounts')->restrictOnDelete();
            $table->unsignedInteger('line_number')->default(1);
            $table->date('txn_date');
            $table->string('description', 500)->nullable();
            $table->string('reference_number', 80)->nullable();
            $table->string('cheque_number', 40)->nullable();
            $table->string('type', 10)->default('credit'); // credit (money in)|debit (money out)
            $table->decimal('amount', 14, 2);
            $table->decimal('balance', 14, 2)->nullable();
            $table->foreignUuid('matched_transaction_id')->nullable()->constrained('accounting_bank_transactions')->nullOnDelete();
            $table->string('match_type', 10)->nullable(); // auto|manual
            $table->timestampTz('matched_at')->nullable();
            $table->uuid('matched_by')->nullable();
            $table->boolean('is_reconciled')->default(false);
            $table->foreignUuid('reconciliation_id')->nullable()->constrained('accounting_bank_reconciliations')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'bank_statement_id']);
            $table->index(['tenant_id', 'bank_account_id']);
            $table->index(['tenant_id', 'matched_transaction_id']);
        });

        // -- Bank reconciliation items ---------------------------------------
        Schema::create('accounting_bank_reconciliation_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('reconciliation_id')->constrained('accounting_bank_reconciliations')->cascadeOnDelete();
            $table->string('item_type', 30); // deposit_in_transit|outstanding_cheque|bank_error|system_error
            $table->string('direction', 10)->default('add'); // add|less
            $table->decimal('amount', 14, 2);
            $table->string('description', 255)->nullable();
            $table->foreignUuid('transaction_id')->nullable()->constrained('accounting_bank_transactions')->nullOnDelete();
            $table->foreignUuid('statement_line_id')->nullable()->constrained('accounting_bank_statement_lines')->nullOnDelete();
            $table->boolean('is_auto')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'reconciliation_id']);
        });

        // -- Daily cashbook --------------------------------------------------
        Schema::create('accounting_daily_cashbooks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('cashbook_date');
            $table->string('status', 10)->default('open'); // open|closed
            $table->decimal('opening_cash_in_hand', 14, 2)->default(0);
            $table->decimal('opening_bank_balance', 14, 2)->default(0);
            $table->string('opening_source', 20)->default('manual'); // manual|previous_closing|ledger_balances
            $table->decimal('cash_count_opening', 14, 2)->nullable();
            $table->decimal('opening_discrepancy', 14, 2)->default(0);
            $table->text('opening_discrepancy_reason')->nullable();
            $table->foreignUuid('opening_adjustment_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->timestampTz('day_started_at')->nullable();
            $table->uuid('day_started_by')->nullable();
            $table->decimal('total_receipts', 14, 2)->default(0);
            $table->decimal('total_payments', 14, 2)->default(0);
            $table->decimal('closing_cash_in_hand', 14, 2)->default(0);
            $table->decimal('closing_bank_balance', 14, 2)->default(0);
            $table->decimal('closing_total', 14, 2)->default(0);
            $table->decimal('physical_cash_count', 14, 2)->nullable();
            $table->decimal('closing_discrepancy', 14, 2)->default(0);
            $table->string('closing_discrepancy_type', 20)->nullable(); // matched|shortage|excess
            $table->text('closing_discrepancy_reason')->nullable();
            $table->jsonb('denominations')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->uuid('closed_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'cashbook_date']);
            $table->index(['tenant_id', 'status']);
        });

        // -- Cashbook settings (minimum balance alert) -----------------------
        Schema::create('accounting_cashbook_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('minimum_balance', 14, 2)->default(0);
            $table->boolean('alert_enabled')->default(false);
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_cashbook_settings');
        Schema::dropIfExists('accounting_daily_cashbooks');
        Schema::dropIfExists('accounting_bank_reconciliation_items');
        Schema::dropIfExists('accounting_bank_statement_lines');
        Schema::dropIfExists('accounting_bank_statements');
        Schema::dropIfExists('accounting_bank_transactions');
        Schema::dropIfExists('accounting_bank_reconciliations');
        Schema::dropIfExists('accounting_cheque_receipts');
        Schema::dropIfExists('accounting_cheque_issues');
        Schema::dropIfExists('accounting_cheque_books');
        Schema::dropIfExists('accounting_bank_accounts');
    }
};
