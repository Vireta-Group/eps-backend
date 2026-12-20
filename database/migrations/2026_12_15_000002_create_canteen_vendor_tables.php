<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 10 (Canteen Management) — Section 5: Vendor Management:
     * contracts (+ terms, renewals), rent settings/invoices,
     * revenue sharing, complaints, hygiene inspections.
     */
    public function up(): void
    {
        // ── Vendor Contract ────────────────────────────────────────
        Schema::create('canteen_vendor_contracts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('vendor_name', 150); // Vendor এর নাম ও ব্যবসার তথ্য
            $table->string('business_name', 150)->nullable();
            $table->string('business_address', 255)->nullable();
            $table->string('owner_name', 150)->nullable(); // Owner এর নাম ও NID
            $table->string('owner_nid', 30)->nullable();
            $table->string('contact_phone', 20)->nullable();
            $table->string('contact_email', 150)->nullable();
            $table->string('business_registration_no', 50)->nullable();
            $table->string('contract_type', 30); // full_rent|partial_space_rent|revenue_sharing|management
            $table->date('contract_start_date');
            $table->date('contract_end_date'); // Expiry ৩০ দিন আগে Alert
            $table->text('terms_and_conditions')->nullable(); // Contract Terms ও Conditions
            $table->text('penalty_clauses')->nullable(); // Penalty Clauses
            $table->boolean('renewal_option')->default(true);
            $table->string('contract_document_path', 255)->nullable(); // Contract Document Upload
            $table->string('status', 20)->default('active'); // active|expired|terminated
            $table->string('termination_reason', 500)->nullable(); // Terminated হলে কারণ
            $table->timestampTz('terminated_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'contract_end_date']);
        });

        // ── Contract Terms (allowed menu, price cap, hours, hygiene) ─
        Schema::create('canteen_vendor_contract_terms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->unique()->constrained('canteen_vendor_contracts')->cascadeOnDelete();
            $table->json('allowed_menu_items')->nullable(); // Allowed Menu Items নির্ধারণ
            $table->decimal('max_price_range', 10, 2)->nullable(); // Maximum Price
            $table->string('operating_hours_from', 10)->nullable();
            $table->string('operating_hours_to', 10)->nullable();
            $table->text('hygiene_standards')->nullable(); // Hygiene Standards
            $table->json('prohibited_items')->nullable(); // Prohibited Items List
            $table->text('quality_standards')->nullable();
            $table->boolean('inspection_rights')->default(true); // Inspection Rights
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('tenant_id');
        });

        // ── Contract Renewal (negotiation notes + history) ──────────
        Schema::create('canteen_vendor_renewals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->constrained('canteen_vendor_contracts')->cascadeOnDelete();
            $table->foreignUuid('new_contract_id')->nullable()->constrained('canteen_vendor_contracts')->nullOnDelete();
            $table->text('negotiation_notes'); // Renewal Negotiation Notes
            $table->date('renewed_start_date')->nullable();
            $table->date('renewed_end_date')->nullable();
            $table->string('status', 20)->default('negotiating'); // negotiating|completed
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index('contract_id');
        });

        // ── Rent Setup (per contract) ──────────────────────────────
        Schema::create('canteen_vendor_rent_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->unique()->constrained('canteen_vendor_contracts')->cascadeOnDelete();
            $table->decimal('monthly_rent', 12, 2); // Monthly Rent Amount
            $table->string('payment_frequency', 20)->default('monthly'); // monthly|quarterly|yearly_advance
            $table->integer('due_day')->default(5); // Due Date
            $table->decimal('late_penalty_percent', 5, 2)->default(0); // Late Payment Penalty %
            $table->boolean('auto_invoice')->default(true); // প্রতি মাসে Auto Invoice
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('tenant_id');
        });

        // ── Rent Invoice (auto monthly + payment record) ────────────
        Schema::create('canteen_vendor_rent_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->constrained('canteen_vendor_contracts')->cascadeOnDelete();
            $table->string('invoice_number', 30);
            $table->date('invoice_month'); // মাসিক period (first day of month)
            $table->decimal('rent_amount', 12, 2);
            $table->decimal('penalty_amount', 12, 2)->default(0); // Late penalty
            $table->decimal('total_amount', 12, 2);
            $table->date('due_date');
            $table->string('status', 20)->default('pending'); // pending|paid|overdue|cancelled
            $table->date('paid_date')->nullable(); // Payment Record
            $table->string('payment_method', 20)->nullable(); // cash|bank_transfer|bkash|nagad
            $table->string('payment_reference', 100)->nullable();
            $table->timestampTz('emailed_at')->nullable(); // Invoice Email এ Vendor
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'invoice_number']);
            $table->index(['tenant_id', 'status']);
            $table->unique(['contract_id', 'invoice_month']);
        });

        // ── Revenue Sharing (vendor reported vs POS data) ──────────
        Schema::create('canteen_vendor_revenue_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->constrained('canteen_vendor_contracts')->cascadeOnDelete();
            $table->date('share_month'); // মাসিক period
            $table->decimal('vendor_reported_sales', 14, 2)->default(0); // Vendor মাসিক Sales Report
            $table->decimal('pos_system_sales', 14, 2)->default(0); // POS থেকে Data
            $table->decimal('discrepancy_amount', 14, 2)->default(0); // Discrepancy থাকলে Flag
            $table->boolean('has_discrepancy')->default(false);
            $table->decimal('school_share_percent', 5, 2)->default(0); // মোট Sales এর %
            $table->decimal('school_share_amount', 14, 2)->default(0); // School এর Share
            $table->decimal('final_agreed_amount', 14, 2)->nullable(); // Reconciliation final
            $table->string('status', 20)->default('submitted'); // submitted|reconciled|invoiced
            $table->timestampTz('reconciled_at')->nullable();
            $table->string('reconciliation_notes', 500)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['contract_id', 'share_month']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Complaint Management ───────────────────────────────────
        Schema::create('canteen_vendor_complaints', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->constrained('canteen_vendor_contracts')->cascadeOnDelete();
            $table->string('complaint_type', 30); // food_quality|hygiene|price_overcharge|rude_behavior|short_weight|custom
            $table->string('custom_type', 100)->nullable();
            $table->text('description');
            $table->string('photo_path', 255)->nullable(); // Photo Upload
            $table->uuid('complainant_id')->nullable(); // Student বা Staff user
            $table->date('complaint_date');
            $table->date('response_deadline'); // Response Deadline
            $table->text('vendor_response')->nullable();
            $table->timestampTz('vendor_responded_at')->nullable();
            $table->text('resolution_notes')->nullable(); // Resolution Track
            $table->string('status', 20)->default('open'); // open|responded|resolved|escalated
            $table->boolean('is_repeat')->default(false); // Repeat Complaint → Contract Review
            $table->boolean('contract_review_triggered')->default(false);
            $table->boolean('notified_vendor')->default(false); // Complaint Vendor কে জানানো
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'complaint_type']);
            $table->index('contract_id');
        });

        // ── Hygiene Inspection (8-point checklist) ─────────────────
        Schema::create('canteen_hygiene_inspections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->constrained('canteen_vendor_contracts')->cascadeOnDelete();
            $table->date('inspection_date');
            $table->uuid('inspector_id')->nullable();
            $table->decimal('food_storage_score', 5, 2)->default(0); // Food Storage Condition
            $table->decimal('cooking_area_score', 5, 2)->default(0); // Cooking Area Cleanliness
            $table->decimal('staff_hygiene_score', 5, 2)->default(0); // Staff Hygiene (Gloves, Cap)
            $table->decimal('water_quality_score', 5, 2)->default(0); // Water Quality
            $table->decimal('waste_disposal_score', 5, 2)->default(0); // Waste Disposal
            $table->decimal('pest_control_score', 5, 2)->default(0); // Pest Control
            $table->decimal('temperature_score', 5, 2)->default(0); // Temperature Maintenance
            $table->decimal('expiry_check_score', 5, 2)->default(0); // Expiry Date Check
            $table->decimal('total_score', 6, 2)->default(0); // ৮০ এর মধ্যে (৮ × ১০)
            $table->decimal('min_pass_score', 6, 2)->default(60); // Minimum Score
            $table->boolean('passed')->default(false); // Score কম হলে Warning
            $table->boolean('warning_issued')->default(false);
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'inspection_date']);
            $table->index(['contract_id', 'passed']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canteen_hygiene_inspections');
        Schema::dropIfExists('canteen_vendor_complaints');
        Schema::dropIfExists('canteen_vendor_revenue_shares');
        Schema::dropIfExists('canteen_vendor_rent_invoices');
        Schema::dropIfExists('canteen_vendor_rent_settings');
        Schema::dropIfExists('canteen_vendor_renewals');
        Schema::dropIfExists('canteen_vendor_contract_terms');
        Schema::dropIfExists('canteen_vendor_contracts');
    }
};
