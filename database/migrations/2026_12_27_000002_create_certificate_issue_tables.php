<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ===== Unique Certificate Number =====
        Schema::create('certificate_number_formats', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_type_id')->nullable()->constrained('certificate_types')->nullOnDelete();
            $table->string('name', 120);
            $table->string('format_type', 30)->default('prefix_year_sequence');
            $table->string('prefix', 40)->nullable();
            $table->string('separator', 5)->default('-');
            $table->boolean('include_year')->default(true);
            $table->boolean('include_type_code')->default(false);
            $table->string('custom_pattern', 180)->nullable();
            $table->string('sequence_scope', 30)->default('yearly');
            $table->unsignedSmallInteger('padding')->default(4);
            $table->text('description')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'name']);
            $table->index(['tenant_id', 'is_default']);
            $table->index(['tenant_id', 'certificate_type_id']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('certificate_number_sequences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('format_id')->nullable()->constrained('certificate_number_formats')->nullOnDelete();
            $table->foreignUuid('certificate_type_id')->nullable()->constrained('certificate_types')->nullOnDelete();
            $table->string('scope_key', 120);
            $table->unsignedSmallInteger('year')->nullable();
            $table->unsignedBigInteger('last_number')->default(0);
            $table->string('last_used_number', 120)->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->unsignedInteger('reset_count')->default(0);
            $table->timestampTz('last_reset_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'format_id', 'scope_key']);
            $table->index(['tenant_id', 'certificate_type_id']);
            $table->index(['tenant_id', 'year']);
        });

        Schema::create('certificate_number_reset_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('format_id')->nullable()->constrained('certificate_number_formats')->nullOnDelete();
            $table->foreignUuid('certificate_type_id')->nullable()->constrained('certificate_types')->nullOnDelete();
            $table->string('scope_key', 120);
            $table->string('reset_type', 20)->default('annual');
            $table->unsignedSmallInteger('previous_year')->nullable();
            $table->unsignedBigInteger('previous_last_number')->default(0);
            $table->unsignedBigInteger('new_start_number')->default(1);
            $table->string('reason', 255)->nullable();
            $table->uuid('reset_by')->nullable();
            $table->timestampTz('reset_at');
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'format_id', 'reset_at']);
            $table->index(['tenant_id', 'certificate_type_id']);
        });

        Schema::create('certificate_reserved_ranges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('format_id')->nullable()->constrained('certificate_number_formats')->nullOnDelete();
            $table->foreignUuid('certificate_type_id')->nullable()->constrained('certificate_types')->nullOnDelete();
            $table->string('prefix', 80)->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->unsignedBigInteger('range_start');
            $table->unsignedBigInteger('range_end');
            $table->string('reason', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->uuid('reserved_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_active']);
            $table->index(['tenant_id', 'format_id']);
            $table->index(['tenant_id', 'certificate_type_id']);
        });

        // ===== Certificate Requests =====
        Schema::create('certificate_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('request_number', 60);
            $table->foreignUuid('certificate_type_id')->constrained('certificate_types')->cascadeOnDelete();
            $table->foreignUuid('requester_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('requester_type', 20)->default('student');
            $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->string('student_name', 150)->nullable();
            $table->string('student_code', 60)->nullable();
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 80)->nullable();
            $table->string('roll_number', 30)->nullable();
            $table->text('purpose');
            $table->boolean('is_urgent')->default(false);
            $table->text('additional_info')->nullable();
            $table->json('field_values')->nullable();
            $table->date('estimated_delivery_date')->nullable();
            $table->string('estimated_delivery_note', 120)->nullable();
            $table->boolean('fee_required')->default(false);
            $table->decimal('fee_amount', 12, 2)->default(0);
            $table->string('payment_status', 20)->default('not_required');
            $table->timestampTz('paid_at')->nullable();
            $table->string('status', 30)->default('submitted');
            $table->text('review_notes')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->uuid('processed_by')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampTz('ready_at')->nullable();
            $table->uuid('delivered_by')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->string('delivery_method', 30)->nullable();
            $table->text('delivery_notes')->nullable();
            $table->uuid('certificate_issuance_id')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'request_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'requester_user_id']);
            $table->index(['tenant_id', 'student_id']);
            $table->index(['tenant_id', 'certificate_type_id']);
            $table->index(['tenant_id', 'payment_status']);
        });

        // ===== Bulk Issue Batches =====
        Schema::create('certificate_issue_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('batch_number', 60);
            $table->foreignUuid('certificate_type_id')->constrained('certificate_types')->cascadeOnDelete();
            $table->foreignUuid('template_id')->nullable()->constrained('certificate_templates')->nullOnDelete();
            $table->unsignedInteger('template_version')->nullable();
            $table->string('title', 180)->nullable();
            $table->string('source_type', 30)->default('manual_select');
            $table->json('source_reference')->nullable();
            $table->json('common_fields')->nullable();
            $table->string('language', 5)->default('bn');
            $table->string('date_format', 10)->default('bn');
            $table->date('issue_date')->nullable();
            $table->boolean('approval_required')->default(false);
            $table->string('status', 30)->default('confirmed');
            $table->unsignedInteger('total_items')->default(0);
            $table->unsignedInteger('processed_items')->default(0);
            $table->unsignedInteger('issued_items')->default(0);
            $table->unsignedInteger('pending_approval_items')->default(0);
            $table->unsignedInteger('scheduled_items')->default(0);
            $table->unsignedInteger('failed_items')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->uuid('completed_by')->nullable();
            $table->timestampTz('notification_sent_at')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->uuid('confirmed_by')->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'batch_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'certificate_type_id']);
            $table->index(['tenant_id', 'source_type']);
        });

        // ===== Certificate Issuances =====
        Schema::create('certificate_issuances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_type_id')->constrained('certificate_types')->cascadeOnDelete();
            $table->foreignUuid('template_id')->nullable()->constrained('certificate_templates')->nullOnDelete();
            $table->unsignedInteger('template_version')->nullable();
            $table->json('template_snapshot')->nullable();
            $table->string('certificate_number', 120)->nullable();
            $table->string('status', 30)->default('pending_approval');
            $table->string('source', 20)->default('individual');
            $table->foreignUuid('batch_id')->nullable()->constrained('certificate_issue_batches')->nullOnDelete();
            $table->foreignUuid('request_id')->nullable()->constrained('certificate_requests')->nullOnDelete();
            $table->string('recipient_type', 20)->default('student');
            $table->uuid('recipient_id')->nullable();
            $table->string('recipient_code', 60)->nullable();
            $table->string('recipient_name', 150);
            $table->string('recipient_name_en', 150)->nullable();
            $table->string('recipient_name_bn', 150)->nullable();
            $table->string('recipient_class', 100)->nullable();
            $table->string('recipient_section', 80)->nullable();
            $table->string('recipient_roll', 30)->nullable();
            $table->string('recipient_designation', 120)->nullable();
            $table->string('recipient_department', 120)->nullable();
            $table->string('recipient_mobile', 30)->nullable();
            $table->string('recipient_email', 150)->nullable();
            $table->string('recipient_photo', 2048)->nullable();
            $table->json('recipient_snapshot')->nullable();
            $table->json('field_values')->nullable();
            $table->json('resolution_data')->nullable();
            $table->string('language', 5)->default('bn');
            $table->string('date_format', 10)->default('bn');
            $table->date('issue_date')->nullable();
            $table->string('issue_date_text', 120)->nullable();
            $table->boolean('is_backdated')->default(false);
            $table->string('backdate_reason', 255)->nullable();
            $table->uuid('backdated_by')->nullable();
            $table->json('authority_snapshot')->nullable();
            $table->string('verify_url', 2048)->nullable();
            $table->string('tamper_hash', 64)->nullable();
            $table->longText('rendered_html')->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->uuid('issued_by')->nullable();
            $table->string('issued_by_name', 150)->nullable();
            $table->text('rejection_reason')->nullable();
            $table->uuid('rejected_by')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'certificate_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'certificate_type_id']);
            $table->index(['tenant_id', 'recipient_type', 'recipient_id']);
            $table->index(['tenant_id', 'issue_date']);
            $table->index(['tenant_id', 'batch_id']);
            $table->index(['tenant_id', 'request_id']);
            $table->index(['tenant_id', 'source']);
        });

        Schema::create('certificate_issue_batch_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('batch_id')->constrained('certificate_issue_batches')->cascadeOnDelete();
            $table->unsignedInteger('row_number')->default(0);
            $table->string('source_type', 20)->nullable();
            $table->uuid('source_id')->nullable();
            $table->string('recipient_type', 20)->default('student');
            $table->uuid('recipient_id')->nullable();
            $table->string('recipient_code', 60)->nullable();
            $table->string('recipient_name', 150)->nullable();
            $table->string('recipient_email', 150)->nullable();
            $table->string('recipient_mobile', 30)->nullable();
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 80)->nullable();
            $table->string('roll_number', 30)->nullable();
            $table->json('field_values')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('error_message')->nullable();
            $table->unsignedInteger('retry_count')->default(0);
            $table->uuid('certificate_issuance_id')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'batch_id', 'status']);
            $table->index(['batch_id', 'row_number']);
        });

        Schema::create('certificate_issue_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_issuance_id')->constrained('certificate_issuances')->cascadeOnDelete();
            $table->unsignedSmallInteger('step_order')->default(1);
            $table->json('approver_roles')->nullable();
            $table->string('approver_role', 80)->nullable();
            $table->string('status', 20)->default('pending');
            $table->uuid('decided_by')->nullable();
            $table->string('decided_by_name', 150)->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('notified_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'certificate_issuance_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('certificate_issuance_signatures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_issuance_id')->constrained('certificate_issuances')->cascadeOnDelete();
            $table->string('signer_type', 20)->default('internal');
            $table->string('signer_name', 150);
            $table->string('designation', 150)->nullable();
            $table->string('organization', 150)->nullable();
            $table->string('signature_image_url', 2048)->nullable();
            $table->foreignUuid('certificate_signature_id')->nullable()->constrained('certificate_signatures')->nullOnDelete();
            $table->uuid('user_id')->nullable();
            $table->unsignedSmallInteger('sequence')->default(0);
            $table->boolean('is_primary')->default(false);
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'certificate_issuance_id']);
            $table->index(['tenant_id', 'sequence']);
        });

        Schema::create('certificate_distributions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_issuance_id')->nullable()->constrained('certificate_issuances')->nullOnDelete();
            $table->foreignUuid('batch_id')->nullable()->constrained('certificate_issue_batches')->nullOnDelete();
            $table->string('distribution_type', 30);
            $table->string('recipient_type', 20)->nullable();
            $table->uuid('recipient_id')->nullable();
            $table->string('recipient_name', 150)->nullable();
            $table->string('recipient_email', 150)->nullable();
            $table->string('recipient_phone', 30)->nullable();
            $table->uuid('recipient_user_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('total_count')->default(0);
            $table->unsignedInteger('delivered_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->json('payload')->nullable();
            $table->text('error_message')->nullable();
            $table->uuid('distributed_by')->nullable();
            $table->timestampTz('distributed_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'batch_id']);
            $table->index(['tenant_id', 'certificate_issuance_id']);
            $table->index(['tenant_id', 'distribution_type']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('certificate_request_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('request_id')->constrained('certificate_requests')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('payment_method', 20);
            $table->string('transaction_id', 100)->nullable();
            $table->string('gateway_reference', 100)->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestampTz('paid_at')->nullable();
            $table->uuid('verified_by')->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'request_id', 'status']);
            $table->index(['tenant_id', 'transaction_id']);
        });

        Schema::create('certificate_serial_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('certificate_number', 120);
            $table->foreignUuid('format_id')->nullable()->constrained('certificate_number_formats')->nullOnDelete();
            $table->foreignUuid('certificate_type_id')->nullable()->constrained('certificate_types')->nullOnDelete();
            $table->foreignUuid('certificate_issuance_id')->nullable()->constrained('certificate_issuances')->nullOnDelete();
            $table->unsignedBigInteger('sequence_number')->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->string('scope_key', 120)->nullable();
            $table->string('prefix', 80)->nullable();
            $table->string('status', 20)->default('used');
            $table->timestampTz('issued_at')->nullable();
            $table->uuid('issued_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'certificate_number']);
            $table->index(['tenant_id', 'certificate_type_id']);
            $table->index(['tenant_id', 'format_id']);
            $table->index(['tenant_id', 'issued_at']);
        });

        // Cyclic FKs added after both sides exist
        Schema::table('certificate_requests', function (Blueprint $table) {
            $table->foreign('certificate_issuance_id')
                ->references('id')
                ->on('certificate_issuances')
                ->nullOnDelete();
        });

        Schema::table('certificate_issue_batch_items', function (Blueprint $table) {
            $table->foreign('certificate_issuance_id')
                ->references('id')
                ->on('certificate_issuances')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('certificate_issue_batch_items', function (Blueprint $table) {
            $table->dropForeign(['certificate_issuance_id']);
        });

        Schema::table('certificate_requests', function (Blueprint $table) {
            $table->dropForeign(['certificate_issuance_id']);
        });

        Schema::dropIfExists('certificate_serial_logs');
        Schema::dropIfExists('certificate_request_payments');
        Schema::dropIfExists('certificate_distributions');
        Schema::dropIfExists('certificate_issuance_signatures');
        Schema::dropIfExists('certificate_issue_approvals');
        Schema::dropIfExists('certificate_issue_batch_items');
        Schema::dropIfExists('certificate_issuances');
        Schema::dropIfExists('certificate_issue_batches');
        Schema::dropIfExists('certificate_requests');
        Schema::dropIfExists('certificate_reserved_ranges');
        Schema::dropIfExists('certificate_number_reset_logs');
        Schema::dropIfExists('certificate_number_sequences');
        Schema::dropIfExists('certificate_number_formats');
    }
};
