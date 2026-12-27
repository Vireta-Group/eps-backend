<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 18 Phase 3 - Digital Verification (§4).
     * QR codes, verification settings, immutable verification logs, fake attempts,
     * suspicious reports, revocations and holder alerts.
     */
    public function up(): void
    {
        Schema::create('certificate_verification_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('portal_enabled')->default(true);
            $table->boolean('public_verification_enabled')->default(true);
            $table->boolean('require_name_match')->default(false);
            $table->boolean('allow_offline_verification')->default(true);
            $table->unsignedSmallInteger('offline_cache_hours')->default(24);
            $table->boolean('api_enabled')->default(true);
            $table->unsignedInteger('api_rate_limit_per_min')->default(60);
            $table->unsignedSmallInteger('fake_attempt_threshold')->default(3);
            $table->unsignedSmallInteger('fake_attempt_window_minutes')->default(60);
            $table->boolean('notify_admin_fake_attempts')->default(true);
            $table->boolean('notify_holder_new_location')->default(true);
            $table->boolean('notify_holder_on_revocation')->default(true);
            $table->string('qr_error_correction', 5)->default('H');
            $table->unsignedSmallInteger('qr_size')->default(320);
            $table->string('qr_foreground_color', 20)->default('#111827');
            $table->string('qr_background_color', 20)->default('#ffffff');
            $table->unsignedSmallInteger('qr_quiet_zone')->default(4);
            $table->unsignedSmallInteger('qr_border_width')->default(1);
            $table->boolean('qr_logo_enabled')->default(false);
            $table->string('qr_logo_url', 2048)->nullable();
            $table->string('verification_page_title', 200)->nullable();
            $table->text('verification_page_message')->nullable();
            $table->text('revocation_policy')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();
        });

        Schema::table('certificate_issuances', function (Blueprint $table) {
            $table->date('expiry_date')->nullable();
        });

        Schema::create('certificate_qr_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_issuance_id')->unique()->constrained('certificate_issuances')->cascadeOnDelete();
            $table->uuid('certificate_type_id')->nullable();
            $table->string('certificate_number', 120);
            $table->longText('qr_payload');
            $table->longText('svg')->nullable();
            $table->unsignedSmallInteger('qr_version')->default(1);
            $table->unsignedSmallInteger('svg_size')->default(320);
            $table->string('error_correction', 5)->default('H');
            $table->string('foreground_color', 20)->default('#111827');
            $table->string('background_color', 20)->default('#ffffff');
            $table->unsignedSmallInteger('quiet_zone')->default(4);
            $table->unsignedSmallInteger('border_width')->default(1);
            $table->boolean('logo_enabled')->default(false);
            $table->string('logo_url', 2048)->nullable();
            $table->string('payload_hash', 64);
            $table->string('tamper_hash', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampTz('generated_at')->nullable();
            $table->uuid('generated_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'certificate_number']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('certificate_verification_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('certificate_issuance_id')->nullable()->constrained('certificate_issuances')->nullOnDelete();
            $table->string('certificate_number', 120)->nullable();
            $table->string('method', 20)->default('manual_number');
            $table->string('source', 20)->default('public');
            $table->string('result', 20);
            $table->string('reason', 255)->nullable();
            $table->timestampTz('verified_at');
            $table->string('ip_address', 45)->nullable();
            $table->string('country', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('location_label', 150)->nullable();
            $table->string('device_type', 20)->nullable();
            $table->string('browser', 80)->nullable();
            $table->string('app_name', 120)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('referral_source', 150)->nullable();
            $table->foreignUuid('api_key_id')->nullable()->constrained('api_keys')->nullOnDelete();
            $table->uuid('verifier_user_id')->nullable();
            $table->boolean('is_suspicious')->default(false);
            $table->string('log_hash', 64);
            $table->string('previous_hash', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->index(['tenant_id', 'verified_at']);
            $table->index(['tenant_id', 'certificate_number']);
            $table->index(['tenant_id', 'result']);
            $table->index(['certificate_issuance_id', 'verified_at']);
            $table->index('verified_at');
        });

        Schema::create('certificate_fake_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('certificate_issuance_id')->nullable()->constrained('certificate_issuances')->nullOnDelete();
            $table->string('certificate_number', 120)->nullable();
            $table->string('attempt_type', 30)->default('not_found');
            $table->string('ip_address', 45)->nullable();
            $table->string('country', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('location_label', 150)->nullable();
            $table->string('device_type', 20)->nullable();
            $table->string('browser', 80)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('referral_source', 150)->nullable();
            $table->foreignUuid('verification_log_id')->nullable()->constrained('certificate_verification_logs')->nullOnDelete();
            $table->unsignedInteger('attempt_count')->default(1);
            $table->boolean('repeated_alert_sent')->default(false);
            $table->timestampTz('alerted_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'attempt_type', 'created_at']);
            $table->index(['tenant_id', 'ip_address', 'created_at']);
            $table->index(['tenant_id', 'certificate_number']);
            $table->index(['tenant_id', 'repeated_alert_sent']);
        });

        Schema::create('certificate_suspicious_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('certificate_issuance_id')->nullable()->constrained('certificate_issuances')->nullOnDelete();
            $table->string('certificate_number', 120)->nullable();
            $table->string('reason', 50);
            $table->text('description')->nullable();
            $table->string('reporter_name', 150)->nullable();
            $table->string('reporter_email', 150)->nullable();
            $table->string('reporter_phone', 50)->nullable();
            $table->uuid('reporter_user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('source', 20)->default('public');
            $table->string('status', 20)->default('open');
            $table->text('investigation_notes')->nullable();
            $table->string('outcome', 30)->nullable();
            $table->uuid('investigated_by')->nullable();
            $table->timestampTz('investigated_at')->nullable();
            $table->uuid('resolved_by')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampTz('admin_notified_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['certificate_number', 'status']);
            $table->index('status');
        });

        Schema::create('certificate_revocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_issuance_id')->constrained('certificate_issuances')->cascadeOnDelete();
            $table->string('certificate_number', 120);
            $table->string('reason_category', 40);
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('active');
            $table->string('revocation_certificate_number', 80);
            $table->json('snapshot')->nullable();
            $table->longText('official_record_html')->nullable();
            $table->date('effective_date')->nullable();
            $table->uuid('revoked_by')->nullable();
            $table->string('revoked_by_name', 150)->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->uuid('reinstated_by')->nullable();
            $table->string('reinstated_by_name', 150)->nullable();
            $table->timestampTz('reinstated_at')->nullable();
            $table->text('reinstate_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'revocation_certificate_number']);
            $table->index(['tenant_id', 'certificate_issuance_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'certificate_number']);
        });

        Schema::create('certificate_holder_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('certificate_issuance_id')->nullable()->constrained('certificate_issuances')->nullOnDelete();
            $table->string('certificate_number', 120)->nullable();
            $table->uuid('recipient_user_id')->nullable();
            $table->string('alert_type', 40)->default('new_location');
            $table->string('title', 200);
            $table->text('message');
            $table->foreignUuid('verification_log_id')->nullable()->constrained('certificate_verification_logs')->nullOnDelete();
            $table->string('country', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('location_label', 150)->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestampTz('read_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'recipient_user_id', 'is_read']);
            $table->index(['tenant_id', 'certificate_issuance_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_holder_alerts');
        Schema::dropIfExists('certificate_revocations');
        Schema::dropIfExists('certificate_suspicious_reports');
        Schema::dropIfExists('certificate_fake_attempts');
        Schema::dropIfExists('certificate_verification_logs');
        Schema::dropIfExists('certificate_qr_codes');

        Schema::table('certificate_issuances', function (Blueprint $table) {
            $table->dropColumn('expiry_date');
        });

        Schema::dropIfExists('certificate_verification_settings');
    }
};
