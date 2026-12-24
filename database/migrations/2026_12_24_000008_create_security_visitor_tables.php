<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitor_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('visit_duration_limit_minutes')->default(120);
            $table->unsignedSmallInteger('overstay_reminder_minutes')->default(30);
            $table->unsignedSmallInteger('host_response_timeout_minutes')->default(5);
            $table->foreignUuid('alternate_host_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('waiting_area', 150)->nullable();
            $table->json('badge_template')->nullable();
            $table->string('badge_printer_type', 30)->default('thermal'); // thermal|inkjet|sticker|lanyard
            $table->string('badge_size', 30)->default('id_card'); // id_card|sticker|lanyard
            $table->unsignedSmallInteger('id_retention_days')->default(90);
            $table->string('contact_phone', 40)->nullable();
            $table->text('blacklist_instructions')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        Schema::create('visitors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('visitor_code', 40);
            $table->string('name_en', 150);
            $table->string('name_bn', 150)->nullable();
            $table->string('mobile', 40)->nullable();
            $table->string('id_type', 30)->nullable(); // nid|passport|driving_license|employee_id|student_id|birth_certificate|other
            $table->string('id_number', 100)->nullable();
            $table->string('id_photo_url', 500)->nullable();
            $table->string('photo_url', 500)->nullable();
            $table->string('organization', 150)->nullable();
            $table->boolean('is_allowed')->default(false);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'visitor_code']);
            $table->index(['tenant_id', 'mobile']);
            $table->index(['tenant_id', 'name_en']);
            $table->index(['tenant_id', 'id_number']);
        });

        Schema::create('visitor_meeting_rooms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('location', 200)->nullable();
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->boolean('is_available')->default(true);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_available']);
        });

        Schema::create('visitor_blacklists', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visitor_id')->nullable()->constrained('visitors')->nullOnDelete();
            $table->string('name', 150);
            $table->string('mobile', 40)->nullable();
            $table->string('id_type', 30)->nullable();
            $table->string('id_number', 100)->nullable();
            $table->string('photo_url', 500)->nullable();
            $table->string('reason_type', 40); // previous_misconduct|security_threat|court_order|unauthorized_entry_attempt|verbal_physical_abuse|custom
            $table->text('reason')->nullable();
            $table->date('blacklist_date');
            $table->foreignUuid('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('duration_type', 20)->default('permanent'); // permanent|temporary
            $table->timestampTz('expires_at')->nullable();
            $table->string('status', 20)->default('active'); // active|removed|expired
            $table->foreignUuid('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('removed_at')->nullable();
            $table->text('removal_reason')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'id_number']);
            $table->index(['tenant_id', 'mobile']);
            $table->index(['tenant_id', 'expires_at']);
        });

        Schema::create('visitor_visits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('token_number', 40);
            $table->foreignUuid('visitor_id')->nullable()->constrained('visitors')->nullOnDelete();
            $table->string('visitor_name', 150);
            $table->string('visitor_name_bn', 150)->nullable();
            $table->string('visitor_mobile', 40)->nullable();
            $table->string('visitor_photo_url', 500)->nullable();
            $table->string('visitor_id_type', 30)->nullable();
            $table->string('visitor_id_number', 100)->nullable();
            $table->string('organization', 150)->nullable();
            $table->boolean('is_preregistered')->default(false);
            $table->timestampTz('expected_visit_at')->nullable();
            $table->string('host_type', 20); // student|teacher|admin_staff|principal|department
            $table->uuid('host_id')->nullable();
            $table->foreignUuid('host_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('host_name', 150);
            $table->json('host_details')->nullable();
            $table->foreignUuid('alternate_host_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('relation', 30); // parent_guardian|relative|friend|official|media|unknown
            $table->string('purpose', 30); // personal_visit|official_meeting|interview|delivery|maintenance_work|emergency|custom
            $table->string('custom_purpose', 200)->nullable();
            $table->string('vehicle_number', 60)->nullable();
            $table->json('items_brought')->nullable();
            $table->foreignUuid('entry_gate_id')->nullable()->constrained('security_gates')->nullOnDelete();
            $table->foreignUuid('meeting_room_id')->nullable()->constrained('visitor_meeting_rooms')->nullOnDelete();
            $table->timestampTz('meeting_room_from')->nullable();
            $table->timestampTz('meeting_room_to')->nullable();
            $table->string('waiting_area', 150)->nullable();
            $table->string('status', 20)->default('pre_registered'); // pre_registered|awaiting_host|waiting|approved|active|completed|overstay|denied|cancelled
            $table->timestampTz('entry_time')->nullable();
            $table->timestampTz('exit_time')->nullable();
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->unsignedSmallInteger('visit_duration_limit_minutes')->nullable();
            $table->string('badge_number', 40)->nullable();
            $table->boolean('badge_printed')->default(false);
            $table->unsignedSmallInteger('badge_print_count')->default(0);
            $table->timestampTz('badge_printed_at')->nullable();
            $table->string('badge_color', 20)->nullable();
            $table->boolean('badge_returned')->default(false);
            $table->timestampTz('badge_returned_at')->nullable();
            $table->timestampTz('badge_unreturned_alerted_at')->nullable();
            $table->timestampTz('host_notified_at')->nullable();
            $table->timestampTz('host_responded_at')->nullable();
            $table->string('host_response', 20)->nullable(); // approved|denied|wait|timeout
            $table->text('host_response_note')->nullable();
            $table->timestampTz('timeout_at')->nullable();
            $table->timestampTz('timeout_processed_at')->nullable();
            $table->string('security_decision', 20)->nullable(); // approved|denied
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_notes')->nullable();
            $table->string('verification_result', 20)->nullable(); // allowed|unknown|blacklisted|suspicious
            $table->timestampTz('overstay_reminder_sent_at')->nullable();
            $table->timestampTz('overstay_alert_sent_at')->nullable();
            $table->timestampTz('overstay_exceeded_at')->nullable();
            $table->unsignedSmallInteger('extension_minutes')->nullable();
            $table->text('extension_reason')->nullable();
            $table->string('extension_status', 20)->default('none'); // none|pending|approved|rejected
            $table->timestampTz('extension_requested_at')->nullable();
            $table->foreignUuid('extension_decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('extension_decided_at')->nullable();
            $table->text('extension_note')->nullable();
            $table->text('security_notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'token_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'visitor_id']);
            $table->index(['tenant_id', 'host_user_id']);
            $table->index(['tenant_id', 'entry_time']);
            $table->index(['tenant_id', 'meeting_room_id']);
        });

        Schema::create('visitor_verifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visitor_id')->nullable()->constrained('visitors')->nullOnDelete();
            $table->foreignUuid('visit_id')->nullable()->constrained('visitor_visits')->nullOnDelete();
            $table->string('id_type', 30)->nullable();
            $table->string('id_number', 100)->nullable();
            $table->string('id_photo_url', 500)->nullable();
            $table->boolean('id_valid')->default(false);
            $table->boolean('blacklist_checked')->default(false);
            $table->boolean('blacklist_match')->default(false);
            $table->foreignUuid('blacklist_id')->nullable()->constrained('visitor_blacklists')->nullOnDelete();
            $table->boolean('allowed_list_checked')->default(false);
            $table->boolean('allowed_list_match')->default(false);
            $table->string('result', 20); // allowed|unknown|blacklisted|suspicious
            $table->text('notes')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampTz('id_copy_purged_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'result']);
            $table->index(['tenant_id', 'visitor_id']);
        });

        Schema::create('visitor_badge_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visit_id')->constrained('visitor_visits')->cascadeOnDelete();
            $table->foreignUuid('visitor_id')->nullable()->constrained('visitors')->nullOnDelete();
            $table->string('badge_number', 40);
            $table->string('print_type', 20)->default('first'); // first|reprint
            $table->string('printer_type', 30)->nullable();
            $table->string('badge_size', 30)->nullable();
            $table->string('badge_color', 20)->nullable();
            $table->foreignUuid('printed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('printed_at');
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'visit_id']);
        });

        Schema::create('visitor_overstay_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visit_id')->constrained('visitor_visits')->cascadeOnDelete();
            $table->foreignUuid('visitor_id')->nullable()->constrained('visitors')->nullOnDelete();
            $table->string('event_type', 30); // reminder|limit_reached|exceeded|extension_requested|extension_approved|extension_rejected|badge_unreturned
            $table->text('notes')->nullable();
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'visit_id']);
        });

        Schema::create('visitor_blacklist_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('blacklist_id')->constrained('visitor_blacklists')->cascadeOnDelete();
            $table->foreignUuid('visitor_id')->nullable()->constrained('visitors')->nullOnDelete();
            $table->string('action', 20); // created|removed|expired
            $table->text('reason')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'blacklist_id']);
        });

        Schema::create('visitor_incidents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visitor_id')->nullable()->constrained('visitors')->nullOnDelete();
            $table->foreignUuid('visit_id')->nullable()->constrained('visitor_visits')->nullOnDelete();
            $table->foreignUuid('blacklist_id')->nullable()->constrained('visitor_blacklists')->nullOnDelete();
            $table->string('incident_type', 40); // blacklist_arrival|id_mismatch|suspicious_id|host_denied|other
            $table->string('title', 150)->nullable();
            $table->text('description')->nullable();
            $table->timestampTz('occurred_at');
            $table->foreignUuid('gate_id')->nullable()->constrained('security_gates')->nullOnDelete();
            $table->foreignUuid('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('open'); // open|reviewing|resolved|closed
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'incident_type']);
            $table->index(['tenant_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_incidents');
        Schema::dropIfExists('visitor_blacklist_histories');
        Schema::dropIfExists('visitor_overstay_logs');
        Schema::dropIfExists('visitor_badge_logs');
        Schema::dropIfExists('visitor_verifications');
        Schema::dropIfExists('visitor_visits');
        Schema::dropIfExists('visitor_blacklists');
        Schema::dropIfExists('visitor_meeting_rooms');
        Schema::dropIfExists('visitors');
        Schema::dropIfExists('visitor_settings');
    }
};
