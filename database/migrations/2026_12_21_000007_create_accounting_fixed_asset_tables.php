<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 12 (Accounting & Finance) - Phase 4 (part 2):
     * Fixed Asset Management (asset register, categories & depreciation setup,
     * monthly depreciation, disposal, location/person transfer, check-in/out,
     * physical audit & annual verification).
     */
    public function up(): void
    {
        Schema::create('accounting_asset_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 60);
            $table->string('name', 150);
            $table->foreignUuid('asset_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignUuid('accumulated_depreciation_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('depreciation_method', 10)->default('SLM'); // SLM|WDV
            $table->decimal('rate_percent', 6, 2)->default(0);
            $table->decimal('useful_life_years', 6, 2)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'slug']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('accounting_fixed_assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('asset_code', 40); // auto generated Asset ID
            $table->string('asset_tag', 80)->nullable(); // label / tag number
            $table->string('name', 200);
            $table->foreignUuid('asset_category_id')->constrained('accounting_asset_categories')->restrictOnDelete();
            $table->text('description')->nullable();
            $table->date('purchase_date');
            $table->decimal('purchase_price', 14, 2);
            $table->foreignUuid('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('vendor_name', 200)->nullable();
            $table->string('vendor_contact', 150)->nullable();
            $table->string('invoice_number', 100)->nullable();
            $table->string('invoice_path', 500)->nullable();
            $table->unsignedSmallInteger('warranty_period_months')->nullable();
            $table->date('warranty_expiry_date')->nullable();
            $table->string('serial_number', 120)->nullable();
            $table->string('chassis_number', 120)->nullable();
            $table->string('model_number', 120)->nullable();
            $table->string('department', 150)->nullable();
            $table->string('location_building', 150)->nullable();
            $table->string('location_floor', 80)->nullable();
            $table->string('location_room', 100)->nullable();
            $table->uuid('responsible_person_id')->nullable();
            $table->string('responsible_person_name', 150)->nullable();
            $table->foreignUuid('asset_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('depreciation_method', 10)->nullable(); // nullable = use category method
            $table->decimal('rate_percent', 6, 2)->nullable(); // nullable = use category rate
            $table->decimal('useful_life_years', 6, 2)->nullable(); // nullable = use category life
            $table->decimal('salvage_value', 14, 2)->default(0);
            $table->date('depreciation_start_date')->nullable();
            $table->decimal('accumulated_depreciation', 14, 2)->default(0);
            $table->decimal('current_book_value', 14, 2)->default(0);
            $table->string('status', 20)->default('active'); // active|idle|under_repair|disposed
            $table->string('photo_path', 500)->nullable();
            $table->boolean('is_fully_depreciated')->default(false);
            $table->timestampTz('disposed_at')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'asset_code']);
            $table->index(['tenant_id', 'asset_category_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'asset_tag']);
            $table->index(['tenant_id', 'purchase_date']);
        });

        Schema::create('accounting_asset_depreciations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('accounting_fixed_assets')->cascadeOnDelete();
            $table->string('period_month', 7); // YYYY-MM
            $table->date('depreciation_date');
            $table->decimal('amount', 14, 2);
            $table->decimal('accumulated_total', 14, 2)->default(0);
            $table->decimal('book_value_after', 14, 2)->default(0);
            $table->string('method', 10)->nullable();
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->uuid('posted_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['asset_id', 'period_month']);
            $table->index(['tenant_id', 'period_month']);
            $table->index(['tenant_id', 'depreciation_date']);
        });

        Schema::create('accounting_asset_disposals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('disposal_number', 40);
            $table->foreignUuid('asset_id')->constrained('accounting_fixed_assets')->restrictOnDelete();
            $table->string('disposal_type', 20); // sale|write_off|donation|exchange|theft_loss
            $table->date('disposal_date');
            $table->decimal('sale_amount', 14, 2)->default(0);
            $table->string('payment_method', 30)->nullable();
            $table->decimal('book_value', 14, 2)->default(0);
            $table->decimal('accumulated_depreciation', 14, 2)->default(0);
            $table->decimal('gain_amount', 14, 2)->default(0);
            $table->decimal('loss_amount', 14, 2)->default(0);
            $table->string('buyer_name', 200)->nullable();
            $table->text('reason')->nullable();
            $table->string('document_path', 500)->nullable();
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->uuid('requested_by')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'disposal_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'asset_id']);
        });

        Schema::create('accounting_asset_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('accounting_fixed_assets')->cascadeOnDelete();
            $table->string('transfer_type', 20)->default('location'); // location|person
            $table->string('from_building', 150)->nullable();
            $table->string('from_floor', 80)->nullable();
            $table->string('from_room', 100)->nullable();
            $table->string('to_building', 150)->nullable();
            $table->string('to_floor', 80)->nullable();
            $table->string('to_room', 100)->nullable();
            $table->uuid('from_person_id')->nullable();
            $table->string('from_person_name', 150)->nullable();
            $table->uuid('to_person_id')->nullable();
            $table->string('to_person_name', 150)->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->uuid('requested_by')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'asset_id']);
        });

        Schema::create('accounting_asset_checkouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('accounting_fixed_assets')->cascadeOnDelete();
            $table->uuid('checked_out_by_user_id')->nullable();
            $table->string('checked_out_by_name', 150);
            $table->timestampTz('checked_out_at');
            $table->timestampTz('expected_return_at')->nullable();
            $table->timestampTz('checked_in_at')->nullable();
            $table->uuid('received_by_user_id')->nullable();
            $table->string('received_by_name', 150)->nullable();
            $table->string('status', 20)->default('checked_out'); // checked_out|returned
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'asset_id']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('accounting_asset_audits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('audit_number', 40);
            $table->string('title', 200)->nullable();
            $table->string('audit_type', 30)->default('physical'); // physical|annual_verification
            $table->date('audit_date');
            $table->string('status', 20)->default('in_progress'); // in_progress|completed
            $table->uuid('conducted_by')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->uuid('completed_by')->nullable();
            $table->text('notes')->nullable();
            $table->jsonb('report')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'audit_number']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('accounting_asset_audit_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('audit_id')->constrained('accounting_asset_audits')->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('accounting_fixed_assets')->cascadeOnDelete();
            $table->string('asset_code', 40)->nullable();
            $table->string('asset_name', 200)->nullable();
            $table->string('expected_building', 150)->nullable();
            $table->string('expected_floor', 80)->nullable();
            $table->string('expected_room', 100)->nullable();
            $table->string('expected_responsible_person', 150)->nullable();
            $table->string('scan_status', 20)->default('pending'); // pending|verified|missing|misplaced
            $table->timestampTz('scanned_at')->nullable();
            $table->uuid('scanned_by')->nullable();
            $table->string('scanned_location', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['audit_id', 'asset_id']);
            $table->index(['tenant_id', 'audit_id']);
            $table->index(['tenant_id', 'scan_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_asset_audit_items');
        Schema::dropIfExists('accounting_asset_audits');
        Schema::dropIfExists('accounting_asset_checkouts');
        Schema::dropIfExists('accounting_asset_transfers');
        Schema::dropIfExists('accounting_asset_disposals');
        Schema::dropIfExists('accounting_asset_depreciations');
        Schema::dropIfExists('accounting_fixed_assets');
        Schema::dropIfExists('accounting_asset_categories');
    }
};
