<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('code', 60);
            $table->string('system_key', 40)->nullable();
            $table->text('description')->nullable();
            $table->string('purpose', 255)->nullable();
            $table->string('issuer_mode', 30)->default('admin_only');
            $table->json('allowed_issuer_roles')->nullable();
            $table->boolean('approval_required')->default(false);
            $table->json('approver_roles')->nullable();
            $table->boolean('fee_required')->default(false);
            $table->decimal('fee_amount', 12, 2)->nullable();
            $table->unsignedInteger('validity_period_days')->nullable();
            $table->uuid('default_template_id')->nullable();
            $table->json('metadata')->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'is_active']);
            $table->index(['tenant_id', 'system_key']);
        });

        Schema::create('certificate_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_type_id')->nullable()->constrained('certificate_types')->nullOnDelete();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('canvas_size', 30)->default('a4_portrait');
            $table->decimal('width_mm', 6, 2)->default(210);
            $table->decimal('height_mm', 6, 2)->default(297);
            $table->string('background_type', 20)->default('solid');
            $table->string('background_color', 20)->nullable();
            $table->json('background_gradient')->nullable();
            $table->string('background_pattern', 80)->nullable();
            $table->string('background_image_url', 2048)->nullable();
            $table->decimal('background_opacity', 5, 2)->nullable();
            $table->string('default_language', 5)->default('bn');
            $table->json('languages')->nullable();
            $table->boolean('is_bilingual')->default(false);
            $table->json('bilingual_layout')->nullable();
            $table->json('settings')->nullable();
            $table->json('elements')->nullable();
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->timestampTz('published_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'certificate_type_id']);
            $table->index(['tenant_id', 'name']);
        });

        Schema::table('certificate_types', function (Blueprint $table) {
            $table->foreign('default_template_id')
                ->references('id')
                ->on('certificate_templates')
                ->nullOnDelete();
        });

        Schema::create('certificate_type_fields', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_type_id')->constrained('certificate_types')->cascadeOnDelete();
            $table->string('field_key', 80);
            $table->string('label', 150);
            $table->string('field_type', 20)->default('text');
            $table->json('options')->nullable();
            $table->string('default_value', 255)->nullable();
            $table->string('placeholder', 150)->nullable();
            $table->text('help_text')->nullable();
            $table->boolean('is_required')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['certificate_type_id', 'field_key']);
            $table->index(['tenant_id', 'certificate_type_id']);
        });

        Schema::create('certificate_template_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('template_id')->constrained('certificate_templates')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->text('change_notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['template_id', 'version']);
            $table->index(['tenant_id', 'template_id']);
        });

        Schema::create('certificate_logos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('logo_type', 30)->default('main');
            $table->string('image_url', 2048);
            $table->string('alt_text', 255)->nullable();
            $table->decimal('width_mm', 6, 2)->nullable();
            $table->decimal('height_mm', 6, 2)->nullable();
            $table->string('position', 30)->default('top_center');
            $table->json('custom_position')->nullable();
            $table->decimal('transparency', 5, 2)->nullable();
            $table->json('metadata')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->uuid('uploaded_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'logo_type']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('certificate_signatures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('signatory_name', 150);
            $table->string('designation', 150);
            $table->string('signature_type', 30)->default('scanned');
            $table->string('image_url', 2048)->nullable();
            $table->text('signature_data_encrypted')->nullable();
            $table->string('integrity_hash', 64)->nullable();
            $table->boolean('is_encrypted')->default(true);
            $table->json('metadata')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('authorized_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_active']);
            $table->index(['tenant_id', 'is_default']);
        });

        Schema::create('certificate_seals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('seal_type', 30)->default('school_seal');
            $table->string('image_url', 2048);
            $table->string('integrity_hash', 64)->nullable();
            $table->json('default_position')->nullable();
            $table->decimal('rotation', 6, 2)->default(0);
            $table->decimal('transparency', 5, 2)->default(100);
            $table->boolean('embossed')->default(false);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->uuid('uploaded_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_active']);
            $table->index(['tenant_id', 'seal_type']);
        });
    }

    public function down(): void
    {
        Schema::table('certificate_types', function (Blueprint $table) {
            $table->dropForeign(['default_template_id']);
        });

        Schema::dropIfExists('certificate_seals');
        Schema::dropIfExists('certificate_signatures');
        Schema::dropIfExists('certificate_logos');
        Schema::dropIfExists('certificate_template_versions');
        Schema::dropIfExists('certificate_type_fields');
        Schema::dropIfExists('certificate_templates');
        Schema::dropIfExists('certificate_types');
    }
};
