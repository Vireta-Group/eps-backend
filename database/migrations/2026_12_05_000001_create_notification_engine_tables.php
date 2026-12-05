<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 48 (Notification & Alert Engine) — Trigger Rules + Unsubscribe Management।
     * system_notifications, notification_templates, user_notification_preferences —
     * Module 26 থেকে already আছে, এখানে recreate হয় না।
     */
    public function up(): void
    {
        // Trigger Rule — কোন Event এ কোন Notification (audience × channel)
        Schema::create('notification_trigger_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            // NULL = platform default rule, সব tenant এ fallback
            $table->string('rule_name', 200);
            $table->string('event_key', 200); // fee.reminder, attendance.absent, result.published, ...
            $table->json('channels'); // ['sms','email','push','whatsapp']
            $table->json('audience'); // {type: 'parents'|'students'|'roles'|'users'|'all', ids/class_ids/section_ids/role_slugs}
            $table->string('priority', 20)->default('normal'); // low|normal|high — quiet hours bypass high
            $table->integer('cooldown_minutes')->default(0); // same recipient এ repeat আটকায়
            $table->json('quiet_hours')->nullable(); // {enabled:bool, start:'22:00', end:'07:00'}
            $table->boolean('is_active')->default(true);
            // audit
            $table->string('status', 20)->default('active');
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_key', 'is_active']);
            $table->index('event_key');
        });

        // Unsubscribe Management — user নিজে কোন notification বন্ধ করবে
        // ('*' event_key = সব notification বন্ধ, '*' channel = সব channel)
        Schema::create('notification_unsubscribes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 200); // '*' = global unsubscribe
            $table->string('channel', 20)->default('*'); // sms|email|push|whatsapp|'*'
            $table->string('reason', 500)->nullable();
            $table->timestampTz('resubscribed_at')->nullable(); // opt-in ফিরে আসা
            // audit
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'event_key', 'channel']);
            $table->index(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_unsubscribes');
        Schema::dropIfExists('notification_trigger_rules');
    }
};
