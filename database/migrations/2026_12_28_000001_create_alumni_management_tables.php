<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 19 Phase 1 - Alumni Database:
     * Graduate records, professional profile, career history, location tracking,
     * contact information + verification, update history, batches and communication,
     * mass update campaigns, annual verification campaigns and profile completion.
     */
    public function up(): void
    {
        // ===== Batches (graduation year groups) =====
        Schema::create('alumni_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('graduation_year');
            $table->string('name', 150);
            $table->string('name_format', 30)->default('class_of');
            $table->text('description')->nullable();
            $table->uuid('representative_alumni_id')->nullable();
            $table->string('representative_name', 150)->nullable();
            $table->string('representative_mobile', 50)->nullable();
            $table->string('representative_email', 150)->nullable();
            $table->timestampTz('representative_assigned_at')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'graduation_year']);
            $table->index(['tenant_id', 'name']);
        });

        // ===== Alumni master record (lifetime ID + school record snapshot) =====
        Schema::create('alumni', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('branch_id')->nullable();
            $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->foreignUuid('batch_id')->nullable()->constrained('alumni_batches')->nullOnDelete();
            $table->foreignUuid('transfer_certificate_id')->nullable()->constrained('transfer_certificates')->nullOnDelete();
            $table->string('school_student_id', 100);
            $table->string('alumni_id', 40);
            $table->string('full_name_en', 200);
            $table->string('full_name_bn', 200)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 20)->nullable();
            $table->string('blood_group', 20)->nullable();
            $table->string('photo_url', 2048)->nullable();
            $table->unsignedSmallInteger('admission_year')->nullable();
            $table->unsignedSmallInteger('graduation_year')->nullable();
            $table->uuid('last_class_id')->nullable();
            $table->string('last_class_name', 150)->nullable();
            $table->uuid('last_section_id')->nullable();
            $table->string('last_section_name', 120)->nullable();
            $table->decimal('final_gpa', 4, 2)->nullable();
            $table->string('final_grade', 30)->nullable();
            $table->text('result_summary')->nullable();
            $table->text('awards_achievements')->nullable();
            $table->text('co_curricular_activities')->nullable();
            $table->json('school_record')->nullable();
            $table->json('parent_reference')->nullable();
            $table->string('source', 30)->default('tc');
            $table->string('status', 20)->default('active');
            $table->date('deceased_at')->nullable();
            $table->text('deceased_remarks')->nullable();
            $table->string('location_privacy', 20)->default('alumni_only');
            $table->unsignedSmallInteger('profile_completion_percent')->default(0);
            $table->string('profile_completion_label', 30)->default('incomplete');
            $table->boolean('is_profile_complete')->default(false);
            $table->boolean('badge_awarded')->default(false);
            $table->timestampTz('badge_awarded_at')->nullable();
            $table->timestampTz('profile_reminder_sent_at')->nullable();
            $table->unsignedInteger('profile_reminder_count')->default(0);
            $table->timestampTz('contact_verified_at')->nullable();
            $table->timestampTz('email_verified_at')->nullable();
            $table->timestampTz('mobile_verified_at')->nullable();
            $table->timestampTz('last_verification_at')->nullable();
            $table->unsignedSmallInteger('annual_verification_year')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'alumni_id']);
            $table->unique(['tenant_id', 'student_id']);
            $table->unique(['tenant_id', 'school_student_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'graduation_year']);
            $table->index(['tenant_id', 'batch_id']);
            $table->index(['tenant_id', 'profile_completion_percent']);
            $table->index(['tenant_id', 'graduation_year', 'status']);
        });

        // ===== Current job / professional status + higher education + skills =====
        Schema::create('alumni_professional_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->unique()->constrained('alumni')->cascadeOnDelete();
            $table->string('employment_status', 30)->nullable();
            $table->string('current_organization', 200)->nullable();
            $table->string('current_designation', 200)->nullable();
            $table->string('industry', 40)->nullable();
            $table->string('industry_custom', 150)->nullable();
            $table->string('department_division', 150)->nullable();
            $table->date('job_start_date')->nullable();
            $table->string('work_city', 120)->nullable();
            $table->string('work_country', 120)->nullable();
            $table->string('work_email', 150)->nullable();
            $table->string('linkedin_url', 500)->nullable();
            $table->string('higher_ed_institution', 200)->nullable();
            $table->string('higher_ed_program', 200)->nullable();
            $table->string('higher_ed_degree', 120)->nullable();
            $table->unsignedSmallInteger('higher_ed_expected_graduation_year')->nullable();
            $table->string('higher_ed_location', 180)->nullable();
            $table->json('professional_skills')->nullable();
            $table->json('expertise_areas')->nullable();
            $table->json('languages_known')->nullable();
            $table->json('certifications')->nullable();
            $table->json('publications')->nullable();
            $table->json('patents')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'employment_status']);
            $table->index(['tenant_id', 'industry']);
        });

        // ===== Career history timeline (multiple job entries) =====
        Schema::create('alumni_career_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('organization', 200);
            $table->string('designation', 200);
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->boolean('is_current')->default(false);
            $table->string('location', 180)->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'alumni_id', 'start_date']);
        });

        // ===== Current residence + abroad primary/secondary locations =====
        Schema::create('alumni_locations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('location_type', 20)->default('residence');
            $table->string('country', 120)->nullable();
            $table->string('division_state', 120)->nullable();
            $table->string('city_district', 120)->nullable();
            $table->string('area', 180)->nullable();
            $table->date('residing_since')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_abroad')->default(false);
            $table->unsignedInteger('display_order')->default(0);
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'alumni_id', 'location_type']);
            $table->index(['tenant_id', 'country']);
        });

        // ===== Contact information + verification marks =====
        Schema::create('alumni_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->unique()->constrained('alumni')->cascadeOnDelete();
            $table->string('mobile_primary', 50)->nullable();
            $table->string('mobile_secondary', 50)->nullable();
            $table->string('email_personal', 150)->nullable();
            $table->string('email_professional', 150)->nullable();
            $table->string('whatsapp_number', 50)->nullable();
            $table->string('facebook_url', 500)->nullable();
            $table->string('linkedin_url', 500)->nullable();
            $table->string('twitter_url', 500)->nullable();
            $table->string('instagram_handle', 150)->nullable();
            $table->string('website_url', 500)->nullable();
            $table->string('emergency_contact_name', 150)->nullable();
            $table->string('emergency_contact_relationship', 80)->nullable();
            $table->string('emergency_contact_mobile', 50)->nullable();
            $table->string('emergency_contact_email', 150)->nullable();
            $table->boolean('mobile_verified')->default(false);
            $table->boolean('email_verified')->default(false);
            $table->timestampTz('mobile_verified_at')->nullable();
            $table->timestampTz('email_verified_at')->nullable();
            $table->timestampTz('last_verified_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'email_personal']);
            $table->index(['tenant_id', 'mobile_primary']);
        });

        // ===== Update history (contact / profile / status / batch changes) =====
        Schema::create('alumni_update_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('update_type', 30);
            $table->string('source', 20)->default('admin');
            $table->uuid('changed_by')->nullable();
            $table->string('changed_by_name', 150)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->json('changed_fields')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'alumni_id', 'update_type']);
            $table->index(['tenant_id', 'alumni_id', 'created_at']);
        });

        // ===== Annual verification campaigns =====
        Schema::create('alumni_verification_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('batch_id')->nullable()->constrained('alumni_batches')->nullOnDelete();
            $table->string('title', 200);
            $table->unsignedSmallInteger('campaign_year');
            $table->string('campaign_type', 30)->default('annual');
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('target_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('verified_count')->default(0);
            $table->text('notes')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'campaign_year', 'status']);
        });

        // ===== Email link / mobile OTP verification requests =====
        Schema::create('alumni_verification_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->nullable()->constrained('alumni_verification_campaigns')->nullOnDelete();
            $table->string('channel', 20);
            $table->string('purpose', 40)->default('contact_verification');
            $table->string('target', 200);
            $table->string('token', 128)->nullable()->unique();
            $table->string('otp_hash', 128)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(5);
            $table->string('status', 20)->default('pending');
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->uuid('verified_by')->nullable();
            $table->json('metadata')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'alumni_id', 'status']);
            $table->index(['tenant_id', 'campaign_id']);
        });

        // ===== Mass Update Request (letter / email campaign) =====
        Schema::create('alumni_mass_update_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('batch_id')->nullable()->constrained('alumni_batches')->nullOnDelete();
            $table->string('title', 200);
            $table->string('subject', 250)->nullable();
            $table->text('message');
            $table->string('channel', 20)->default('email');
            $table->string('campaign_type', 30)->default('mass_update');
            $table->string('target_scope', 30)->default('all');
            $table->string('status_filter', 20)->nullable();
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->timestampTz('scheduled_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'campaign_type']);
        });

        // ===== Recipients of mass update campaigns =====
        Schema::create('alumni_campaign_recipients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('alumni_mass_update_campaigns')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('recipient_name', 200)->nullable();
            $table->string('recipient_email', 150)->nullable();
            $table->string('recipient_mobile', 50)->nullable();
            $table->string('channel', 20)->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestampTz('sent_at')->nullable();
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['campaign_id', 'alumni_id']);
            $table->index(['tenant_id', 'status']);
        });

        // ===== Batch communication logs (group message / newsletter / reunion) =====
        Schema::create('alumni_batch_communications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('batch_id')->constrained('alumni_batches')->cascadeOnDelete();
            $table->string('communication_type', 30)->default('group_message');
            $table->string('channel', 20)->default('email');
            $table->string('subject', 250)->nullable();
            $table->text('message');
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->string('status', 20)->default('sent');
            $table->timestampTz('sent_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'batch_id', 'communication_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alumni_batch_communications');
        Schema::dropIfExists('alumni_campaign_recipients');
        Schema::dropIfExists('alumni_mass_update_campaigns');
        Schema::dropIfExists('alumni_verification_requests');
        Schema::dropIfExists('alumni_verification_campaigns');
        Schema::dropIfExists('alumni_update_histories');
        Schema::dropIfExists('alumni_contacts');
        Schema::dropIfExists('alumni_locations');
        Schema::dropIfExists('alumni_career_histories');
        Schema::dropIfExists('alumni_professional_profiles');
        Schema::dropIfExists('alumni');
        Schema::dropIfExists('alumni_batches');
    }
};
