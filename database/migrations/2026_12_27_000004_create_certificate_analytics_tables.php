<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 18 Phase 4 - Analytics, Reports, Audit, Digital Portfolio,
     * Blockchain Verification (optional premium) and External System Integration.
     */
    public function up(): void
    {
        // ===== Digital Portfolio =====
        Schema::create('certificate_portfolios', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('holder_type', 20);
            $table->uuid('holder_id');
            $table->string('holder_code', 100)->nullable();
            $table->string('holder_name', 150);
            $table->string('holder_name_bn', 150)->nullable();
            $table->string('holder_email', 150)->nullable();
            $table->string('holder_phone', 50)->nullable();
            $table->string('holder_photo_url', 2048)->nullable();
            $table->string('holder_class', 100)->nullable();
            $table->string('holder_section', 80)->nullable();
            $table->string('holder_department', 120)->nullable();
            $table->string('holder_designation', 120)->nullable();
            $table->string('headline', 200)->nullable();
            $table->text('bio')->nullable();
            $table->string('slug', 160);
            $table->boolean('is_active')->default(true);
            $table->boolean('public_enabled')->default(false);
            $table->timestampTz('public_enabled_at')->nullable();
            $table->boolean('private_enabled')->default(false);
            $table->string('private_token', 80)->nullable()->unique();
            $table->string('password_hash')->nullable();
            $table->timestampTz('password_updated_at')->nullable();
            $table->json('settings')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->timestampTz('pdf_last_generated_at')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'holder_type', 'holder_id']);
            $table->unique(['tenant_id', 'slug']);
            $table->index(['tenant_id', 'public_enabled']);
            $table->index(['tenant_id', 'holder_code']);
        });

        Schema::create('certificate_portfolio_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('portfolio_id')->constrained('certificate_portfolios')->cascadeOnDelete();
            $table->foreignUuid('certificate_issuance_id')->constrained('certificate_issuances')->cascadeOnDelete();
            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('is_visible')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->string('thumbnail_url', 2048)->nullable();
            $table->string('title_override', 200)->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['portfolio_id', 'certificate_issuance_id']);
            $table->index(['tenant_id', 'portfolio_id', 'display_order']);
        });

        // ===== Blockchain Verification (optional premium) =====
        Schema::create('certificate_blockchain_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->boolean('premium_enabled')->default(false);
            $table->boolean('auto_anchor')->default(false);
            $table->string('network', 40)->default('ethereum');
            $table->string('provider', 60)->default('simulated');
            $table->string('chain_id', 80)->nullable();
            $table->string('contract_address', 180)->nullable();
            $table->string('rpc_endpoint', 500)->nullable();
            $table->string('explorer_base_url', 500)->nullable();
            $table->string('hash_algorithm', 20)->default('sha256');
            $table->json('metadata')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();
        });

        Schema::create('certificate_blockchain_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_issuance_id')->constrained('certificate_issuances')->cascadeOnDelete();
            $table->string('certificate_number', 120);
            $table->string('certificate_hash', 128);
            $table->string('hash_algorithm', 20)->default('sha256');
            $table->string('network', 40)->default('ethereum');
            $table->string('provider', 60)->default('simulated');
            $table->string('chain_id', 80)->nullable();
            $table->string('contract_address', 180)->nullable();
            $table->string('transaction_hash', 128);
            $table->unsignedBigInteger('block_number')->nullable();
            $table->timestampTz('block_timestamp')->nullable();
            $table->unsignedInteger('confirmations')->default(0);
            $table->string('status', 20)->default('confirmed');
            $table->string('verification_url', 500)->nullable();
            $table->json('proof')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampTz('anchored_at')->nullable();
            $table->uuid('anchored_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'certificate_issuance_id', 'network']);
            $table->unique(['tenant_id', 'transaction_hash']);
            $table->index(['tenant_id', 'certificate_number']);
            $table->index(['tenant_id', 'certificate_hash']);
            $table->index(['tenant_id', 'status']);
        });

        // ===== External System Integration =====
        Schema::create('certificate_integration_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('integration_type', 40);
            $table->string('name', 150)->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->string('endpoint_url', 500)->nullable();
            $table->string('auth_type', 30)->default('api_key');
            $table->string('api_key_last4', 8)->nullable();
            $table->string('api_key_hash', 128)->nullable();
            $table->string('callback_url', 500)->nullable();
            $table->json('settings')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'integration_type']);
        });

        Schema::create('certificate_integration_submissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('integration_setting_id')->nullable()->constrained('certificate_integration_settings')->nullOnDelete();
            $table->string('integration_type', 40);
            $table->string('target_system', 120)->nullable();
            $table->foreignUuid('certificate_issuance_id')->nullable()->constrained('certificate_issuances')->nullOnDelete();
            $table->string('certificate_number', 120)->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('reference_number', 80)->nullable();
            $table->string('external_reference', 120)->nullable();
            $table->string('endpoint_url', 500)->nullable();
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('retry_count')->default(0);
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('last_attempted_at')->nullable();
            $table->uuid('submitted_by')->nullable();
            $table->string('submitted_by_name', 150)->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'reference_number']);
            $table->index(['tenant_id', 'integration_type', 'status']);
            $table->index(['tenant_id', 'certificate_issuance_id']);
            $table->index(['tenant_id', 'certificate_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_integration_submissions');
        Schema::dropIfExists('certificate_integration_settings');
        Schema::dropIfExists('certificate_blockchain_records');
        Schema::dropIfExists('certificate_blockchain_settings');
        Schema::dropIfExists('certificate_portfolio_items');
        Schema::dropIfExists('certificate_portfolios');
    }
};
