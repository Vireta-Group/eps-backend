<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 20 Phase 4 - Asset Disposal, Analytics, Reporting & Physical Asset Audit:
     * Disposal requests with sale/scrap/donation/exchange/transfer/theft types,
     * gain/loss calculation, threshold approval workflow, disposal committees,
     * pre-disposal checklist, accounting posting, physical audit campaigns,
     * scan verification, discrepancy reporting, adjustment process and certificates.
     */
    public function up(): void
    {
        // ===== Asset disposal records =====
        Schema::create('asset_disposals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->restrictOnDelete();
            $table->string('disposal_number', 40);
            $table->string('disposal_type', 30);
            $table->string('disposal_method', 40);
            $table->date('disposal_date');
            $table->string('reason', 40);
            $table->text('custom_reason')->nullable();
            $table->decimal('original_cost', 14, 2)->default(0);
            $table->decimal('accumulated_depreciation', 14, 2)->default(0);
            $table->decimal('current_book_value', 14, 2)->default(0);
            $table->decimal('estimated_value', 14, 2)->nullable();
            $table->decimal('disposal_value', 14, 2)->default(0);
            $table->decimal('scrap_value', 14, 2)->default(0);
            $table->decimal('gain_loss_amount', 14, 2)->default(0);
            $table->string('gain_loss_type', 20)->default('none');
            $table->string('buyer_name', 200)->nullable();
            $table->string('buyer_contact', 100)->nullable();
            $table->string('buyer_organization', 200)->nullable();
            $table->text('buyer_address')->nullable();
            $table->string('payment_method', 40)->nullable();
            $table->date('payment_date')->nullable();
            $table->string('donation_recipient_name', 200)->nullable();
            $table->string('donation_recipient_type', 40)->nullable();
            $table->string('donation_recipient_contact', 100)->nullable();
            $table->string('scrap_dealer_name', 200)->nullable();
            $table->string('scrap_dealer_contact', 100)->nullable();
            $table->string('police_report_reference', 120)->nullable();
            $table->string('insurance_claim_reference', 120)->nullable();
            $table->decimal('insurance_claim_amount', 14, 2)->nullable();
            $table->string('transfer_destination_type', 40)->nullable();
            $table->string('transfer_destination_name', 200)->nullable();
            $table->string('exchange_new_asset_description', 500)->nullable();
            $table->decimal('exchange_value', 14, 2)->nullable();
            $table->json('related_documents')->nullable();
            $table->json('supporting_evidence')->nullable();
            $table->foreignUuid('disposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('witness_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('witness_name', 200)->nullable();
            $table->string('witness_contact', 100)->nullable();
            $table->text('remarks')->nullable();
            $table->boolean('asset_returned')->default(false);
            $table->boolean('data_wiped')->default(false);
            $table->boolean('license_deactivated')->default(false);
            $table->boolean('insurance_cancelled')->default(false);
            $table->boolean('registration_cancelled')->default(false);
            $table->boolean('photo_documentation')->default(false);
            $table->boolean('valuation_done')->default(false);
            $table->boolean('approval_obtained')->default(false);
            $table->timestampTz('pre_disposal_completed_at')->nullable();
            $table->foreignUuid('checklist_completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 30)->default('draft');
            $table->string('approval_level', 30)->nullable();
            $table->foreignUuid('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('submitted_at')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->date('defer_review_date')->nullable();
            $table->text('alternative_action')->nullable();
            $table->timestampTz('disposed_at')->nullable();
            $table->boolean('auto_post')->default(true);
            $table->string('accounting_status', 20)->default('pending');
            $table->foreignUuid('accounting_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->timestampTz('posted_at')->nullable();
            $table->foreignUuid('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'disposal_number'], 'asset_disposals_tenant_number_unique');
            $table->index(['tenant_id', 'asset_id'], 'asset_disposals_tenant_asset_idx');
            $table->index(['tenant_id', 'status'], 'asset_disposals_tenant_status_idx');
            $table->index(['tenant_id', 'disposal_type'], 'asset_disposals_tenant_type_idx');
            $table->index(['tenant_id', 'disposal_date'], 'asset_disposals_tenant_date_idx');
        });

        // ===== Disposal approval history (approve/reject/defer/alternative) =====
        Schema::create('asset_disposal_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('disposal_id')->constrained('asset_disposals')->cascadeOnDelete();
            $table->string('approval_level', 30);
            $table->decimal('amount', 14, 2)->default(0);
            $table->string('decision', 20)->default('pending');
            $table->text('comments')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->date('review_date')->nullable();
            $table->text('alternative_action')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'disposal_id'], 'asset_disposal_approvals_disposal_idx');
            $table->index(['tenant_id', 'decision'], 'asset_disposal_approvals_decision_idx');
        });

        // ===== Disposal committees =====
        Schema::create('asset_disposal_committees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('disposal_id')->nullable()->constrained('asset_disposals')->nullOnDelete();
            $table->string('committee_number', 40);
            $table->string('name', 200);
            $table->text('purpose')->nullable();
            $table->timestampTz('meeting_scheduled_at')->nullable();
            $table->timestampTz('meeting_held_at')->nullable();
            $table->string('meeting_location', 255)->nullable();
            $table->text('meeting_agenda')->nullable();
            $table->text('minutes')->nullable();
            $table->timestampTz('minutes_recorded_at')->nullable();
            $table->foreignUuid('minutes_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('committee_report')->nullable();
            $table->timestampTz('report_generated_at')->nullable();
            $table->string('official_approval_number', 60)->nullable();
            $table->string('official_approval_document_path', 500)->nullable();
            $table->timestampTz('official_approval_generated_at')->nullable();
            $table->string('status', 30)->default('active');
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'committee_number'], 'asset_disposal_committees_number_unique');
            $table->index(['tenant_id', 'disposal_id'], 'asset_disposal_committees_disposal_idx');
            $table->index(['tenant_id', 'status'], 'asset_disposal_committees_status_idx');
        });

        Schema::create('asset_disposal_committee_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('committee_id')->constrained('asset_disposal_committees')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('member_name', 200);
            $table->string('designation', 150)->nullable();
            $table->string('role_in_committee', 40)->default('member');
            $table->string('contact', 100)->nullable();
            $table->string('email', 150)->nullable();
            $table->boolean('is_voting')->default(true);
            $table->string('attendance_status', 30)->default('invited');
            $table->text('remarks')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'committee_id'], 'asset_disposal_members_committee_idx');
            $table->index(['tenant_id', 'user_id'], 'asset_disposal_members_user_idx');
        });

        // ===== Physical asset audit campaigns =====
        Schema::create('asset_audit_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('audit_number', 40);
            $table->string('title', 200);
            $table->unsignedSmallInteger('audit_year');
            $table->date('start_date');
            $table->date('end_date');
            $table->json('scope_filters')->nullable();
            $table->text('instructions')->nullable();
            $table->string('status', 30)->default('planned');
            $table->timestampTz('asset_list_generated_at')->nullable();
            $table->unsignedInteger('expected_asset_count')->default(0);
            $table->unsignedInteger('verified_count')->default(0);
            $table->unsignedInteger('present_but_damaged_count')->default(0);
            $table->unsignedInteger('missing_count')->default(0);
            $table->unsignedInteger('extra_count')->default(0);
            $table->unsignedInteger('pending_count')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->foreignUuid('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('completed_at')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('certificate_number', 60)->nullable();
            $table->date('certificate_issued_date')->nullable();
            $table->timestampTz('certificate_generated_at')->nullable();
            $table->json('certificate_summary')->nullable();
            $table->string('certificate_file_path', 500)->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'audit_number'], 'asset_audit_campaigns_number_unique');
            $table->unique(['tenant_id', 'certificate_number'], 'asset_audit_campaigns_certificate_unique');
            $table->index(['tenant_id', 'audit_year'], 'asset_audit_campaigns_year_idx');
            $table->index(['tenant_id', 'status'], 'asset_audit_campaigns_status_idx');
            $table->index(['tenant_id', 'start_date'], 'asset_audit_campaigns_start_idx');
        });

        Schema::create('asset_audit_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('asset_audit_campaigns')->cascadeOnDelete();
            $table->foreignUuid('asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->string('asset_code', 100)->nullable();
            $table->string('asset_name', 255)->nullable();
            $table->foreignUuid('category_id')->nullable()->constrained('asset_categories')->nullOnDelete();
            $table->string('expected_location', 255)->nullable();
            $table->string('expected_custodian', 200)->nullable();
            $table->string('expected_condition', 50)->nullable();
            $table->boolean('is_extra')->default(false);
            $table->string('verification_status', 30)->default('pending');
            $table->string('verification_method', 30)->nullable();
            $table->string('scanned_code', 255)->nullable();
            $table->string('physical_location', 255)->nullable();
            $table->string('physical_condition', 100)->nullable();
            $table->timestampTz('physical_visit_at')->nullable();
            $table->foreignUuid('physical_visit_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('verified_at')->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('discrepancy_flag')->default(false);
            $table->string('adjustment_status', 20)->default('none');
            $table->text('remarks')->nullable();
            $table->json('photos')->nullable();
            $table->timestampsTz();

            $table->unique(['campaign_id', 'asset_id'], 'asset_audit_items_campaign_asset_unique');
            $table->index(['tenant_id', 'campaign_id', 'verification_status'], 'asset_audit_items_status_idx');
            $table->index(['tenant_id', 'asset_id'], 'asset_audit_items_asset_idx');
            $table->index(['tenant_id', 'is_extra'], 'asset_audit_items_extra_idx');
        });

        Schema::create('asset_audit_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('asset_audit_campaigns')->cascadeOnDelete();
            $table->foreignUuid('audit_item_id')->constrained('asset_audit_items')->cascadeOnDelete();
            $table->foreignUuid('asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->string('adjustment_number', 40);
            $table->string('adjustment_type', 40);
            $table->json('previous_values')->nullable();
            $table->json('proposed_values')->nullable();
            $table->text('reason');
            $table->string('status', 20)->default('pending');
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('requested_at')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->foreignUuid('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('applied_at')->nullable();
            $table->text('application_notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'adjustment_number'], 'asset_audit_adjustments_number_unique');
            $table->index(['tenant_id', 'campaign_id'], 'asset_audit_adjustments_campaign_idx');
            $table->index(['tenant_id', 'audit_item_id'], 'asset_audit_adjustments_item_idx');
            $table->index(['tenant_id', 'status'], 'asset_audit_adjustments_status_idx');
        });

        // ===== Asset register disposal snapshot fields =====
        Schema::table('assets', function (Blueprint $table) {
            $table->date('disposal_date')->nullable();
            $table->string('disposal_method', 50)->nullable();
            $table->string('disposal_reference', 100)->nullable();
            $table->timestampTz('disposed_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('assets')) {
            Schema::table('assets', function (Blueprint $table) {
                $table->dropColumn(['disposal_date', 'disposal_method', 'disposal_reference', 'disposed_at']);
            });
        }

        Schema::dropIfExists('asset_audit_adjustments');
        Schema::dropIfExists('asset_audit_items');
        Schema::dropIfExists('asset_audit_campaigns');
        Schema::dropIfExists('asset_disposal_committee_members');
        Schema::dropIfExists('asset_disposal_committees');
        Schema::dropIfExists('asset_disposal_approvals');
        Schema::dropIfExists('asset_disposals');
    }
};
