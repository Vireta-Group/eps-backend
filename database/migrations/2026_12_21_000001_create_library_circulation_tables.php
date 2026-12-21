<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 11 (Library Management) — Section 4 & 5: Issue/Return,
     * Renewal, Physical Reservation/Hold, Overdue, Fine Management,
     * Damage Assessment/Dispute and Lost Book.
     */
    public function up(): void
    {
        // ── Additive: Circulation / Fine settings on library_settings ──
        Schema::table('library_settings', function (Blueprint $table) {
            $table->string('due_date_calculation', 20)->default('calendar'); // calendar|working_days
            $table->boolean('extend_due_date_for_holidays')->default(true);
            $table->string('fine_calculation_method', 20)->default('calendar'); // calendar|working_days
            $table->string('fine_cap_type', 20)->default('fixed'); // fixed|book_price_percent
            $table->decimal('fine_max_fixed', 10, 2)->default(500);
            $table->decimal('fine_book_price_cap_percent', 5, 2)->default(50);
            $table->unsignedInteger('reservation_hold_days')->default(3);
            $table->unsignedInteger('reservation_reminder_hours')->default(24);
            $table->decimal('waive_librarian_max_amount', 10, 2)->nullable();
            $table->decimal('lost_processing_fee', 10, 2)->default(0);
        });

        // ── Additive: Borrowing privilege suspension on members ─────────
        Schema::table('library_members', function (Blueprint $table) {
            $table->boolean('borrowing_suspended')->default(false);
            $table->timestampTz('borrowing_suspended_at')->nullable();
            $table->timestampTz('borrowing_suspended_until')->nullable();
            $table->text('borrowing_suspend_reason')->nullable();
            $table->uuid('borrowing_suspended_by')->nullable();
        });

        // ── Issue (physical book issue / return lifecycle) ──────────────
        Schema::create('library_issues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('issue_number', 40);
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignUuid('copy_id')->constrained('library_book_copies')->cascadeOnDelete();
            $table->date('issue_date');
            $table->timestampTz('issued_at');
            $table->date('due_date');
            $table->date('return_date')->nullable();
            $table->timestampTz('returned_at')->nullable();
            $table->unsignedInteger('borrowing_period_days')->default(14);
            $table->unsignedInteger('max_renewals')->default(0);
            $table->unsignedInteger('renewal_count')->default(0);
            $table->decimal('fine_per_day', 10, 2)->default(0);
            $table->string('status', 20)->default('issued'); // issued|returned|lost
            $table->string('condition_at_issue', 20)->nullable();
            $table->string('condition_at_return', 20)->nullable();
            $table->text('return_condition_notes')->nullable();
            $table->boolean('is_overdue')->default(false);
            $table->unsignedInteger('overdue_days')->default(0);
            $table->timestampTz('overdue_flagged_at')->nullable();
            $table->timestampTz('reminder_3day_sent_at')->nullable();
            $table->timestampTz('reminder_1day_sent_at')->nullable();
            $table->timestampTz('reminder_due_sent_at')->nullable();
            $table->date('last_overdue_notified_on')->nullable();
            $table->timestampTz('admin_alert_sent_at')->nullable();
            $table->timestampTz('parent_notified_at')->nullable();
            $table->uuid('issued_by')->nullable();
            $table->uuid('returned_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'issue_number']);
            $table->index(['tenant_id', 'member_id', 'status']);
            $table->index(['tenant_id', 'copy_id', 'status']);
            $table->index(['tenant_id', 'book_id', 'status']);
            $table->index(['tenant_id', 'status', 'due_date']);
            $table->index(['tenant_id', 'is_overdue']);
        });

        // ── Renewal history ─────────────────────────────────────────────
        Schema::create('library_issue_renewals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('issue_id')->constrained('library_issues')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->date('previous_due_date');
            $table->date('new_due_date');
            $table->string('renewal_type', 20)->default('normal'); // normal|special
            $table->unsignedInteger('days');
            $table->unsignedInteger('renew_number')->default(1);
            $table->boolean('was_overdue')->default(false);
            $table->text('reason')->nullable();
            $table->uuid('performed_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'issue_id']);
            $table->index(['tenant_id', 'member_id']);
        });

        // ── Physical Book Reservation / Hold Queue ──────────────────────
        Schema::create('library_reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->foreignUuid('copy_id')->nullable()->constrained('library_book_copies')->nullOnDelete();
            $table->unsignedInteger('queue_position')->default(0);
            $table->unsignedInteger('priority')->default(0);
            $table->string('status', 20)->default('waiting'); // waiting|held|fulfilled|expired|cancelled
            $table->timestampTz('reserved_at');
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('notified_at')->nullable();
            $table->timestampTz('reminder_sent_at')->nullable();
            $table->timestampTz('fulfilled_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignUuid('fulfilled_issue_id')->nullable()->constrained('library_issues')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'book_id', 'status', 'queue_position']);
            $table->index(['tenant_id', 'member_id', 'status']);
            $table->index(['tenant_id', 'copy_id', 'status']);
            $table->index(['tenant_id', 'expires_at']);
        });

        // ── Damage Assessment (before/after condition + photo evidence) ─
        Schema::create('library_damage_assessments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('issue_id')->constrained('library_issues')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignUuid('copy_id')->constrained('library_book_copies')->cascadeOnDelete();
            $table->string('condition_category', 30)->default('good'); // good|minor_damage|major_damage|unusable
            $table->string('before_condition', 30)->nullable();
            $table->string('after_condition', 30)->nullable();
            $table->text('description')->nullable();
            $table->jsonb('photo_paths')->nullable();
            $table->decimal('repair_estimate', 10, 2)->nullable();
            $table->decimal('book_price', 10, 2)->nullable();
            $table->decimal('fine_amount', 10, 2)->default(0);
            $table->uuid('fine_id')->nullable();
            $table->timestampTz('assessed_at');
            $table->uuid('assessed_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'issue_id']);
            $table->index(['tenant_id', 'member_id']);
            $table->index(['tenant_id', 'condition_category']);
        });

        // ── Lost Book Record ────────────────────────────────────────────
        Schema::create('library_lost_books', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('issue_id')->constrained('library_issues')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignUuid('copy_id')->constrained('library_book_copies')->cascadeOnDelete();
            $table->string('reported_by_type', 20)->default('member'); // member|librarian
            $table->uuid('reported_by')->nullable();
            $table->timestampTz('reported_at');
            $table->date('lost_date')->nullable();
            $table->unsignedInteger('days_overdue')->default(0);
            $table->string('price_source', 20)->default('purchase'); // purchase|market
            $table->decimal('book_price', 10, 2)->default(0);
            $table->decimal('processing_fee', 10, 2)->default(0);
            $table->decimal('fine_amount', 10, 2)->default(0);
            $table->uuid('fine_id')->nullable();
            $table->string('status', 20)->default('pending'); // pending|paid|recovered
            $table->timestampTz('recovered_at')->nullable();
            $table->string('recovery_condition', 20)->nullable();
            $table->string('recovery_action', 30)->nullable(); // return_to_stock|withdrawn
            $table->decimal('refund_amount', 10, 2)->default(0);
            $table->text('refund_notes')->nullable();
            $table->uuid('recovered_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'member_id']);
            $table->index(['tenant_id', 'issue_id']);
        });

        // ── Fine (overdue / damage / lost) ──────────────────────────────
        Schema::create('library_fines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('fine_number', 40);
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->foreignUuid('issue_id')->nullable()->constrained('library_issues')->nullOnDelete();
            $table->foreignUuid('book_id')->nullable()->constrained('library_books')->nullOnDelete();
            $table->foreignUuid('copy_id')->nullable()->constrained('library_book_copies')->nullOnDelete();
            $table->string('type', 20)->default('overdue'); // overdue|damage|lost
            $table->uuid('source_id')->nullable();
            $table->decimal('fine_per_day', 10, 2)->nullable();
            $table->unsignedInteger('overdue_days')->default(0);
            $table->date('fine_date');
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->decimal('waived_amount', 10, 2)->default(0);
            $table->decimal('paid_amount', 10, 2)->default(0);
            $table->decimal('balance_amount', 10, 2)->default(0);
            $table->string('status', 20)->default('pending'); // pending|partial|paid|waived
            $table->boolean('is_finalized')->default(false);
            $table->date('last_calculated_on')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'fine_number']);
            $table->index(['tenant_id', 'member_id', 'status']);
            $table->index(['tenant_id', 'type']);
            $table->index(['tenant_id', 'issue_id']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Fine Payment (cash / online / wallet, partial allowed) ──────
        Schema::create('library_fine_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fine_id')->constrained('library_fines')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->string('receipt_number', 40);
            $table->decimal('amount', 10, 2);
            $table->string('payment_method', 20)->default('cash'); // cash|online|wallet
            $table->string('reference_no', 100)->nullable();
            $table->timestampTz('paid_at');
            $table->uuid('received_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'receipt_number']);
            $table->index(['tenant_id', 'fine_id']);
            $table->index(['tenant_id', 'member_id']);
            $table->index(['tenant_id', 'paid_at']);
        });

        // ── Fine Waiver (full / partial / percentage + approval) ────────
        Schema::create('library_fine_waivers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fine_id')->constrained('library_fines')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->string('waiver_type', 20); // full|partial|percentage
            $table->decimal('waiver_value', 10, 2)->nullable();
            $table->decimal('amount', 10, 2);
            $table->string('reason_category', 40); // medical_emergency|natural_disaster|system_error|goodwill_gesture|special_circumstance
            $table->text('reason');
            $table->string('status', 20)->default('approved'); // pending|approved|rejected
            $table->uuid('requested_by')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->uuid('rejected_by')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'fine_id']);
            $table->index(['tenant_id', 'member_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'reason_category']);
        });

        // ── Damage Fine Dispute (member → review → final decision) ──────
        Schema::create('library_damage_disputes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('damage_assessment_id')->constrained('library_damage_assessments')->cascadeOnDelete();
            $table->foreignUuid('fine_id')->constrained('library_fines')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->text('reason');
            $table->jsonb('evidence_photo_paths')->nullable();
            $table->string('status', 20)->default('pending'); // pending|upheld|waived|partially_waived
            $table->decimal('waived_amount', 10, 2)->default(0);
            $table->text('decision_notes')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'fine_id']);
            $table->index(['tenant_id', 'member_id']);
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_damage_disputes');
        Schema::dropIfExists('library_fine_waivers');
        Schema::dropIfExists('library_fine_payments');
        Schema::dropIfExists('library_fines');
        Schema::dropIfExists('library_lost_books');
        Schema::dropIfExists('library_damage_assessments');
        Schema::dropIfExists('library_reservations');
        Schema::dropIfExists('library_issue_renewals');
        Schema::dropIfExists('library_issues');

        Schema::table('library_members', function (Blueprint $table) {
            $table->dropColumn([
                'borrowing_suspended',
                'borrowing_suspended_at',
                'borrowing_suspended_until',
                'borrowing_suspend_reason',
                'borrowing_suspended_by',
            ]);
        });

        Schema::table('library_settings', function (Blueprint $table) {
            $table->dropColumn([
                'due_date_calculation',
                'extend_due_date_for_holidays',
                'fine_calculation_method',
                'fine_cap_type',
                'fine_max_fixed',
                'fine_book_price_cap_percent',
                'reservation_hold_days',
                'reservation_reminder_hours',
                'waive_librarian_max_amount',
                'lost_processing_fee',
            ]);
        });
    }
};
