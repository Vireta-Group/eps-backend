<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('campaign_code', 50);
            $table->string('name', 200);
            $table->string('campaign_type', 40);
            $table->text('description')->nullable();
            $table->string('organizer_type', 30)->default('school');
            $table->string('organizer_name', 200)->nullable();
            $table->date('campaign_date');
            $table->string('start_time', 5)->nullable();
            $table->string('end_time', 5)->nullable();
            $table->string('venue', 200)->nullable();
            $table->string('target_group', 30)->default('all_students');
            $table->json('target_class_ids')->nullable();
            $table->string('target_gender', 20)->nullable();
            $table->json('target_criteria')->nullable();
            $table->unsignedInteger('expected_participants')->nullable();
            $table->string('doctor_name', 150)->nullable();
            $table->string('doctor_qualification', 200)->nullable();
            $table->string('health_worker_name', 150)->nullable();
            $table->string('service_organization', 200)->nullable();
            $table->json('required_equipment')->nullable();
            $table->json('required_medicines')->nullable();
            $table->boolean('consent_required')->default(false);
            $table->decimal('budget_estimate', 12, 2)->nullable();
            $table->text('risks')->nullable();
            $table->text('benefits')->nullable();
            $table->text('consent_description')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestampTz('submitted_at')->nullable();
            $table->foreignUuid('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('rejected_at')->nullable();
            $table->foreignUuid('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('rejection_reason')->nullable();
            $table->timestampTz('announcement_sent_at')->nullable();
            $table->json('announcement_result')->nullable();
            $table->timestampTz('reminder_7d_sent_at')->nullable();
            $table->timestampTz('reminder_1d_sent_at')->nullable();
            $table->timestampTz('reminder_morning_sent_at')->nullable();
            $table->json('reminder_log')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'campaign_code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'campaign_date']);
            $table->index(['tenant_id', 'campaign_type']);
        });

        Schema::create('health_campaign_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('health_campaigns')->cascadeOnDelete();
            $table->string('action', 20);
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 150)->nullable();
            $table->text('comments')->nullable();
            $table->timestampTz('acted_at');
            $table->timestampsTz();

            $table->index(['tenant_id', 'campaign_id']);
            $table->index(['tenant_id', 'action']);
        });

        Schema::create('health_campaign_checklist_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('health_campaigns')->cascadeOnDelete();
            $table->string('item_key', 60);
            $table->string('label', 150);
            $table->boolean('is_completed')->default(false);
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('completed_at')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestampsTz();

            $table->unique(['campaign_id', 'item_key']);
            $table->index(['tenant_id', 'campaign_id']);
        });

        Schema::create('health_campaign_participants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('health_campaigns')->cascadeOnDelete();
            $table->string('participant_type', 20)->default('student');
            $table->uuid('participant_id')->nullable();
            $table->string('participant_code', 60);
            $table->string('participant_name', 150);
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 100)->nullable();
            $table->string('roll_number', 30)->nullable();
            $table->string('gender', 20)->nullable();
            $table->string('department', 100)->nullable();
            $table->string('designation', 100)->nullable();
            $table->string('mobile', 30)->nullable();
            $table->string('guardian_name', 150)->nullable();
            $table->string('guardian_mobile', 30)->nullable();
            $table->string('consent_status', 20)->default('pending');
            $table->string('participation_status', 20)->default('scheduled');
            $table->string('batch_group', 50)->nullable();
            $table->string('scheduled_time', 5)->nullable();
            $table->unsignedInteger('token_number')->nullable();
            $table->string('token_code', 60)->nullable();
            $table->string('check_in_method', 20)->nullable();
            $table->timestampTz('checked_in_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('parent_notified_at')->nullable();
            $table->json('notification_result')->nullable();
            $table->text('excluded_reason')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['campaign_id', 'participant_code']);
            $table->unique(['campaign_id', 'token_code']);
            $table->index(['tenant_id', 'campaign_id']);
            $table->index(['tenant_id', 'participant_type', 'participant_id']);
            $table->index(['tenant_id', 'consent_status']);
            $table->index(['tenant_id', 'participation_status']);
            $table->index(['campaign_id', 'token_number']);
        });

        Schema::create('health_campaign_consents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('health_campaigns')->cascadeOnDelete();
            $table->foreignUuid('participant_id')->constrained('health_campaign_participants')->cascadeOnDelete();
            $table->string('consent_status', 20)->default('pending');
            $table->string('consent_method', 20)->nullable();
            $table->string('parent_name', 150)->nullable();
            $table->string('parent_signature', 200)->nullable();
            $table->date('consent_date')->nullable();
            $table->text('form_file_url')->nullable();
            $table->timestampTz('responded_at')->nullable();
            $table->foreignUuid('responded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('response_channel', 30)->nullable();
            $table->timestampTz('last_reminder_sent_at')->nullable();
            $table->unsignedInteger('reminder_count')->default(0);
            $table->json('reminder_result')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['campaign_id', 'participant_id']);
            $table->index(['tenant_id', 'campaign_id']);
            $table->index(['tenant_id', 'consent_status']);
        });

        Schema::create('health_campaign_results', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('health_campaigns')->cascadeOnDelete();
            $table->foreignUuid('participant_id')->constrained('health_campaign_participants')->cascadeOnDelete();
            $table->foreignUuid('student_id')->nullable()->constrained()->nullOnDelete();
            $table->string('service_type', 40)->nullable();
            $table->string('service_received', 200)->nullable();
            $table->string('vaccine_name', 150)->nullable();
            $table->string('dose_number', 30)->nullable();
            $table->string('batch_number', 80)->nullable();
            $table->date('vaccine_expiry_date')->nullable();
            $table->string('checkup_type', 80)->nullable();
            $table->string('test_performed', 150)->nullable();
            $table->string('visual_acuity_right', 30)->nullable();
            $table->string('visual_acuity_left', 30)->nullable();
            $table->string('color_vision', 50)->nullable();
            $table->string('dental_cavity', 50)->nullable();
            $table->string('dental_alignment', 50)->nullable();
            $table->string('gum_health', 50)->nullable();
            $table->string('blood_group', 10)->nullable();
            $table->decimal('hemoglobin', 4, 1)->nullable();
            $table->decimal('blood_sugar', 6, 1)->nullable();
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->decimal('weight_kg', 5, 1)->nullable();
            $table->decimal('bmi', 4, 1)->nullable();
            $table->string('bmi_status', 20)->nullable();
            $table->json('measurements')->nullable();
            $table->string('findings_status', 30)->default('normal');
            $table->text('findings_details')->nullable();
            $table->text('notes')->nullable();
            $table->string('action_required', 30)->default('none');
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recorded_by_name', 150)->nullable();
            $table->timestampTz('recorded_at')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['campaign_id', 'participant_id']);
            $table->index(['tenant_id', 'campaign_id']);
            $table->index(['tenant_id', 'student_id']);
            $table->index(['tenant_id', 'findings_status']);
            $table->index(['tenant_id', 'service_type']);
        });

        Schema::create('health_campaign_followups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('health_campaigns')->cascadeOnDelete();
            $table->foreignUuid('participant_id')->nullable()->constrained('health_campaign_participants')->nullOnDelete();
            $table->foreignUuid('result_id')->nullable()->constrained('health_campaign_results')->nullOnDelete();
            $table->foreignUuid('student_id')->nullable()->constrained()->nullOnDelete();
            $table->string('student_name', 150)->nullable();
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 100)->nullable();
            $table->string('roll_number', 30)->nullable();
            $table->string('guardian_name', 150)->nullable();
            $table->string('guardian_mobile', 30)->nullable();
            $table->string('followup_type', 40);
            $table->string('priority', 20)->default('routine');
            $table->string('trigger_reason', 40)->default('manual');
            $table->text('description')->nullable();
            $table->foreignUuid('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('assigned_to_name', 150)->nullable();
            $table->date('due_date')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('outcome')->nullable();
            $table->timestampTz('outcome_recorded_at')->nullable();
            $table->foreignUuid('outcome_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('parent_notified_at')->nullable();
            $table->json('notification_result')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'campaign_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'priority']);
            $table->index(['tenant_id', 'due_date']);
            $table->index(['tenant_id', 'student_id']);
            $table->index(['campaign_id', 'participant_id', 'trigger_reason'], 'hcf_campaign_participant_reason_idx');
        });

        Schema::create('health_campaign_certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('health_campaigns')->cascadeOnDelete();
            $table->foreignUuid('participant_id')->constrained('health_campaign_participants')->cascadeOnDelete();
            $table->foreignUuid('result_id')->nullable()->constrained('health_campaign_results')->nullOnDelete();
            $table->foreignUuid('student_id')->nullable()->constrained()->nullOnDelete();
            $table->string('certificate_code', 50);
            $table->string('recipient_name', 150);
            $table->string('recipient_type', 20)->default('student');
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 100)->nullable();
            $table->string('roll_number', 30)->nullable();
            $table->string('campaign_name', 200);
            $table->string('campaign_type', 40)->nullable();
            $table->string('service_received', 200)->nullable();
            $table->text('result_summary')->nullable();
            $table->string('findings_status', 30)->nullable();
            $table->date('campaign_date')->nullable();
            $table->string('doctor_name', 150)->nullable();
            $table->string('authority_name', 150)->nullable();
            $table->string('authority_designation', 150)->nullable();
            $table->string('authority_signature', 200)->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('issued_by_name', 150)->nullable();
            $table->timestampTz('sent_to_parent_at')->nullable();
            $table->json('notification_result')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'certificate_code']);
            $table->unique(['campaign_id', 'participant_id']);
            $table->index(['tenant_id', 'campaign_id']);
            $table->index(['tenant_id', 'student_id']);
        });

        Schema::create('health_campaign_parent_communications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('health_campaigns')->cascadeOnDelete();
            $table->foreignUuid('participant_id')->constrained('health_campaign_participants')->cascadeOnDelete();
            $table->foreignUuid('result_id')->nullable()->constrained('health_campaign_results')->nullOnDelete();
            $table->foreignUuid('followup_id')->nullable()->constrained('health_campaign_followups')->nullOnDelete();
            $table->foreignUuid('student_id')->nullable()->constrained()->nullOnDelete();
            $table->string('letter_type', 40)->default('abnormal_result_letter');
            $table->string('letter_number', 60)->nullable();
            $table->string('parent_name', 150)->nullable();
            $table->string('student_name', 150)->nullable();
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 100)->nullable();
            $table->text('findings_summary')->nullable();
            $table->text('recommended_action')->nullable();
            $table->text('doctor_suggestion')->nullable();
            $table->json('letter_payload')->nullable();
            $table->timestampTz('letter_generated_at')->nullable();
            $table->timestampTz('notified_at')->nullable();
            $table->json('notification_result')->nullable();
            $table->string('response_status', 20)->default('pending');
            $table->text('response_notes')->nullable();
            $table->timestampTz('responded_at')->nullable();
            $table->foreignUuid('responded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('meeting_scheduled_at')->nullable();
            $table->text('meeting_notes')->nullable();
            $table->foreignUuid('meeting_scheduled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['campaign_id', 'participant_id']);
            $table->index(['tenant_id', 'campaign_id']);
            $table->index(['tenant_id', 'response_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_campaign_parent_communications');
        Schema::dropIfExists('health_campaign_certificates');
        Schema::dropIfExists('health_campaign_followups');
        Schema::dropIfExists('health_campaign_results');
        Schema::dropIfExists('health_campaign_consents');
        Schema::dropIfExists('health_campaign_participants');
        Schema::dropIfExists('health_campaign_checklist_items');
        Schema::dropIfExists('health_campaign_approvals');
        Schema::dropIfExists('health_campaigns');
    }
};
