<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ১. Fee Structure — one structure per academic year (draft → published)
        Schema::create('fee_structures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('academic_year_id')->constrained()->cascadeOnDelete();
            $table->string('structure_name', 100);
            $table->string('structure_name_bn', 200)->nullable();
            $table->text('description')->nullable();
            $table->string('status', 20)->default('draft'); // draft|published|archived
            $table->timestampTz('published_at')->nullable();
            $table->uuid('published_by')->nullable();
            $table->uuid('copied_from_id')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'academic_year_id']);
            $table->index('status');
        });

        // Fee Heads — fee categories (admission components, tuition, exam, transport, residential, meal, lab, library fine, custom)
        Schema::create('fee_heads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('head_code', 30);
            $table->string('head_name', 100);
            $table->string('head_name_bn', 200)->nullable();
            $table->string('head_type', 30); // admission|tuition|exam|transport|residential|meal|lab|library_fine|custom
            $table->text('description')->nullable();
            $table->string('frequency', 20)->default('monthly'); // one_time|monthly|yearly|on_demand
            $table->boolean('is_refundable')->default(false);
            $table->boolean('is_taxable')->default(false);
            $table->boolean('is_mandatory')->default(true);
            $table->string('refund_policy_note', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'head_code']);
            $table->index(['tenant_id', 'head_type']);
        });

        // Fee Structure Items — rate matrix: head × class / section / shift / room type / meal plan / exam type
        Schema::create('fee_structure_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fee_structure_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fee_head_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('school_class_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('school_section_id')->nullable()->constrained()->nullOnDelete();
            $table->string('shift', 20)->nullable(); // morning|day|evening
            $table->string('room_type', 50)->nullable();
            $table->string('meal_plan', 50)->nullable();
            $table->foreignUuid('exam_type_id')->nullable()->constrained('exam_types')->nullOnDelete();
            $table->decimal('amount', 12, 2)->default(0);
            $table->date('effective_date')->nullable(); // mid-year fee change
            $table->boolean('applies_to_existing')->default(false); // change applies to existing unpaid bills
            $table->text('note')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['fee_structure_id', 'fee_head_id']);
            $table->index('school_class_id');
        });

        // ৪. Scholarships
        Schema::create('scholarships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('scholarship_name', 150);
            $table->string('scholarship_name_bn', 250)->nullable();
            $table->text('description')->nullable();
            $table->string('scholarship_type', 30); // merit_based|need_based|special_category|sports|external|custom
            $table->string('discount_type', 20); // percentage|fixed_amount|full_waiver
            $table->decimal('discount_value', 12, 2)->default(0);
            $table->json('applicable_heads')->nullable(); // fee_head_ids; null = all fees
            $table->integer('max_beneficiaries')->nullable();
            $table->integer('duration_months')->nullable();
            $table->string('renewal_policy', 20)->default('manual'); // manual|auto
            $table->text('eligibility_criteria')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_active']);
        });

        // Scholarship assignments to students
        Schema::create('student_scholarships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('scholarship_id')->constrained()->cascadeOnDelete();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->string('document_reference', 255)->nullable();
            $table->string('status', 20)->default('active'); // active|expired|revoked
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['student_id', 'status']);
        });

        // Sibling / staff-child / custom discounts
        Schema::create('student_discounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->string('discount_category', 20); // sibling|staff_child|custom
            $table->string('discount_type', 20); // percentage|fixed_amount|full_waiver
            $table->decimal('discount_value', 12, 2)->default(0);
            $table->json('applicable_heads')->nullable(); // null = all fees
            $table->text('reason')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->uuid('linked_staff_id')->nullable(); // staff-child link
            $table->string('linked_staff_type', 20)->nullable(); // teacher|employee
            $table->integer('sibling_position')->nullable();
            $table->integer('grace_days')->nullable(); // staff-child grace after leaving job
            $table->string('status', 20)->default('active'); // active|expired|revoked
            $table->uuid('approved_by')->nullable();
            $table->string('document_path', 255)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['student_id', 'status']);
        });

        // Waiver applications and approvals
        Schema::create('fee_waivers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->string('waiver_type', 20); // full|partial|late_fine|temporary
            $table->decimal('waiver_amount', 12, 2)->nullable();
            $table->decimal('waiver_percentage', 5, 2)->nullable();
            $table->json('waiver_months')->nullable(); // for temporary waiver
            $table->json('applicable_heads')->nullable();
            $table->text('reason');
            $table->string('document_path', 255)->nullable();
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->uuid('requested_by')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->uuid('applied_bill_id')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        // ৫. Monthly bills
        Schema::create('student_fee_bills', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('bill_number', 30);
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('academic_year_id')->constrained()->cascadeOnDelete();
            $table->integer('bill_month');
            $table->integer('bill_year');
            $table->foreignUuid('school_class_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('school_section_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('fine_amount', 12, 2)->default(0);
            $table->decimal('carry_forward_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('due_amount', 12, 2)->default(0);
            $table->date('due_date');
            $table->string('status', 20)->default('issued'); // draft|issued|partially_paid|paid|cancelled
            $table->boolean('is_locked')->default(false);
            $table->uuid('locked_by')->nullable();
            $table->timestampTz('locked_at')->nullable();
            $table->boolean('is_prorated')->default(false);
            $table->text('proration_note')->nullable();
            $table->uuid('generated_by')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['student_id', 'academic_year_id', 'bill_year', 'bill_month']);
            $table->unique(['tenant_id', 'bill_number']);
            $table->index(['tenant_id', 'bill_year', 'bill_month']);
            $table->index(['tenant_id', 'status']);
            $table->index(['student_id', 'status']);
        });

        // Bill line items
        Schema::create('bill_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bill_id')->constrained('student_fee_bills')->cascadeOnDelete();
            $table->foreignUuid('fee_head_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description', 200);
            $table->string('item_type', 20)->default('fee'); // fee|fine|carry_forward|adjustment
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('fine_amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->boolean('is_prorated')->default(false);
            $table->text('proration_note')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('bill_id');
            $table->index('fee_head_id');
        });

        // ৬. Payments
        Schema::create('fee_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('receipt_number', 30);
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('payment_method', 20); // cash|bkash|nagad|card|bank_transfer|cheque
            $table->string('payment_channel', 20)->default('counter'); // counter|online|bank
            $table->string('transaction_id', 100)->nullable();
            $table->string('gateway_reference', 100)->nullable();
            $table->string('status', 20)->default('pending'); // pending|confirmed|failed|cancelled
            $table->uuid('bank_verified_by')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->uuid('received_by')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->decimal('change_given', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('duplicate_reason')->nullable();
            $table->timestampTz('duplicate_issued_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'receipt_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['student_id', 'status']);
            $table->index('paid_at');
        });

        // Payment allocation to bills / bill items
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('payment_id')->constrained('fee_payments')->cascadeOnDelete();
            $table->foreignUuid('bill_id')->constrained('student_fee_bills')->cascadeOnDelete();
            $table->foreignUuid('bill_item_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('payment_id');
            $table->index('bill_id');
        });

        // ৭. Late fine settings (one per tenant)
        Schema::create('late_fine_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('calc_type', 20)->default('fixed_daily'); // fixed_daily|percentage_daily|slab_based
            $table->decimal('daily_rate', 10, 2)->default(0);
            $table->decimal('daily_percentage', 5, 2)->default(0);
            $table->json('slabs')->nullable(); // [{from_day, to_day, amount}]
            $table->string('applies_to', 20)->default('tuition_only'); // tuition_only|all_fees
            $table->integer('grace_period_days')->default(3);
            $table->boolean('count_weekends')->default(false);
            $table->boolean('count_holidays')->default(true);
            $table->string('cap_type', 20)->default('none'); // none|fixed|percentage
            $table->decimal('cap_value', 10, 2)->default(0);
            $table->boolean('notify_on_cap')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('tenant_id');
        });

        // Fine waivers (full / partial / date-range, incl. bulk)
        Schema::create('fine_waivers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bill_id')->nullable()->constrained('student_fee_bills')->nullOnDelete();
            $table->string('waive_type', 20); // full|partial|date_range
            $table->decimal('amount', 12, 2)->nullable();
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->text('reason');
            $table->uuid('approved_by')->nullable();
            $table->boolean('is_bulk')->default(false);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'bill_id']);
        });

        // ৮. Refunds
        Schema::create('fee_refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('refund_number', 30);
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->string('refund_type', 20); // tc|overpayment|security_deposit
            $table->decimal('gross_amount', 12, 2)->default(0);
            $table->json('deductions')->nullable(); // [{reason, amount}]
            $table->decimal('net_amount', 12, 2)->default(0);
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('requested'); // requested|approved|rejected|paid|cancelled
            $table->uuid('requested_by')->nullable();
            $table->uuid('calculated_by')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejected_reason')->nullable();
            $table->string('payment_method', 20)->nullable(); // cash|bank_transfer|bkash|nagad
            $table->string('payment_reference', 100)->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->uuid('paid_by')->nullable();
            $table->string('receipt_number', 30)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'refund_number']);
            $table->index(['tenant_id', 'status']);
            $table->index('student_id');
        });

        // ৯. Fee blocks (result / admit card / report card)
        Schema::create('fee_blocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->string('block_type', 20); // result|admit_card|report_card
            $table->text('reason')->nullable();
            $table->decimal('due_amount', 12, 2)->default(0);
            $table->integer('overdue_months')->default(0);
            $table->string('status', 20)->default('active'); // active|overridden|removed
            $table->uuid('override_by')->nullable();
            $table->text('override_reason')->nullable();
            $table->timestampTz('override_expires_at')->nullable();
            $table->string('override_scope', 20)->nullable(); // single|all
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->unique(['student_id', 'block_type']);
        });

        // Fee module settings (one per tenant)
        Schema::create('fee_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->integer('generation_day')->default(1);
            $table->integer('due_day')->default(10);
            $table->string('proration_basis', 20)->default('calendar_days'); // calendar_days|working_days
            $table->boolean('exclude_holidays_in_proration')->default(true);
            $table->boolean('allow_partial_payment')->default(true);
            $table->decimal('min_payment_amount', 10, 2)->default(0);
            $table->string('allocation_method', 20)->default('fifo'); // fifo|lifo|manual
            $table->boolean('partial_payment_unblocks')->default(false);
            $table->integer('result_block_months')->default(2);
            $table->decimal('result_block_min_due', 10, 2)->default(0);
            $table->json('admit_card_block_heads')->nullable(); // fee_head_ids
            $table->integer('report_card_block_months')->default(1);
            $table->boolean('carry_forward_enabled')->default(true);
            $table->boolean('late_fine_enabled')->default(true);
            $table->string('bkash_fee_borne_by', 20)->default('school'); // school|parent
            $table->decimal('max_total_discount_percentage', 5, 2)->default(100);
            $table->decimal('online_application_fee', 10, 2)->default(0);
            $table->decimal('admission_test_fee', 10, 2)->default(0);
            $table->decimal('session_charge', 10, 2)->default(0);
            $table->decimal('readmission_fee', 10, 2)->default(0);
            $table->json('sibling_discounts')->nullable(); // [{position, percentage}]
            $table->json('staff_child_discounts')->nullable(); // [{staff_type, percentage}]
            $table->integer('staff_child_grace_days')->default(0);
            $table->decimal('max_monthly_waiver_amount', 12, 2)->nullable();
            $table->decimal('max_student_waiver_amount', 12, 2)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('tenant_id');
        });

        // Per-student fee profile (residential / meal / transport applicability)
        Schema::create('student_fee_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->string('residential_status', 20)->default('day'); // day|residential
            $table->string('room_type', 50)->nullable();
            $table->string('meal_plan', 50)->default('no_meal'); // full_board|half_board|lunch_only|no_meal
            $table->date('meal_effective_date')->nullable();
            $table->boolean('transport_opt_in')->default(false);
            $table->string('transport_route', 100)->nullable();
            $table->string('transport_stop', 100)->nullable();
            $table->string('transport_plan', 20)->nullable(); // one_way|two_way
            $table->foreignUuid('transport_fee_head_id')->nullable()->constrained('fee_heads')->nullOnDelete();
            $table->decimal('transport_fee_override', 12, 2)->nullable();
            $table->date('transport_effective_date')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('student_id');
        });

        // Bill / payment notification log (SMS, push, email, WhatsApp channels)
        Schema::create('fee_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bill_id')->nullable()->constrained('student_fee_bills')->cascadeOnDelete();
            $table->uuid('payment_id')->nullable();
            $table->string('notification_type', 30); // bill_generated|reminder_7d|reminder_3d|reminder_due_date|reminder_overdue_weekly|payment_receipt|fine_cap|block|admit_card_block
            $table->string('channel', 20)->default('sms'); // sms|app_push|email|whatsapp
            $table->text('content')->nullable();
            $table->string('status', 20)->default('queued'); // queued|sent|failed
            $table->timestampTz('sent_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'notification_type']);
            $table->index('bill_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_notifications');
        Schema::dropIfExists('student_fee_profiles');
        Schema::dropIfExists('fee_settings');
        Schema::dropIfExists('fee_blocks');
        Schema::dropIfExists('fee_refunds');
        Schema::dropIfExists('fine_waivers');
        Schema::dropIfExists('late_fine_settings');
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('fee_payments');
        Schema::dropIfExists('bill_items');
        Schema::dropIfExists('student_fee_bills');
        Schema::dropIfExists('fee_waivers');
        Schema::dropIfExists('student_discounts');
        Schema::dropIfExists('student_scholarships');
        Schema::dropIfExists('scholarships');
        Schema::dropIfExists('fee_structure_items');
        Schema::dropIfExists('fee_heads');
        Schema::dropIfExists('fee_structures');
    }
};
