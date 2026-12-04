<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 26 (System Settings) — NEW tables only.
     * permissions, role_permissions, user_permissions, roles, user_roles, ip_whitelist,
     * audit_logs, notification_templates, system_notifications, api_keys, two_factor_auth,
     * trusted_devices, login_attempts, sessions, tenant_settings already exist in the
     * base schema (req/01.sql) and are NOT recreated here.
     */
    public function up(): void
    {
        // ২. Role Builder — Role Color (Avatar Badge Color) ও Icon (base roles টেবিলে নতুন কলাম)
        if (Schema::hasTable('roles') && ! Schema::hasColumn('roles', 'color')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->string('color', 20)->nullable();
                $table->string('icon', 50)->nullable();
            });
        }

        // ১. Holiday Calendar (জাতীয়/ধর্মীয়/স্কুল/পরীক্ষা/ইমার্জেন্সি ছুটি)
        Schema::create('holidays', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('holiday_name', 200);
            $table->string('holiday_name_bn', 300)->nullable();
            $table->string('holiday_type', 30); // national|religious|school|exam|emergency|vacation|custom
            $table->date('start_date');
            $table->date('end_date');
            $table->boolean('is_half_day')->default(false);
            $table->boolean('is_recurring')->default(false); // প্রতি বছর same date
            $table->text('description')->nullable();
            $table->string('color', 20)->default('#ef4444'); // calendar color coding
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'start_date']);
            $table->index('holiday_type');
        });

        // ৪. Integration Settings (bKash/Nagad/SSLCOMMERZ, Google Calendar, Zoom/Meet, fingerprint)
        Schema::create('integration_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 50); // bkash|nagad|sslcommerz|google_calendar|zoom|google_meet
            $table->string('provider_type', 30); // payment|calendar|meeting|sms|push|email
            $table->string('mode', 20)->default('sandbox'); // sandbox|production
            $table->json('config')->nullable(); // credentials & options
            $table->boolean('is_enabled')->default(false);
            $table->timestampTz('last_tested_at')->nullable();
            $table->text('last_test_result')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'provider']);
        });

        // ৩. User notification preference overrides (type × channel on/off)
        Schema::create('user_notification_preferences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 200);
            $table->boolean('sms')->default(true);
            $table->boolean('email')->default(true);
            $table->boolean('push')->default(true);
            $table->boolean('whatsapp')->default(false);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'event_key']);
        });

        // ৮. Webhooks (third-party event push)
        Schema::create('webhooks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 200);
            $table->string('endpoint_url', 500);
            $table->json('events')->nullable(); // ['fee.payment.received', 'student.admitted', ...]
            $table->string('secret', 100); // HMAC-SHA256 signing secret
            $table->json('headers')->nullable(); // custom headers
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('webhook_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 200);
            $table->json('payload');
            $table->string('signature', 128)->nullable(); // HMAC-SHA256 sent
            $table->string('status', 20)->default('pending'); // pending|sent|failed|dead
            $table->integer('response_code')->nullable();
            $table->integer('attempts')->default(0);
            $table->timestampTz('next_retry_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->text('error_message')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['webhook_id', 'status']);
            $table->index(['status', 'next_retry_at']);
        });

        // ৭. Backup records (settings live in tenant_settings group 'backup')
        Schema::create('backup_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('backup_type', 20)->default('database'); // full|database|files|module
            $table->string('module_key', 100)->nullable(); // specific module (e.g. fees)
            $table->string('reason', 255)->nullable();
            $table->string('file_path', 500)->nullable();
            $table->bigInteger('file_size_bytes')->default(0);
            $table->string('checksum', 64)->nullable(); // SHA-256
            $table->string('status', 20)->default('pending'); // pending|running|completed|failed|verified
            $table->string('verification_status', 20)->nullable(); // verified|failed
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->boolean('is_automated')->default(false);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'created_at']);
        });

        // ৮. API usage log (per API key call tracking)
        Schema::create('api_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('api_key_id')->constrained()->cascadeOnDelete();
            $table->string('endpoint', 500);
            $table->string('method', 10);
            $table->string('ip_address', 45)->nullable();
            $table->integer('status_code')->nullable();
            $table->integer('response_time_ms')->nullable();
            $table->text('error_message')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['api_key_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('roles', 'color')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->dropColumn(['color', 'icon']);
            });
        }

        Schema::dropIfExists('api_logs');
        Schema::dropIfExists('backup_records');
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhooks');
        Schema::dropIfExists('user_notification_preferences');
        Schema::dropIfExists('integration_settings');
        Schema::dropIfExists('holidays');
    }
};
