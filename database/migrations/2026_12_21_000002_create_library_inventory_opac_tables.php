<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 11 (Library Management) — Section 6, 7 & Reporting:
     * Inventory Management (stock verification, weeding/withdrawal,
     * purchase recommendations/requests, asset valuation/depreciation),
     * OPAC (search history, reviews, reading lists, achievement badges)
     * and reporting support.
     */
    public function up(): void
    {
        // ── Additive: Inventory / OPAC settings ─────────────────────
        Schema::table('library_settings', function (Blueprint $table) {
            $table->decimal('depreciation_rate_percent', 5, 2)->default(10);
            $table->unsignedInteger('low_stock_threshold')->default(2);
            $table->unsignedInteger('weeding_no_issue_years')->default(5);
            $table->boolean('opac_public_enabled')->default(true);
        });

        // ── Additive: current market value for copies (valuation method) ──
        Schema::table('library_book_copies', function (Blueprint $table) {
            $table->decimal('market_value', 10, 2)->nullable();
        });

        // ── Stock Verification (physical / annual / periodic / random / spot) ──
        Schema::create('library_stock_verifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('verification_type', 30)->default('annual');
            // annual|periodic|random_sampling|spot_check
            $table->string('scope_type', 20)->default('all'); // all|section|shelf
            $table->string('section_name', 100)->nullable();
            $table->foreignUuid('shelf_id')->nullable()->constrained('library_shelves')->nullOnDelete();
            $table->unsignedInteger('sample_size')->nullable();
            $table->date('scheduled_date')->nullable();
            $table->string('status', 20)->default('planned');
            // planned|in_progress|completed|archived
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->unsignedInteger('expected_count')->default(0);
            $table->unsignedInteger('scanned_count')->default(0);
            $table->unsignedInteger('present_count')->default(0);
            $table->unsignedInteger('missing_count')->default(0);
            $table->unsignedInteger('extra_count')->default(0);
            $table->jsonb('report_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('conducted_by')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'verification_type']);
            $table->index(['tenant_id', 'scheduled_date']);
        });

        // ── Stock Verification Item (present / missing / extra) ──────
        Schema::create('library_stock_verification_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('verification_id')->constrained('library_stock_verifications')->cascadeOnDelete();
            $table->foreignUuid('copy_id')->nullable()->constrained('library_book_copies')->nullOnDelete();
            $table->foreignUuid('book_id')->nullable()->constrained('library_books')->nullOnDelete();
            $table->string('accession_number', 60)->nullable();
            $table->string('barcode', 60)->nullable();
            $table->boolean('expected_present')->default(true);
            $table->string('verification_status', 20); // present|missing|extra
            $table->boolean('is_borrowed')->default(false);
            $table->string('resolution', 30)->nullable();
            // ok_borrowed|investigation|adjusted_lost|adjusted_withdrawn|confirmed_present|dismissed
            $table->text('resolution_reason')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->uuid('resolved_by')->nullable();
            $table->timestampTz('scanned_at')->nullable();
            $table->uuid('scanned_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['verification_id', 'verification_status'], 'lsvi_verification_status_idx');
            $table->index(['tenant_id', 'copy_id']);
            $table->index(['tenant_id', 'verification_status'], 'lsvi_tenant_status_idx');
        });

        // ── Weeding Recommendation (auto-generated per copy) ─────────
        Schema::create('library_weeding_recommendations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignUuid('copy_id')->constrained('library_book_copies')->cascadeOnDelete();
            $table->jsonb('criteria')->nullable(); // string[]
            $table->text('reason')->nullable();
            $table->date('last_borrowed_at')->nullable();
            $table->unsignedInteger('days_since_last_issue')->nullable();
            $table->string('copy_condition', 20)->nullable();
            $table->unsignedInteger('duplicate_count')->default(0);
            $table->unsignedInteger('issue_count')->default(0);
            $table->string('status', 20)->default('pending');
            // pending|approved|dismissed|withdrawn
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'book_id']);
            $table->index(['tenant_id', 'copy_id']);
        });

        // ── Withdrawal + Disposal Record ────────────────────────────
        Schema::create('library_withdrawals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('copy_id')->constrained('library_book_copies')->cascadeOnDelete();
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignUuid('weeding_recommendation_id')->nullable()
                ->constrained('library_weeding_recommendations')->nullOnDelete();
            $table->string('withdrawal_reason', 40);
            // poor_condition|damaged|outdated_edition|low_usage|duplicate|obsolete_content|lost_or_missing|other
            $table->text('reason_notes')->nullable();
            $table->string('disposal_method', 20); // discard|donate|sell
            $table->date('disposal_date')->nullable();
            $table->text('disposal_notes')->nullable();
            $table->string('buyer_or_recipient', 200)->nullable();
            $table->decimal('disposal_income', 12, 2)->default(0);
            $table->timestampTz('income_recorded_at')->nullable();
            $table->string('income_reference', 100)->nullable();
            $table->uuid('withdrawn_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'disposal_method']);
            $table->index(['tenant_id', 'withdrawal_reason']);
            $table->index(['tenant_id', 'disposal_date']);
            $table->index(['tenant_id', 'copy_id']);
        });

        // ── Purchase Recommendation (auto / syllabus / teacher / author) ──
        Schema::create('library_purchase_recommendations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('book_id')->nullable()->constrained('library_books')->nullOnDelete();
            $table->string('title', 255);
            $table->string('author', 200)->nullable();
            $table->string('isbn', 30)->nullable();
            $table->string('subject', 150)->nullable();
            $table->string('class_level', 100)->nullable();
            $table->string('source', 30)->default('low_stock');
            // high_demand|low_stock|new_syllabus|popular_author|teacher_recommendation
            $table->unsignedInteger('current_stock')->default(0);
            $table->unsignedInteger('available_copies')->default(0);
            $table->unsignedInteger('reservation_queue_count')->default(0);
            $table->string('demand_indicator', 20)->default('low'); // high|medium|low
            $table->decimal('demand_score', 8, 2)->default(0);
            $table->unsignedInteger('recommended_quantity')->default(1);
            $table->decimal('estimated_unit_cost', 10, 2)->default(0);
            $table->decimal('estimated_total_cost', 12, 2)->default(0);
            $table->string('priority', 10)->default('medium'); // high|medium|low
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('open'); // open|converted|dismissed|fulfilled
            $table->uuid('recommended_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'source']);
            $table->index(['tenant_id', 'priority']);
        });

        // ── Purchase Request (from recommendation → admin approval) ──
        Schema::create('library_purchase_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('request_number', 40);
            $table->foreignUuid('recommendation_id')->nullable()
                ->constrained('library_purchase_recommendations')->nullOnDelete();
            $table->uuid('requested_by')->nullable();
            $table->timestampTz('requested_at');
            $table->string('priority', 10)->default('medium');
            $table->string('status', 25)->default('pending_approval');
            // pending_approval|approved|rejected|completed|cancelled
            $table->decimal('total_estimated_cost', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestampTz('sent_to_procurement_at')->nullable();
            $table->string('procurement_reference', 100)->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->uuid('received_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'request_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'priority']);
        });

        // ── Purchase Request Item ───────────────────────────────────
        Schema::create('library_purchase_request_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('purchase_request_id')->constrained('library_purchase_requests')->cascadeOnDelete();
            $table->foreignUuid('book_id')->nullable()->constrained('library_books')->nullOnDelete();
            $table->string('title', 255);
            $table->string('author', 200)->nullable();
            $table->string('isbn', 30)->nullable();
            $table->string('subject', 150)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('estimated_unit_cost', 10, 2)->default(0);
            $table->decimal('estimated_total_cost', 12, 2)->default(0);
            $table->unsignedInteger('received_quantity')->default(0);
            $table->decimal('actual_unit_cost', 10, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['purchase_request_id'], 'lpri_purchase_request_idx');
            $table->index(['tenant_id', 'book_id']);
        });

        // ── Asset Depreciation / Annual Asset Report Record ─────────
        Schema::create('library_asset_depreciations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('method', 20)->default('depreciation'); // purchase_price|market_value|depreciation
            $table->decimal('rate_percent', 5, 2)->default(10);
            $table->decimal('opening_stock_value', 14, 2)->default(0);
            $table->decimal('additions_value', 14, 2)->default(0);
            $table->decimal('deductions_value', 14, 2)->default(0);
            $table->decimal('total_depreciation', 14, 2)->default(0);
            $table->decimal('closing_stock_value', 14, 2)->default(0);
            $table->decimal('net_asset_value', 14, 2)->default(0);
            $table->jsonb('category_breakdown')->nullable();
            $table->string('status', 20)->default('generated'); // generated|recorded
            $table->timestampTz('accounts_recorded_at')->nullable();
            $table->string('accounts_reference', 100)->nullable();
            $table->uuid('generated_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'year']);
            $table->index(['tenant_id', 'status']);
        });

        // ── OPAC Search History (user + usage analytics) ────────────
        Schema::create('library_search_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->nullable()->constrained('library_members')->nullOnDelete();
            $table->uuid('user_id')->nullable();
            $table->string('query', 500);
            $table->string('search_type', 20)->default('simple'); // simple|advanced|suggest
            $table->jsonb('filters')->nullable();
            $table->unsignedInteger('result_count')->default(0);
            $table->string('source', 20)->default('app'); // app|web
            $table->timestampsTz();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'query']);
            $table->index(['tenant_id', 'member_id']);
        });

        // ── Book Review & Rating (OPAC detail / search result) ──────
        Schema::create('library_book_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->text('review')->nullable();
            $table->timestampsTz();

            $table->unique(['book_id', 'member_id'], 'lbr_book_member_unique');
            $table->index(['tenant_id', 'book_id']);
            $table->index(['tenant_id', 'member_id']);
        });

        // ── Reading List ────────────────────────────────────────────
        Schema::create('library_reading_lists', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'member_id']);
        });

        // ── Reading List Item ───────────────────────────────────────
        Schema::create('library_reading_list_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('reading_list_id')->constrained('library_reading_lists')->cascadeOnDelete();
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->text('notes')->nullable();
            $table->timestampTz('added_at')->nullable();
            $table->timestampsTz();

            $table->unique(['reading_list_id', 'book_id'], 'lrli_list_book_unique');
            $table->index(['tenant_id', 'book_id']);
        });

        // ── Achievement Badge (gamification; builtin + custom) ──────
        Schema::create('library_achievement_badges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->string('icon', 50)->nullable();
            $table->unsignedInteger('threshold_books')->default(10);
            $table->boolean('is_builtin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'name']);
            $table->index(['tenant_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_achievement_badges');
        Schema::dropIfExists('library_reading_list_items');
        Schema::dropIfExists('library_reading_lists');
        Schema::dropIfExists('library_book_reviews');
        Schema::dropIfExists('library_search_histories');
        Schema::dropIfExists('library_asset_depreciations');
        Schema::dropIfExists('library_purchase_request_items');
        Schema::dropIfExists('library_purchase_requests');
        Schema::dropIfExists('library_purchase_recommendations');
        Schema::dropIfExists('library_withdrawals');
        Schema::dropIfExists('library_weeding_recommendations');
        Schema::dropIfExists('library_stock_verification_items');
        Schema::dropIfExists('library_stock_verifications');

        Schema::table('library_book_copies', function (Blueprint $table) {
            $table->dropColumn(['market_value']);
        });

        Schema::table('library_settings', function (Blueprint $table) {
            $table->dropColumn([
                'depreciation_rate_percent',
                'low_stock_threshold',
                'weeding_no_issue_years',
                'opac_public_enabled',
            ]);
        });
    }
};
