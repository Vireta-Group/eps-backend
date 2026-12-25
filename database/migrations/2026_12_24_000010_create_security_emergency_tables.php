<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emergency_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name', 100);
            $table->string('name_bn', 150)->nullable();
            $table->string('icon', 20)->nullable();
            $table->string('color_code', 20)->default('#DC2626');
            $table->string('alert_sound', 150)->nullable();
            $table->uuid('default_protocol_id')->nullable();
            $table->text('notification_template')->nullable();
            $table->unsignedTinyInteger('escalation_level')->default(1);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('emergency_protocols', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('emergency_type_id')->nullable()->constrained('emergency_types')->nullOnDelete();
            $table->string('protocol_code', 40);
            $table->string('name', 150);
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 20)->default('draft'); // draft|published|archived
            $table->text('trigger_conditions')->nullable();
            $table->text('immediate_actions')->nullable();
            $table->json('steps')->nullable(); // [{step, instruction}]
            $table->json('responsible_persons')->nullable(); // {incident_commander, floor_wardens, first_aid_team, communication_team, security_team}
            $table->json('communication_chain')->nullable(); // [{order, notify_role, contact_name, method, timeline}]
            $table->json('assembly_points')->nullable(); // [{name, location, map_url, instructions}]
            $table->json('evacuation_routes')->nullable(); // [{name, route, map_url, notes}]
            $table->json('resource_locations')->nullable(); // [{resource, location, quantity, notes}]
            $table->json('external_contacts')->nullable(); // [{service, contact_name, phone, address}]
            $table->text('recovery_procedures')->nullable();
            $table->text('post_incident_reporting')->nullable();
            $table->date('last_reviewed_date')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('published_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'protocol_code']);
            $table->index(['tenant_id', 'emergency_type_id']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('emergency_protocol_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('protocol_id')->constrained('emergency_protocols')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('snapshot')->nullable();
            $table->text('change_summary')->nullable();
            $table->foreignUuid('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('archived_at');
            $table->timestampsTz();

            $table->unique(['protocol_id', 'version']);
            $table->index(['tenant_id', 'protocol_id']);
        });

        Schema::create('emergency_protocol_acknowledgements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('protocol_id')->constrained('emergency_protocols')->cascadeOnDelete();
            $table->unsignedInteger('protocol_version')->default(1);
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('acknowledged_at');
            $table->string('ip_address', 60)->nullable();
            $table->timestampsTz();

            $table->unique(['protocol_id', 'user_id', 'protocol_version'], 'emergency_protocol_ack_unique');
            $table->index(['tenant_id', 'protocol_id']);
        });

        Schema::create('emergency_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('alert_code', 40);
            $table->foreignUuid('emergency_type_id')->nullable()->constrained('emergency_types')->nullOnDelete();
            $table->string('emergency_type_code', 50)->nullable();
            $table->string('emergency_type_name', 150);
            $table->string('color_code', 20)->nullable();
            $table->string('alert_sound', 150)->nullable();
            $table->unsignedTinyInteger('escalation_level')->default(1);
            $table->foreignUuid('protocol_id')->nullable()->constrained('emergency_protocols')->nullOnDelete();
            $table->string('title', 200)->nullable();
            $table->string('location', 200)->nullable();
            $table->text('instructions')->nullable();
            $table->json('emergency_contact_numbers')->nullable(); // [{name, phone}]
            $table->string('assembly_point', 250)->nullable();
            $table->string('update_link', 500)->nullable();
            $table->json('channels')->nullable(); // [app_push, sms, pa_system, digital_signage, email, whatsapp]
            $table->boolean('pa_system_enabled')->default(false);
            $table->boolean('digital_signage_enabled')->default(false);
            $table->text('digital_signage_message')->nullable();
            $table->string('target_type', 30)->default('all'); // all|staff|building|security_team|first_responders|custom
            $table->string('target_label', 150)->nullable();
            $table->string('target_building', 150)->nullable();
            $table->json('target_user_ids')->nullable();
            $table->unsignedInteger('target_count')->default(0);
            $table->string('status', 20)->default('active'); // active|all_clear|cancelled
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('issued_at');
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignUuid('all_clear_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('all_clear_at')->nullable();
            $table->text('all_clear_message')->nullable();
            $table->timestampTz('last_update_at')->nullable();
            $table->timestampTz('followup_reminder_sent_at')->nullable();
            $table->unsignedInteger('notified_count')->default(0);
            $table->json('notification_result')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'alert_code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'issued_at']);
        });

        Schema::create('emergency_alert_acknowledgements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alert_id')->constrained('emergency_alerts')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('safe'); // safe|need_help
            $table->text('message')->nullable();
            $table->string('location', 200)->nullable();
            $table->timestampTz('acknowledged_at');
            $table->timestampsTz();

            $table->unique(['alert_id', 'user_id']);
            $table->index(['tenant_id', 'alert_id']);
        });

        Schema::create('emergency_alert_updates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alert_id')->constrained('emergency_alerts')->cascadeOnDelete();
            $table->string('update_type', 30); // status_update|all_clear|cancelled|ack_followup
            $table->text('message');
            $table->json('channels')->nullable();
            $table->foreignUuid('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'alert_id']);
        });

        Schema::create('emergency_contact_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('category', 20); // internal|external|management
            $table->string('contact_type', 50)->nullable();
            $table->string('name', 150);
            $table->string('designation', 150)->nullable();
            $table->string('organization', 150)->nullable();
            $table->string('primary_phone', 40);
            $table->string('secondary_phone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->text('address')->nullable();
            $table->string('response_time', 100)->nullable();
            $table->string('availability', 30)->default('24_7'); // 24_7|office_hours|custom
            $table->string('backup_contact_name', 150)->nullable();
            $table->string('backup_contact_phone', 40)->nullable();
            $table->date('last_updated_date')->nullable();
            $table->timestampTz('last_reminder_sent_at')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'category']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('emergency_speed_dials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('emergency_contact_entries')->cascadeOnDelete();
            $table->string('label', 100)->nullable();
            $table->unsignedSmallInteger('dial_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'contact_id']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('emergency_contact_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('emergency_contact_entries')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('called_at');
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'contact_id']);
            $table->index(['tenant_id', 'called_at']);
        });

        Schema::create('emergency_drills', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('drill_code', 40);
            $table->string('drill_type', 40); // fire|earthquake|security_lockdown|medical|evacuation|combined
            $table->string('title', 150)->nullable();
            $table->timestampTz('scheduled_at');
            $table->boolean('is_announced')->default(true);
            $table->foreignUuid('coordinator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('coordinator_name', 150)->nullable();
            $table->json('observers')->nullable();
            $table->unsignedSmallInteger('expected_duration_minutes')->nullable();
            $table->json('participating_groups')->nullable();
            $table->string('location', 200)->nullable();
            $table->string('status', 20)->default('scheduled'); // scheduled|in_progress|completed|cancelled
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->unsignedInteger('actual_duration_minutes')->nullable();
            $table->unsignedInteger('evacuation_time_seconds')->nullable();
            $table->unsignedInteger('assembly_completion_time_seconds')->nullable();
            $table->unsignedInteger('all_clear_signal_time_seconds')->nullable();
            $table->decimal('headcount_accuracy_percent', 5, 2)->nullable();
            $table->timestampTz('reminder_sent_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'drill_code']);
            $table->index(['tenant_id', 'drill_type']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'scheduled_at']);
        });

        Schema::create('emergency_drill_evaluations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('drill_id')->unique()->constrained('emergency_drills')->cascadeOnDelete();
            $table->unsignedTinyInteger('overall_rating')->default(3); // 1-5
            $table->unsignedInteger('target_evacuation_time_seconds')->nullable();
            $table->unsignedInteger('evacuation_time_vs_target_seconds')->nullable();
            $table->json('issues_observed')->nullable();
            $table->decimal('protocol_compliance_percent', 5, 2)->nullable();
            $table->text('areas_of_improvement')->nullable();
            $table->text('recommendations')->nullable();
            $table->foreignUuid('evaluated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('evaluated_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'drill_id']);
        });

        Schema::create('emergency_drill_action_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('drill_id')->constrained('emergency_drills')->cascadeOnDelete();
            $table->foreignUuid('evaluation_id')->nullable()->constrained('emergency_drill_evaluations')->nullOnDelete();
            $table->text('action_item');
            $table->string('responsible_person', 150)->nullable();
            $table->foreignUuid('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('deadline')->nullable();
            $table->string('status', 20)->default('pending'); // pending|in_progress|completed
            $table->timestampTz('completed_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'drill_id']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('emergency_drill_certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('drill_id')->nullable()->constrained('emergency_drills')->nullOnDelete();
            $table->string('certificate_number', 60);
            $table->string('certificate_type', 30); // drill_completion|annual_compliance
            $table->unsignedSmallInteger('year');
            $table->string('title', 200)->nullable();
            $table->string('recipient_name', 150)->nullable();
            $table->json('payload')->nullable();
            $table->timestampTz('issued_at');
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'certificate_number']);
            $table->index(['tenant_id', 'year', 'certificate_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emergency_drill_certificates');
        Schema::dropIfExists('emergency_drill_action_items');
        Schema::dropIfExists('emergency_drill_evaluations');
        Schema::dropIfExists('emergency_drills');
        Schema::dropIfExists('emergency_contact_calls');
        Schema::dropIfExists('emergency_speed_dials');
        Schema::dropIfExists('emergency_contact_entries');
        Schema::dropIfExists('emergency_alert_updates');
        Schema::dropIfExists('emergency_alert_acknowledgements');
        Schema::dropIfExists('emergency_alerts');
        Schema::dropIfExists('emergency_protocol_acknowledgements');
        Schema::dropIfExists('emergency_protocol_versions');
        Schema::dropIfExists('emergency_protocols');
        Schema::dropIfExists('emergency_types');
    }
};
