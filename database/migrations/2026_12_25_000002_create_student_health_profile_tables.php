<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_health_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('blood_group', 10)->nullable();
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->decimal('weight_kg', 5, 1)->nullable();
            $table->decimal('bmi', 4, 1)->nullable();
            $table->string('bmi_status', 20)->nullable();
            $table->string('general_health_status', 30)->default('healthy');
            $table->string('health_category', 40)->default('normal');
            $table->string('primary_physician_name', 150)->nullable();
            $table->string('primary_physician_phone', 30)->nullable();
            $table->string('primary_physician_specialty', 150)->nullable();
            $table->string('primary_physician_hospital', 150)->nullable();
            $table->string('health_insurance_provider', 150)->nullable();
            $table->string('health_insurance_policy_number', 100)->nullable();
            $table->date('health_insurance_expiry_date')->nullable();
            $table->text('health_insurance_coverage')->nullable();
            $table->boolean('organ_donor')->default(false);
            $table->string('organ_donor_consent_by', 150)->nullable();
            $table->timestampTz('organ_donor_consent_at')->nullable();
            $table->text('emergency_medical_info')->nullable();
            $table->string('preferred_hospital', 200)->nullable();
            $table->text('special_instructions')->nullable();
            $table->text('current_medications')->nullable();
            $table->text('chronic_conditions_summary')->nullable();
            $table->string('qr_token', 80)->unique();
            $table->timestampTz('qr_generated_at')->nullable();
            $table->unsignedInteger('qr_scanned_count')->default(0);
            $table->timestampTz('last_qr_scanned_at')->nullable();
            $table->date('last_measurement_date')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'health_category']);
            $table->index(['tenant_id', 'general_health_status']);
            $table->index(['tenant_id', 'student_id']);
        });

        Schema::create('health_condition_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('medical_condition_id')->constrained('medical_conditions')->cascadeOnDelete();
            $table->string('share_target_type', 30)->default('teacher');
            $table->foreignUuid('shared_with_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('shared_with_name', 150)->nullable();
            $table->string('shared_with_role', 100)->nullable();
            $table->string('permission_level', 30)->default('view');
            $table->boolean('can_view_action_plan')->default(true);
            $table->boolean('can_view_medication')->default(true);
            $table->boolean('can_view_emergency')->default(true);
            $table->text('notes')->nullable();
            $table->foreignUuid('shared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('shared_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignUuid('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('revoke_reason')->nullable();
            $table->boolean('is_active')->default(true);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'student_id']);
            $table->index(['tenant_id', 'medical_condition_id']);
            $table->index(['tenant_id', 'shared_with_user_id']);
            $table->index(['tenant_id', 'share_target_type', 'is_active']);
        });

        Schema::create('health_vaccination_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('campaign_code', 50);
            $table->string('name', 200);
            $table->string('campaign_type', 40)->default('mass_vaccination');
            $table->text('description')->nullable();
            $table->json('vaccine_names')->nullable();
            $table->string('target_group', 30)->default('all_students');
            $table->json('target_class_ids')->nullable();
            $table->string('target_gender', 20)->nullable();
            $table->json('target_criteria')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('venue', 200)->nullable();
            $table->string('organizer_type', 30)->default('school');
            $table->string('organizer_name', 150)->nullable();
            $table->string('service_provider_name', 200)->nullable();
            $table->string('provider_doctor_name', 150)->nullable();
            $table->string('provider_doctor_qualification', 150)->nullable();
            $table->json('required_equipment')->nullable();
            $table->json('required_medicines')->nullable();
            $table->boolean('consent_required')->default(false);
            $table->decimal('budget_estimate', 12, 2)->nullable();
            $table->string('campaign_status', 30)->default('planned');
            $table->string('verification_status', 20)->default('pending');
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'campaign_code']);
            $table->index(['tenant_id', 'campaign_type']);
            $table->index(['tenant_id', 'campaign_status']);
            $table->index(['tenant_id', 'start_date']);
        });

        Schema::create('health_checkup_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('schedule_code', 50);
            $table->string('title', 200);
            $table->string('checkup_type', 40);
            $table->date('schedule_date');
            $table->date('end_date')->nullable();
            $table->foreignUuid('school_class_id')->nullable()->constrained('school_classes')->nullOnDelete();
            $table->foreignUuid('school_section_id')->nullable()->constrained('school_sections')->nullOnDelete();
            $table->string('target_scope', 30)->default('class');
            $table->json('target_student_ids')->nullable();
            $table->string('examiner_name', 150)->nullable();
            $table->foreignUuid('examiner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('venue', 200)->nullable();
            $table->boolean('consent_required')->default(false);
            $table->string('status', 20)->default('scheduled');
            $table->text('instructions')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'schedule_code']);
            $table->index(['tenant_id', 'checkup_type']);
            $table->index(['tenant_id', 'schedule_date']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('health_growth_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->string('alert_type', 40);
            $table->string('severity', 20)->default('medium');
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->date('measurement_date')->nullable();
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->decimal('weight_kg', 5, 1)->nullable();
            $table->decimal('bmi', 4, 1)->nullable();
            $table->string('bmi_status', 20)->nullable();
            $table->decimal('baseline_value', 8, 2)->nullable();
            $table->decimal('current_value', 8, 2)->nullable();
            $table->decimal('change_percent', 6, 2)->nullable();
            $table->string('status', 20)->default('open');
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestampTz('notified_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'student_id']);
            $table->index(['tenant_id', 'alert_type']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('health_growth_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->string('report_type', 30)->default('growth_report');
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->decimal('weight_kg', 5, 1)->nullable();
            $table->decimal('bmi', 4, 1)->nullable();
            $table->string('bmi_status', 20)->nullable();
            $table->decimal('percentile_height', 5, 2)->nullable();
            $table->decimal('percentile_weight', 5, 2)->nullable();
            $table->decimal('percentile_bmi', 5, 2)->nullable();
            $table->text('growth_summary')->nullable();
            $table->text('recommendations')->nullable();
            $table->json('report_payload')->nullable();
            $table->boolean('sent_to_parent')->default(false);
            $table->timestampTz('parent_notified_at')->nullable();
            $table->json('notification_result')->nullable();
            $table->foreignUuid('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'student_id']);
            $table->index(['tenant_id', 'report_type']);
        });

        Schema::table('student_health_records', function (Blueprint $table) {
            $table->string('measured_by_name', 150)->nullable();
            $table->string('measurement_frequency', 30)->nullable();
        });

        Schema::table('vaccination_records', function (Blueprint $table) {
            $table->string('vaccine_code', 50)->nullable();
            $table->string('brand_name', 150)->nullable();
            $table->string('given_by_type', 30)->nullable();
            $table->string('given_by_name', 150)->nullable();
            $table->string('location_type', 30)->nullable();
            $table->string('location_name', 150)->nullable();
            $table->string('batch_number', 80)->nullable();
            $table->boolean('verified')->default(false);
            $table->uuid('verified_by')->nullable();
            $table->string('verified_by_name', 150)->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->foreignUuid('campaign_id')->nullable()->constrained('health_vaccination_campaigns')->nullOnDelete();
            $table->timestampTz('reminder_sent_at')->nullable();
            $table->json('reminder_result')->nullable();

            $table->index(['tenant_id', 'vaccine_code']);
            $table->index(['tenant_id', 'campaign_id']);
            $table->index(['tenant_id', 'verified']);
        });

        Schema::table('allergies', function (Blueprint $table) {
            $table->string('allergen_category', 50)->nullable();
            $table->string('allergen_subtype', 100)->nullable();
            $table->string('reaction_type', 30)->nullable();
            $table->text('symptoms')->nullable();
            $table->json('actions')->nullable();
            $table->boolean('antihistamine_available')->default(false);
            $table->boolean('epinephrine_required')->default(false);
            $table->boolean('epipen_available')->default(false);
            $table->string('epipen_location', 150)->nullable();
            $table->date('last_reaction_date')->nullable();
            $table->text('document_url')->nullable();

            $table->index(['tenant_id', 'allergen_category']);
            $table->index(['tenant_id', 'reaction_type']);
        });

        Schema::table('medical_conditions', function (Blueprint $table) {
            $table->string('condition_key', 60)->nullable();
            $table->string('severity', 20)->nullable();
            $table->text('triggers')->nullable();
            $table->text('action_plan')->nullable();
            $table->text('action_plan_document_url')->nullable();
            $table->json('details')->nullable();
            $table->boolean('share_with_teacher')->default(false);
            $table->boolean('share_with_canteen')->default(false);

            $table->index(['tenant_id', 'condition_key']);
            $table->index(['tenant_id', 'severity']);
        });

        Schema::table('health_checkups', function (Blueprint $table) {
            $table->foreignUuid('schedule_id')->nullable()->constrained('health_checkup_schedules')->nullOnDelete();
            $table->string('status', 20)->default('done');
            $table->string('findings_level', 30)->nullable();
            $table->boolean('referral_required')->default(false);
            $table->boolean('parent_notified')->default(false);
            $table->timestampTz('parent_notified_at')->nullable();
            $table->json('notification_result')->nullable();
            $table->text('status_reason')->nullable();
            $table->boolean('consent_required')->default(false);
            $table->boolean('consent_given')->default(false);
            $table->string('consent_by', 150)->nullable();
            $table->timestampTz('consent_at')->nullable();
            $table->foreignUuid('examiner_id')->nullable()->constrained('users')->nullOnDelete();

            $table->index(['tenant_id', 'schedule_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'findings_level']);
        });
    }

    public function down(): void
    {
        Schema::table('health_checkups', function (Blueprint $table) {
            $table->dropConstrainedForeignId('schedule_id');
            $table->dropConstrainedForeignId('examiner_id');
            $table->dropColumn([
                'status',
                'findings_level',
                'referral_required',
                'parent_notified',
                'parent_notified_at',
                'notification_result',
                'status_reason',
                'consent_required',
                'consent_given',
                'consent_by',
                'consent_at',
            ]);
        });

        Schema::table('medical_conditions', function (Blueprint $table) {
            $table->dropColumn([
                'condition_key',
                'severity',
                'triggers',
                'action_plan',
                'action_plan_document_url',
                'details',
                'share_with_teacher',
                'share_with_canteen',
            ]);
        });

        Schema::table('allergies', function (Blueprint $table) {
            $table->dropColumn([
                'allergen_category',
                'allergen_subtype',
                'reaction_type',
                'symptoms',
                'actions',
                'antihistamine_available',
                'epinephrine_required',
                'epipen_available',
                'epipen_location',
                'last_reaction_date',
                'document_url',
            ]);
        });

        Schema::table('vaccination_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('campaign_id');
            $table->dropColumn([
                'vaccine_code',
                'brand_name',
                'given_by_type',
                'given_by_name',
                'location_type',
                'location_name',
                'batch_number',
                'verified',
                'verified_by',
                'verified_by_name',
                'verified_at',
                'reminder_sent_at',
                'reminder_result',
            ]);
        });

        Schema::table('student_health_records', function (Blueprint $table) {
            $table->dropColumn(['measured_by_name', 'measurement_frequency']);
        });

        Schema::dropIfExists('health_growth_reports');
        Schema::dropIfExists('health_growth_alerts');
        Schema::dropIfExists('health_checkup_schedules');
        Schema::dropIfExists('health_vaccination_campaigns');
        Schema::dropIfExists('health_condition_shares');
        Schema::dropIfExists('student_health_profiles');
    }
};
