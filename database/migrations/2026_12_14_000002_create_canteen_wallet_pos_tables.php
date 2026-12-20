<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 10 (Canteen Management) — Section 2 + 3: Digital Wallet + POS:
     * wallets, transactions, recharges, auto-recharge, limits, settings,
     * refunds, POS sales (+ items + payments), voids, quick sale buttons,
     * dynamic QR tokens.
     */
    public function up(): void
    {
        // ── Wallet (Student ও Staff এর স্বয়ংক্রিয় wallet) ──────────
        Schema::create('canteen_wallets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('wallet_id', 30); // Unique Wallet ID (printable QR)
            $table->foreignUuid('student_id')->nullable()->constrained('students')->cascadeOnDelete(); // Student হলে
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete(); // Staff হলে
            $table->decimal('balance', 12, 2)->default(0);
            $table->string('status', 20)->default('active'); // active|suspended|closed
            $table->timestampTz('last_transaction_at')->nullable();
            $table->string('card_number', 30)->nullable(); // Physical Canteen Card (optional)
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'wallet_id']);
            $table->unique('student_id'); // প্রতি student একটাই wallet
            $table->unique('user_id');
            $table->index(['tenant_id', 'status']);
        });

        // ── Wallet Transaction Ledger ──────────────────────────────
        Schema::create('canteen_wallet_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('wallet_id')->constrained('canteen_wallets')->cascadeOnDelete();
            $table->string('txn_type', 30); // recharge|purchase|void_restore|refund|adjustment
            $table->decimal('amount', 12, 2); // + credit / - debit
            $table->decimal('balance_after', 12, 2);
            $table->string('payment_method', 20)->nullable(); // cash|bkash|nagad|card|bank|wallet
            $table->string('reference_no', 100)->nullable();
            $table->uuid('pos_sale_id')->nullable(); // purchase/void হলে sale link
            $table->uuid('performed_by')->nullable(); // user id
            $table->string('note', 255)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['wallet_id', 'created_at']);
            $table->index(['tenant_id', 'txn_type']);
        });

        // ── Recharge (counter / online / bulk / auto) ──────────────
        Schema::create('canteen_wallet_recharges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('wallet_id')->constrained('canteen_wallets')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('payment_method', 20); // cash|bkash|nagad|card|bank_transfer
            $table->string('reference_no', 100)->nullable(); // trx id
            $table->string('source', 20)->default('counter'); // counter|online|bulk|auto
            $table->uuid('recharged_by')->nullable(); // user id
            $table->uuid('parent_user_id')->nullable(); // online হলে parent
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['wallet_id', 'created_at']);
            $table->index(['tenant_id', 'source']);
        });

        // ── Auto Recharge Setup (parent configure) ─────────────────
        Schema::create('canteen_auto_recharge_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('wallet_id')->constrained('canteen_wallets')->cascadeOnDelete();
            $table->decimal('trigger_below', 12, 2)->default(100); // Balance ৳100 এর নিচে গেলে
            $table->decimal('recharge_amount', 12, 2)->default(500); // ৳500 add হবে
            $table->string('source', 20)->default('bkash_autopay'); // saved_card|bkash_autopay
            $table->boolean('is_enabled')->default(true);
            $table->foreignUuid('configured_by')->nullable(); // parent user id
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('wallet_id');
            $table->index('tenant_id');
        });

        // ── Spending Limits (daily + category + time-based) ────────
        Schema::create('canteen_wallet_limits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('wallet_id')->constrained('canteen_wallets')->cascadeOnDelete();
            $table->decimal('daily_limit', 12, 2)->nullable(); // প্রতিদিন সর্বোচ্চ
            $table->json('category_limits')->nullable(); // {"snacks":50,"stationery":100}
            $table->json('time_limits')->nullable(); // {"breakfast":50,"lunch":null,"snacks":50}
            $table->decimal('low_balance_threshold', 12, 2)->nullable(); // Parent Custom threshold (system default থেকে আলাদা হলে)
            $table->boolean('purchase_blocked_outside_time')->default(true); // Time এর বাইরে restrict
            $table->boolean('emergency_override')->default(false); // Parent Override
            $table->foreignUuid('set_by')->nullable(); // parent user id
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('wallet_id');
            $table->index('tenant_id');
        });

        // ── Wallet Settings (tenant-level config) ──────────────────
        Schema::create('canteen_wallet_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('min_recharge', 12, 2)->default(20); // Minimum Recharge Amount
            $table->decimal('max_recharge', 12, 2)->default(5000); // Maximum Recharge Amount
            $table->decimal('low_balance_threshold', 12, 2)->default(100); // System Default ৳100
            $table->string('low_balance_frequency', 20)->default('once'); // once|every_txn|daily
            $table->decimal('credit_limit_allowed', 12, 2)->default(0); // Zero balance এ credit (0 = off)
            $table->boolean('staff_override_allowed')->default(false); // Emergency food policy
            $table->integer('void_time_limit_hours')->default(24); // Void এর Time Limit
            $table->boolean('receipt_print_default')->default(false); // Default: digital only
            $table->integer('qr_validity_minutes')->default(5); // Dynamic QR ৫ মিনিট
            $table->boolean('rush_hour_active')->default(false); // Quick Mode (Rush Hour) toggle
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();
        });

        // ── Wallet Refund (TC / year-end / close / error) ──────────
        Schema::create('canteen_wallet_refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('wallet_id')->constrained('canteen_wallets')->cascadeOnDelete();
            $table->string('reason', 30); // tc_leave|year_end|wallet_close|system_error
            $table->decimal('requested_amount', 12, 2);
            $table->decimal('refunded_amount', 12, 2)->nullable(); // pending txn বাদ দিয়ে
            $table->string('refund_method', 20)->nullable(); // cash|bank_transfer|bkash|nagad
            $table->string('status', 20)->default('pending'); // pending|approved|paid|rejected
            $table->text('notes')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index('wallet_id');
        });

        // ── POS Sale (counter transaction) ─────────────────────────
        Schema::create('canteen_pos_sales', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('receipt_number', 30); // Unique Receipt Number
            $table->uuid('cashier_id'); // Cashier নাম
            $table->foreignUuid('wallet_id')->nullable()->constrained('canteen_wallets')->nullOnDelete(); // Student হলে
            $table->string('customer_type', 20)->default('student'); // student|staff|visitor|anonymous
            $table->string('customer_name', 150)->nullable(); // anonymous/visitor হলে
            $table->uuid('parent_sale_id')->nullable(); // Split payment — একই bill এর ভাগ
            $table->string('sale_mode', 20)->default('normal'); // normal|quick|rush
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0); // Admin permission এ
            $table->decimal('tax', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('payment_method', 20)->default('cash'); // wallet|cash|mixed|split
            $table->decimal('wallet_paid', 12, 2)->default(0); // wallet অংশ
            $table->decimal('cash_paid', 12, 2)->default(0); // cash অংশ
            $table->decimal('change_given', 12, 2)->default(0); // Cash এ Change
            $table->string('status', 20)->default('completed'); // completed|cancelled|voided
            $table->string('note', 255)->nullable();
            $table->boolean('receipt_printed', default: false)->default(false);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'receipt_number']);
            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'status']);
            $table->index('wallet_id');
        });

        // ── POS Sale Item (cart breakdown) ─────────────────────────
        Schema::create('canteen_pos_sale_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('pos_sale_id')->constrained('canteen_pos_sales')->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->foreignUuid('variant_id')->nullable()->constrained('canteen_item_variants')->nullOnDelete();
            $table->foreignUuid('combo_id')->nullable()->constrained('canteen_combos')->nullOnDelete(); // Combo হলে
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 10, 2); // effective price (special/bulk applied)
            $table->decimal('line_discount', 10, 2)->default(0);
            $table->decimal('line_total', 12, 2);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('pos_sale_id');
            $table->index('item_id');
        });

        // ── POS Sale Payment (mixed + split এর প্রতি ভাগ) ──────────
        Schema::create('canteen_pos_sale_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('pos_sale_id')->constrained('canteen_pos_sales')->cascadeOnDelete();
            $table->string('payment_method', 20); // wallet|cash
            $table->foreignUuid('wallet_id')->nullable()->constrained('canteen_wallets')->nullOnDelete(); // wallet ভাগ হলে
            $table->decimal('amount', 12, 2);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('pos_sale_id');
            $table->index('wallet_id');
        });

        // ── Sale Void (payment এর পরে, কারণসহ) ─────────────────────
        Schema::create('canteen_sale_voids', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('pos_sale_id')->constrained('canteen_pos_sales')->cascadeOnDelete();
            $table->string('reason', 500); // কারণ mandatory
            $table->uuid('voided_by'); // Supervisor permission
            $table->decimal('wallet_restored', 12, 2)->default(0); // Void হলে restore
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('pos_sale_id');
            $table->index('tenant_id');
        });

        // ── Quick Sale Buttons (fast-moving item, max 16-20) ───────
        Schema::create('canteen_quick_sale_buttons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('canteen_items')->cascadeOnDelete();
            $table->foreignUuid('variant_id')->nullable()->constrained('canteen_item_variants')->nullOnDelete();
            $table->integer('display_order')->default(0); // button position
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'item_id', 'variant_id']);
            $table->index(['tenant_id', 'display_order']);
        });

        // ── Dynamic QR Token (mobile one-time, ৫ মিনিট validity) ───
        Schema::create('canteen_dynamic_qr_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('wallet_id')->constrained('canteen_wallets')->cascadeOnDelete();
            $table->string('token', 64);
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable(); // one-time use
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('token');
            $table->index(['wallet_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canteen_dynamic_qr_tokens');
        Schema::dropIfExists('canteen_quick_sale_buttons');
        Schema::dropIfExists('canteen_sale_voids');
        Schema::dropIfExists('canteen_pos_sale_payments');
        Schema::dropIfExists('canteen_pos_sale_items');
        Schema::dropIfExists('canteen_pos_sales');
        Schema::dropIfExists('canteen_wallet_refunds');
        Schema::dropIfExists('canteen_wallet_settings');
        Schema::dropIfExists('canteen_wallet_limits');
        Schema::dropIfExists('canteen_auto_recharge_settings');
        Schema::dropIfExists('canteen_wallet_recharges');
        Schema::dropIfExists('canteen_wallet_transactions');
        Schema::dropIfExists('canteen_wallets');
    }
};
