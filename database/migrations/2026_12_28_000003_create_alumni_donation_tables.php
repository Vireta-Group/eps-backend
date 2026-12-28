<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 19 Phase 3 - Alumni Donation Management:
     * Campaigns, story updates, social shares, milestones, donations (one-time,
     * recurring, in-kind, anonymous, corporate), receipts, duplicate receipt
     * requests, tax certificates, restrictive fund usages, transparency reports
     * and donation audit trail.
     */
    public function up(): void
    {
        // ===== Donation Campaigns =====
        Schema::create('alumni_donation_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('slug', 220);
            $table->string('campaign_type', 50);
            $table->longText('description')->nullable();
            $table->text('story')->nullable();
            $table->decimal('target_amount', 14, 2)->default(0);
            $table->decimal('raised_amount', 14, 2)->default(0);
            $table->decimal('collected_amount', 14, 2)->default(0);
            $table->unsignedInteger('donor_count')->default(0);
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('cover_image_url', 2048)->nullable();
            $table->string('media_url', 2048)->nullable();
            $table->string('media_type', 20)->nullable();
            $table->text('fund_usage_plan')->nullable();
            $table->text('custom_share_message')->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_recurring')->default(false);
            $table->string('recurring_frequency', 20)->nullable();
            $table->string('recurring_type', 40)->nullable();
            $table->foreignUuid('accounting_fund_id')->nullable()->constrained('accounting_restricted_funds')->nullOnDelete();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('paused_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'slug'], 'alumni_don_camp_slug_uq');
            $table->index(['tenant_id', 'status'], 'alumni_don_camp_status_idx');
            $table->index(['tenant_id', 'campaign_type'], 'alumni_don_camp_type_idx');
            $table->index(['tenant_id', 'is_featured'], 'alumni_don_camp_feat_idx');
            $table->index(['tenant_id', 'is_recurring'], 'alumni_don_camp_rec_idx');
        });

        // ===== Campaign Story / Progress Updates =====
        Schema::create('alumni_donation_campaign_updates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('alumni_donation_campaigns')->cascadeOnDelete();
            $table->string('title', 200);
            $table->longText('content')->nullable();
            $table->string('update_type', 30)->default('story');
            $table->string('image_url', 2048)->nullable();
            $table->string('video_url', 2048)->nullable();
            $table->decimal('progress_amount', 14, 2)->nullable();
            $table->unsignedSmallInteger('progress_percent')->nullable();
            $table->boolean('is_published')->default(true);
            $table->timestampTz('published_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'campaign_id', 'update_type'], 'alumni_don_upd_type_idx');
            $table->index(['tenant_id', 'campaign_id', 'is_published'], 'alumni_don_upd_pub_idx');
        });

        // ===== Campaign Milestones (25/50/75/100%) =====
        Schema::create('alumni_donation_campaign_milestones', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('alumni_donation_campaigns')->cascadeOnDelete();
            $table->unsignedSmallInteger('milestone_percent');
            $table->string('milestone_title', 200);
            $table->text('message')->nullable();
            $table->foreignUuid('update_id')->nullable()->constrained('alumni_donation_campaign_updates')->nullOnDelete();
            $table->timestampTz('notified_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['campaign_id', 'milestone_percent'], 'alumni_don_ms_pct_uq');
            $table->index(['tenant_id', 'campaign_id'], 'alumni_don_ms_camp_idx');
        });

        // ===== Social Share Tracking =====
        Schema::create('alumni_donation_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('alumni_donation_campaigns')->cascadeOnDelete();
            $table->string('platform', 20);
            $table->text('share_message')->nullable();
            $table->string('campaign_url', 2048)->nullable();
            $table->foreignUuid('shared_by_alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('shared_by_account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->uuid('shared_by_user_id')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'campaign_id', 'platform'], 'alumni_don_share_plat_idx');
        });

        // ===== Donations (one-time / recurring / in-kind) =====
        Schema::create('alumni_donations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('alumni_donation_campaigns')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('donation_number', 40);
            $table->string('donor_name', 200);
            $table->string('donor_email', 150)->nullable();
            $table->string('donor_mobile', 50)->nullable();
            $table->string('organization', 200)->nullable();
            $table->unsignedSmallInteger('batch_year')->nullable();
            $table->text('message')->nullable();
            $table->boolean('is_anonymous')->default(false);
            $table->boolean('is_corporate')->default(false);
            $table->string('company_name', 200)->nullable();
            $table->string('company_registration_number', 100)->nullable();
            $table->string('authorized_person_name', 150)->nullable();
            $table->string('authorized_person_designation', 100)->nullable();
            $table->string('authorized_person_email', 150)->nullable();
            $table->string('authorized_person_mobile', 50)->nullable();
            $table->string('agreement_reference', 120)->nullable();
            $table->string('agreement_document_url', 2048)->nullable();
            $table->string('donation_type', 30)->default('one_time');
            $table->string('recurring_frequency', 20)->nullable();
            $table->uuid('recurring_id')->nullable();
            $table->string('in_kind_category', 30)->nullable();
            $table->text('in_kind_description')->nullable();
            $table->decimal('estimated_value', 14, 2)->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->string('payment_method', 30);
            $table->string('transaction_id', 120)->nullable();
            $table->string('payment_status', 20)->default('pending');
            $table->string('status', 20)->default('pending');
            $table->timestampTz('paid_at')->nullable();
            $table->boolean('tax_exemption_applicable')->default(false);
            $table->string('tax_number', 80)->nullable();
            $table->string('donor_tin', 50)->nullable();
            $table->string('accounting_sync_status', 20)->default('pending');
            $table->text('accounting_sync_error')->nullable();
            $table->foreignUuid('accounting_income_entry_id')->nullable()->constrained('accounting_income_entries')->nullOnDelete();
            $table->foreignUuid('accounting_fund_id')->nullable()->constrained('accounting_restricted_funds')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'donation_number'], 'alumni_don_num_uq');
            $table->index(['tenant_id', 'campaign_id', 'status'], 'alumni_don_camp_st_idx');
            $table->index(['tenant_id', 'alumni_id', 'status'], 'alumni_don_alumni_status_idx');
            $table->index(['tenant_id', 'payment_status'], 'alumni_don_pay_status_idx');
            $table->index(['tenant_id', 'payment_method'], 'alumni_don_pay_method_idx');
            $table->index(['tenant_id', 'donation_type'], 'alumni_don_type_idx');
            $table->index(['tenant_id', 'paid_at'], 'alumni_don_paid_idx');
        });

        // ===== Recurring Donations =====
        Schema::create('alumni_donation_recurring_donations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('alumni_donation_campaigns')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->foreignUuid('initial_donation_id')->nullable()->constrained('alumni_donations')->nullOnDelete();
            $table->foreignUuid('last_donation_id')->nullable()->constrained('alumni_donations')->nullOnDelete();
            $table->string('donor_name', 200);
            $table->string('donor_email', 150)->nullable();
            $table->string('donor_mobile', 50)->nullable();
            $table->decimal('amount', 14, 2);
            $table->string('frequency', 20);
            $table->date('start_date');
            $table->date('next_due_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('status', 20)->default('active');
            $table->string('payment_method', 30)->nullable();
            $table->decimal('total_collected', 14, 2)->default(0);
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status'], 'alumni_don_rec_status_idx');
            $table->index(['tenant_id', 'campaign_id', 'status'], 'alumni_don_rec_camp_idx');
            $table->index(['tenant_id', 'alumni_id', 'status'], 'alumni_don_rec_alumni_idx');
            $table->index(['tenant_id', 'next_due_date'], 'alumni_don_rec_due_idx');
        });

        // ===== Donation Receipts =====
        Schema::create('alumni_donation_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('donation_id')->constrained('alumni_donations')->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('alumni_donation_campaigns')->nullOnDelete();
            $table->string('receipt_number', 60);
            $table->string('verify_code', 80);
            $table->string('donor_display_name', 200);
            $table->string('donor_email', 150)->nullable();
            $table->string('donor_mobile', 50)->nullable();
            $table->boolean('is_anonymous')->default(false);
            $table->string('campaign_title', 200)->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->string('donation_type', 30)->nullable();
            $table->string('payment_method', 30)->nullable();
            $table->string('transaction_id', 120)->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->string('school_name', 200)->nullable();
            $table->text('school_address')->nullable();
            $table->string('authorized_signature', 200)->nullable();
            $table->text('tax_information')->nullable();
            $table->text('thank_you_message')->nullable();
            $table->string('verification_url', 2048)->nullable();
            $table->text('qr_payload')->nullable();
            $table->boolean('is_duplicate')->default(false);
            $table->uuid('original_receipt_id')->nullable();
            $table->timestampTz('email_sent_at')->nullable();
            $table->timestampTz('sms_sent_at')->nullable();
            $table->timestampTz('app_notified_at')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'receipt_number'], 'alumni_don_rcpt_num_uq');
            $table->unique('verify_code', 'alumni_don_rcpt_verify_uq');
            $table->index(['tenant_id', 'donation_id'], 'alumni_don_rcpt_don_idx');
            $table->index(['tenant_id', 'campaign_id'], 'alumni_don_rcpt_camp_idx');
        });

        // ===== Duplicate Receipt Requests =====
        Schema::create('alumni_donation_duplicate_receipt_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('donation_id')->constrained('alumni_donations')->cascadeOnDelete();
            $table->foreignUuid('receipt_id')->constrained('alumni_donation_receipts')->cascadeOnDelete();
            $table->string('requester_name', 200);
            $table->string('requester_email', 150)->nullable();
            $table->string('requester_mobile', 50)->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('pending');
            $table->uuid('processed_by')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->uuid('new_receipt_id')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status'], 'alumni_don_dup_status_idx');
            $table->index(['tenant_id', 'donation_id'], 'alumni_don_dup_don_idx');
        });

        // ===== Tax Certificates (single & annual) =====
        Schema::create('alumni_donation_tax_certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('donation_id')->nullable()->constrained('alumni_donations')->nullOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->string('certificate_number', 80);
            $table->string('certificate_type', 20)->default('single');
            $table->unsignedSmallInteger('certificate_year');
            $table->string('donor_name', 200);
            $table->string('donor_email', 150)->nullable();
            $table->string('donor_mobile', 50)->nullable();
            $table->string('donor_tin', 50)->nullable();
            $table->string('tax_number', 80)->nullable();
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->unsignedInteger('donation_count')->default(1);
            $table->string('verify_code', 80);
            $table->string('verification_url', 2048)->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->uuid('issued_by')->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'certificate_number'], 'alumni_don_tax_num_uq');
            $table->unique('verify_code', 'alumni_don_tax_verify_uq');
            $table->index(['tenant_id', 'donation_id'], 'alumni_don_tax_don_idx');
            $table->index(['tenant_id', 'certificate_year'], 'alumni_don_tax_year_idx');
            $table->index(['tenant_id', 'donor_email'], 'alumni_don_tax_email_idx');
        });

        // ===== Campaign Fund Usages (connected to Accounting restricted funds) =====
        Schema::create('alumni_donation_fund_usages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('alumni_donation_campaigns')->cascadeOnDelete();
            $table->foreignUuid('fund_id')->nullable()->constrained('accounting_restricted_funds')->nullOnDelete();
            $table->foreignUuid('accounting_usage_id')->nullable()->constrained('accounting_restricted_fund_usages')->nullOnDelete();
            $table->string('expense_category', 100);
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->decimal('amount', 14, 2);
            $table->date('usage_date');
            $table->string('payee', 200)->nullable();
            $table->string('payment_method', 30)->nullable();
            $table->text('beneficiary_info')->nullable();
            $table->boolean('is_beneficiary_anonymized')->default(true);
            $table->string('photo_evidence_url', 2048)->nullable();
            $table->string('before_image_url', 2048)->nullable();
            $table->string('after_image_url', 2048)->nullable();
            $table->uuid('voucher_id')->nullable();
            $table->uuid('recorded_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'campaign_id'], 'alumni_don_use_camp_idx');
            $table->index(['tenant_id', 'usage_date'], 'alumni_don_use_date_idx');
        });

        // ===== Fund Usage / Transparency Reports =====
        Schema::create('alumni_donation_fund_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('alumni_donation_campaigns')->cascadeOnDelete();
            $table->string('report_type', 20);
            $table->string('title', 200);
            $table->string('period_label', 100)->nullable();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->decimal('total_collected', 14, 2)->default(0);
            $table->decimal('total_expense', 14, 2)->default(0);
            $table->decimal('remaining_balance', 14, 2)->default(0);
            $table->json('expense_breakdown')->nullable();
            $table->text('beneficiary_info')->nullable();
            $table->json('photo_evidence')->nullable();
            $table->string('before_image_url', 2048)->nullable();
            $table->string('after_image_url', 2048)->nullable();
            $table->text('future_plan')->nullable();
            $table->json('accounting_snapshot')->nullable();
            $table->boolean('is_published')->default(false);
            $table->timestampTz('published_at')->nullable();
            $table->uuid('generated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'campaign_id', 'report_type'], 'alumni_don_rep_type_idx');
            $table->index(['tenant_id', 'is_published'], 'alumni_don_rep_pub_idx');
        });

        // ===== Donation Audit Trail =====
        Schema::create('alumni_donation_audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->nullable()->constrained('alumni_donation_campaigns')->nullOnDelete();
            $table->foreignUuid('donation_id')->nullable()->constrained('alumni_donations')->nullOnDelete();
            $table->uuid('actor_id')->nullable();
            $table->string('actor_type', 30)->nullable();
            $table->string('action', 80);
            $table->string('entity_type', 60)->nullable();
            $table->uuid('entity_id')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'action'], 'alumni_don_aud_action_idx');
            $table->index(['tenant_id', 'donation_id'], 'alumni_don_aud_don_idx');
            $table->index(['tenant_id', 'campaign_id'], 'alumni_don_aud_camp_idx');
            $table->index(['tenant_id', 'created_at'], 'alumni_don_aud_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alumni_donation_audit_logs');
        Schema::dropIfExists('alumni_donation_fund_reports');
        Schema::dropIfExists('alumni_donation_fund_usages');
        Schema::dropIfExists('alumni_donation_tax_certificates');
        Schema::dropIfExists('alumni_donation_duplicate_receipt_requests');
        Schema::dropIfExists('alumni_donation_receipts');
        Schema::dropIfExists('alumni_donation_recurring_donations');
        Schema::dropIfExists('alumni_donations');
        Schema::dropIfExists('alumni_donation_shares');
        Schema::dropIfExists('alumni_donation_campaign_milestones');
        Schema::dropIfExists('alumni_donation_campaign_updates');
        Schema::dropIfExists('alumni_donation_campaigns');
    }
};
