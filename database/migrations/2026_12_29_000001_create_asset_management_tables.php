<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 20 Phase 1 - Asset Register:
     * Asset categories with depreciation configuration, asset catalog with purchase
     * details, photos, labels/barcode/QR, warranty & AMC records, warranty claims and
     * monthly depreciation entries with accounting posting.
     */
    public function up(): void
    {
        // ===== Asset categories (default + custom, parent/child, depreciation defaults) =====
        Schema::create('asset_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('parent_id')->nullable()->constrained('asset_categories')->nullOnDelete();
            $table->string('name_en', 150);
            $table->string('name_bn', 150)->nullable();
            $table->string('code', 10);
            $table->decimal('depreciation_rate', 6, 2)->default(0);
            $table->string('depreciation_method', 10)->default('SLM');
            $table->decimal('useful_life_years', 6, 2)->nullable();
            $table->decimal('min_asset_value', 14, 2)->default(0);
            $table->string('icon', 80)->nullable();
            $table->string('color', 30)->nullable();
            $table->string('status', 20)->default('active');
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'parent_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'is_default']);
        });

        // ===== Asset master catalog =====
        Schema::create('assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('branch_id')->nullable();
            $table->foreignUuid('category_id')->constrained('asset_categories')->restrictOnDelete();
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('name_en', 200);
            $table->string('name_bn', 200)->nullable();
            $table->string('asset_code', 60);
            $table->string('category_asset_code', 80)->nullable();
            $table->string('school_code', 60)->nullable();
            $table->string('asset_tag_number', 120)->nullable();
            $table->text('description')->nullable();
            $table->string('model_number', 150)->nullable();
            $table->text('specification')->nullable();
            $table->string('serial_number', 150)->nullable();
            $table->string('manufacturer', 150)->nullable();
            $table->string('brand', 150)->nullable();
            $table->string('color', 80)->nullable();
            $table->string('size', 100)->nullable();
            $table->string('condition_at_purchase', 20)->default('new');

            // Purchase details
            $table->date('purchase_date');
            $table->decimal('purchase_price', 14, 2)->default(0);
            $table->string('purchase_currency', 10)->default('BDT');
            $table->foreignUuid('supplier_vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('supplier_name', 200)->nullable();
            $table->string('invoice_number', 100)->nullable();
            $table->date('invoice_date')->nullable();
            $table->string('invoice_file_path', 500)->nullable();
            $table->string('payment_method', 30)->nullable();
            $table->date('payment_date')->nullable();
            $table->string('purchase_order_reference', 100)->nullable();

            // Status & labelling
            $table->string('status', 30)->default('active');
            $table->string('location', 255)->nullable();
            $table->text('notes')->nullable();
            $table->string('barcode_value', 120)->nullable();
            $table->text('qr_code_value')->nullable();

            // Depreciation setup (asset level override; null falls back to category)
            $table->decimal('salvage_value', 14, 2)->default(0);
            $table->string('depreciation_method', 10)->nullable();
            $table->decimal('depreciation_rate', 6, 2)->nullable();
            $table->decimal('useful_life_years', 6, 2)->nullable();
            $table->date('depreciation_start_date')->nullable();
            $table->decimal('accumulated_depreciation', 14, 2)->default(0);
            $table->decimal('current_book_value', 14, 2)->default(0);
            $table->boolean('is_fully_depreciated')->default(false);

            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'asset_code']);
            $table->unique(['tenant_id', 'category_asset_code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'category_id']);
            $table->index(['tenant_id', 'department_id']);
            $table->index(['tenant_id', 'asset_tag_number']);
            $table->index(['tenant_id', 'serial_number']);
            $table->index(['tenant_id', 'purchase_date']);
        });

        // ===== Asset photos (multiple angles) =====
        Schema::create('asset_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->string('file_path', 500);
            $table->string('angle', 50)->nullable();
            $table->string('caption', 200)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestampsTz();

            $table->index(['tenant_id', 'asset_id']);
        });

        // ===== Asset warranty & AMC information =====
        Schema::create('asset_warranties', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->unique()->constrained('assets')->cascadeOnDelete();
            $table->unsignedSmallInteger('warranty_period_months')->nullable();
            $table->date('warranty_start_date')->nullable();
            $table->date('warranty_expiry_date')->nullable();
            $table->string('warranty_type', 30)->nullable();
            $table->string('warranty_provider', 30)->nullable();
            $table->string('warranty_provider_name', 150)->nullable();
            $table->string('warranty_card_file_path', 500)->nullable();
            $table->text('warranty_terms')->nullable();
            $table->string('amc_provider', 200)->nullable();
            $table->date('amc_start_date')->nullable();
            $table->date('amc_expiry_date')->nullable();
            $table->decimal('amc_amount', 14, 2)->nullable();
            $table->string('amc_document_file_path', 500)->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'warranty_expiry_date']);
            $table->index(['tenant_id', 'amc_expiry_date']);
        });

        // ===== Warranty claims =====
        Schema::create('asset_warranty_claims', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->string('claim_number', 40);
            $table->date('claim_date');
            $table->text('issue_description');
            $table->string('claim_status', 30)->default('pending');
            $table->boolean('repair_under_warranty')->default(false);
            $table->text('resolution')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->json('documents')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'claim_number']);
            $table->index(['tenant_id', 'asset_id', 'claim_status']);
            $table->index(['tenant_id', 'claim_status']);
        });

        // ===== Warranty claim history (status / repair tracking) =====
        Schema::create('asset_warranty_claim_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('claim_id')->constrained('asset_warranty_claims')->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->string('action', 50);
            $table->string('old_status', 30)->nullable();
            $table->string('new_status', 30)->nullable();
            $table->boolean('repair_under_warranty')->nullable();
            $table->text('notes')->nullable();
            $table->json('documents')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'claim_id']);
            $table->index(['tenant_id', 'asset_id']);
        });

        // ===== Depreciation entries (monthly calculated / posted to accounting) =====
        Schema::create('asset_depreciation_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->unsignedSmallInteger('period_year');
            $table->unsignedSmallInteger('period_month');
            $table->date('period_date');
            $table->decimal('opening_value', 14, 2)->default(0);
            $table->decimal('depreciation_amount', 14, 2)->default(0);
            $table->decimal('accumulated_depreciation', 14, 2)->default(0);
            $table->decimal('closing_value', 14, 2)->default(0);
            $table->string('method', 10);
            $table->decimal('rate_percent', 6, 2)->nullable();
            $table->string('status', 20)->default('calculated');
            $table->foreignUuid('voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->timestampTz('posted_at')->nullable();
            $table->uuid('posted_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['asset_id', 'period_year', 'period_month']);
            $table->index(['tenant_id', 'period_year', 'period_month']);
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_depreciation_entries');
        Schema::dropIfExists('asset_warranty_claim_histories');
        Schema::dropIfExists('asset_warranty_claims');
        Schema::dropIfExists('asset_warranties');
        Schema::dropIfExists('asset_photos');
        Schema::dropIfExists('assets');
        Schema::dropIfExists('asset_categories');
    }
};
