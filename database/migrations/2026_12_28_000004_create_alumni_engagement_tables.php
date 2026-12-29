<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 19 Phase 4 - Alumni Engagement:
     * Newsletters + articles + recipients + tracking events + subscriptions + shares,
     * reunions + registrations + photos + memories + batch coordinators + batch news,
     * mentorship programs + mentors + mentee applications + mentorships + sessions,
     * and success stories + reactions + comments + shares + views.
     */
    public function up(): void
    {
        // ===== Newsletters =====
        Schema::create('alumni_newsletters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('slug', 220);
            $table->string('edition_label', 80)->nullable();
            $table->unsignedInteger('issue_number')->nullable();
            $table->string('frequency', 30)->default('monthly');
            $table->text('school_news')->nullable();
            $table->text('success_stories')->nullable();
            $table->text('upcoming_events')->nullable();
            $table->text('new_initiatives')->nullable();
            $table->text('donation_updates')->nullable();
            $table->text('job_opportunities')->nullable();
            $table->text('featured_alumni')->nullable();
            $table->text('batch_spotlight')->nullable();
            $table->text('nostalgia_section')->nullable();
            $table->string('subject', 255)->nullable();
            $table->text('summary')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestampTz('scheduled_at')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'slug'], 'alumni_nl_slug_uq');
            $table->index(['tenant_id', 'status'], 'alumni_nl_status_idx');
            $table->index(['tenant_id', 'frequency'], 'alumni_nl_freq_idx');
            $table->index(['tenant_id', 'scheduled_at'], 'alumni_nl_sched_idx');
        });

        Schema::create('alumni_newsletter_articles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('newsletter_id')->constrained('alumni_newsletters')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('slug', 220);
            $table->string('section', 40);
            $table->text('excerpt')->nullable();
            $table->longText('body')->nullable();
            $table->string('image_url', 2048)->nullable();
            $table->string('link_url', 2048)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('view_count')->default(0);
            $table->unsignedInteger('click_count')->default(0);
            $table->timestampsTz();

            $table->unique(['newsletter_id', 'slug'], 'alumni_nla_slug_uq');
            $table->index(['tenant_id', 'newsletter_id', 'section'], 'alumni_nla_sec_idx');
            $table->index(['tenant_id', 'newsletter_id', 'position'], 'alumni_nla_pos_idx');
        });

        Schema::create('alumni_newsletter_recipients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('newsletter_id')->constrained('alumni_newsletters')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('name', 200)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestampTz('email_sent_at')->nullable();
            $table->timestampTz('app_notified_at')->nullable();
            $table->timestampTz('opened_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->unsignedInteger('click_count')->default(0);
            $table->timestampTz('unsubscribed_at')->nullable();
            $table->string('tracking_token', 100)->nullable();
            $table->text('error_message')->nullable();
            $table->timestampsTz();

            $table->unique(['newsletter_id', 'email'], 'alumni_nlr_email_uq');
            $table->index(['tenant_id', 'newsletter_id', 'status'], 'alumni_nlr_status_idx');
            $table->index(['newsletter_id', 'tracking_token'], 'alumni_nlr_token_idx');
        });

        Schema::create('alumni_newsletter_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('newsletter_id')->constrained('alumni_newsletters')->cascadeOnDelete();
            $table->foreignUuid('article_id')->nullable()->constrained('alumni_newsletter_articles')->nullOnDelete();
            $table->foreignUuid('recipient_id')->nullable()->constrained('alumni_newsletter_recipients')->nullOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('event_type', 20);
            $table->string('target_url', 2048)->nullable();
            $table->string('platform', 30)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'newsletter_id', 'event_type'], 'alumni_nle_type_idx');
            $table->index(['newsletter_id', 'recipient_id'], 'alumni_nle_recip_idx');
            $table->index(['newsletter_id', 'article_id'], 'alumni_nle_article_idx');
        });

        Schema::create('alumni_newsletter_subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('email', 150);
            $table->boolean('is_subscribed')->default(true);
            $table->timestampTz('unsubscribed_at')->nullable();
            $table->text('unsubscribe_reason')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'email'], 'alumni_nls_email_uq');
            $table->index(['tenant_id', 'alumni_id'], 'alumni_nls_alumni_idx');
        });

        Schema::create('alumni_newsletter_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('newsletter_id')->constrained('alumni_newsletters')->cascadeOnDelete();
            $table->string('platform', 20);
            $table->foreignUuid('shared_by_alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('shared_by_account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->uuid('shared_by_user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestampsTz();

            $table->index(['newsletter_id', 'platform'], 'alumni_nlsh_platform_idx');
            $table->index(['tenant_id', 'newsletter_id'], 'alumni_nlsh_tenant_idx');
        });

        // ===== Reunion Events =====
        Schema::create('alumni_reunions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('slug', 220);
            $table->string('reunion_type', 40);
            $table->foreignUuid('batch_id')->nullable()->constrained('alumni_batches')->nullOnDelete();
            $table->string('department_name', 150)->nullable();
            $table->longText('description')->nullable();
            $table->string('venue_name', 250)->nullable();
            $table->text('venue_address')->nullable();
            $table->text('venue_arrangement')->nullable();
            $table->foreignUuid('event_id')->nullable()->constrained('events')->nullOnDelete();
            $table->timestampTz('start_at');
            $table->timestampTz('end_at')->nullable();
            $table->timestampTz('registration_deadline')->nullable();
            $table->unsignedInteger('capacity')->nullable();
            $table->boolean('guest_allowed')->default(true);
            $table->unsignedSmallInteger('max_guests')->default(2);
            $table->json('meal_options')->nullable();
            $table->json('tshirt_sizes')->nullable();
            $table->decimal('fee_amount', 12, 2)->default(0);
            $table->string('currency', 10)->default('BDT');
            $table->text('program_schedule')->nullable();
            $table->string('status', 30)->default('draft');
            $table->string('cover_image_url', 2048)->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'slug'], 'alumni_reu_slug_uq');
            $table->index(['tenant_id', 'status'], 'alumni_reu_status_idx');
            $table->index(['tenant_id', 'batch_id'], 'alumni_reu_batch_idx');
            $table->index(['tenant_id', 'event_id'], 'alumni_reu_event_idx');
        });

        Schema::create('alumni_reunion_registrations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('reunion_id')->constrained('alumni_reunions')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('registration_number', 40);
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('guest_count')->default(0);
            $table->json('guest_names')->nullable();
            $table->string('meal_preference', 60)->nullable();
            $table->string('tshirt_size', 20)->nullable();
            $table->text('special_accommodation_need')->nullable();
            $table->decimal('fee_amount', 12, 2)->default(0);
            $table->string('fee_status', 20)->default('pending');
            $table->string('payment_method', 40)->nullable();
            $table->string('transaction_id', 150)->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['reunion_id', 'alumni_id'], 'alumni_reur_alumni_uq');
            $table->unique(['tenant_id', 'registration_number'], 'alumni_reur_num_uq');
            $table->index(['tenant_id', 'reunion_id', 'status'], 'alumni_reur_status_idx');
        });

        Schema::create('alumni_reunion_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('reunion_id')->constrained('alumni_reunions')->cascadeOnDelete();
            $table->foreignUuid('uploaded_by_alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->uuid('uploaded_by_user_id')->nullable();
            $table->string('title', 200)->nullable();
            $table->text('caption')->nullable();
            $table->string('image_url', 2048);
            $table->string('media_type', 20)->default('image');
            $table->boolean('is_approved')->default(false);
            $table->boolean('is_featured')->default(false);
            $table->timestampsTz();

            $table->index(['tenant_id', 'reunion_id', 'is_approved'], 'alumni_reup_appr_idx');
            $table->index(['tenant_id', 'uploaded_by_alumni_id'], 'alumni_reup_uploader_idx');
        });

        Schema::create('alumni_reunion_memories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('reunion_id')->constrained('alumni_reunions')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->string('author_name', 150)->nullable();
            $table->string('title', 200);
            $table->text('content');
            $table->string('image_url', 2048)->nullable();
            $table->boolean('is_approved')->default(false);
            $table->timestampsTz();

            $table->index(['tenant_id', 'reunion_id', 'is_approved'], 'alumni_reum_appr_idx');
        });

        Schema::create('alumni_reunion_coordinators', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('batch_id')->constrained('alumni_batches')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->uuid('assigned_by')->nullable();
            $table->string('role_title', 100)->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->timestampTz('assigned_at')->nullable();
            $table->timestampsTz();

            $table->unique(['batch_id', 'alumni_id'], 'alumni_reuc_batch_alumni_uq');
            $table->index(['tenant_id', 'batch_id', 'status'], 'alumni_reuc_batch_idx');
        });

        Schema::create('alumni_batch_news', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('batch_id')->constrained('alumni_batches')->cascadeOnDelete();
            $table->foreignUuid('coordinator_id')->nullable()->constrained('alumni_reunion_coordinators')->nullOnDelete();
            $table->foreignUuid('created_by_alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->uuid('created_by_user_id')->nullable();
            $table->string('title', 200);
            $table->text('content');
            $table->string('image_url', 2048)->nullable();
            $table->boolean('is_published')->default(true);
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'batch_id', 'is_published'], 'alumni_bn_batch_idx');
        });

        // ===== Mentorship Program =====
        Schema::create('alumni_mentorship_programs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('program_type', 40);
            $table->text('description')->nullable();
            $table->text('objectives')->nullable();
            $table->string('status', 20)->default('draft');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('max_mentors')->nullable();
            $table->unsignedInteger('max_mentees')->nullable();
            $table->json('settings')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status'], 'alumni_mp_status_idx');
            $table->index(['tenant_id', 'program_type'], 'alumni_mp_type_idx');
        });

        Schema::create('alumni_mentors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('program_id')->nullable()->constrained('alumni_mentorship_programs')->nullOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('full_name', 200);
            $table->string('email', 150)->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('photo_url', 2048)->nullable();
            $table->string('current_profession', 200)->nullable();
            $table->text('expertise')->nullable();
            $table->json('mentorship_areas')->nullable();
            $table->string('monthly_availability', 150)->nullable();
            $table->string('preferred_mentee', 30)->default('any_alumni');
            $table->string('communication_preference', 20)->default('online');
            $table->json('languages')->nullable();
            $table->string('industry', 40)->nullable();
            $table->text('bio')->nullable();
            $table->string('status', 20)->default('pending');
            $table->boolean('approved_badge')->default(false);
            $table->boolean('is_public')->default(false);
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestampsTz();

            $table->unique(['program_id', 'alumni_id'], 'alumni_mn_prog_alumni_uq');
            $table->index(['tenant_id', 'status'], 'alumni_mn_status_idx');
            $table->index(['tenant_id', 'industry'], 'alumni_mn_industry_idx');
            $table->index(['tenant_id', 'is_public'], 'alumni_mn_pub_idx');
        });

        Schema::create('alumni_mentee_applications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('program_id')->nullable()->constrained('alumni_mentorship_programs')->nullOnDelete();
            $table->string('applicant_type', 20)->default('young_alumni');
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('applicant_name', 200);
            $table->string('applicant_email', 150)->nullable();
            $table->string('applicant_phone', 50)->nullable();
            $table->string('current_class_or_year', 120)->nullable();
            $table->string('organization', 200)->nullable();
            $table->string('mentorship_type', 40)->nullable();
            $table->text('goals')->nullable();
            $table->string('preferred_mentor_industry', 40)->nullable();
            $table->string('availability', 150)->nullable();
            $table->foreignUuid('preferred_mentor_id')->nullable()->constrained('alumni_mentors')->nullOnDelete();
            $table->string('status', 30)->default('pending');
            $table->foreignUuid('matched_mentor_id')->nullable()->constrained('alumni_mentors')->nullOnDelete();
            $table->timestampTz('matched_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status'], 'alumni_ma_status_idx');
            $table->index(['tenant_id', 'program_id'], 'alumni_ma_program_idx');
            $table->index(['tenant_id', 'preferred_mentor_industry'], 'alumni_ma_industry_idx');
        });

        Schema::create('alumni_mentorships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('program_id')->nullable()->constrained('alumni_mentorship_programs')->nullOnDelete();
            $table->foreignUuid('mentor_id')->constrained('alumni_mentors')->cascadeOnDelete();
            $table->foreignUuid('mentee_application_id')->constrained('alumni_mentee_applications')->cascadeOnDelete();
            $table->foreignUuid('mentee_alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('mentee_account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('status', 40)->default('pending_mentor_approval');
            $table->timestampTz('requested_at')->nullable();
            $table->timestampTz('mentor_approved_at')->nullable();
            $table->timestampTz('mentor_declined_at')->nullable();
            $table->text('decline_reason')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->unsignedSmallInteger('rating')->nullable();
            $table->text('rating_comment')->nullable();
            $table->timestampsTz();

            $table->unique(['mentee_application_id', 'mentor_id'], 'alumni_ms_app_mentor_uq');
            $table->index(['tenant_id', 'status'], 'alumni_ms_status_idx');
            $table->index(['tenant_id', 'mentor_id'], 'alumni_ms_mentor_idx');
            $table->index(['tenant_id', 'mentee_alumni_id'], 'alumni_ms_mentee_idx');
        });

        Schema::create('alumni_mentorship_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('mentorship_id')->constrained('alumni_mentorships')->cascadeOnDelete();
            $table->date('session_date');
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->text('topics_discussed')->nullable();
            $table->text('next_steps')->nullable();
            $table->text('progress_notes')->nullable();
            $table->text('mentor_feedback')->nullable();
            $table->text('mentee_feedback')->nullable();
            $table->unsignedSmallInteger('mentor_rating')->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->timestampTz('completed_at')->nullable();
            $table->uuid('logged_by')->nullable();
            $table->string('logged_by_type', 20)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'mentorship_id', 'session_date'], 'alumni_mss_date_idx');
            $table->index(['tenant_id', 'status'], 'alumni_mss_status_idx');
        });

        // ===== Success Stories =====
        Schema::create('alumni_success_stories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->uuid('submitted_by_user_id')->nullable();
            $table->foreignUuid('submitted_by_account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('submitter_type', 20)->default('alumni');
            $table->string('alumni_name', 200);
            $table->string('alumni_photo_url', 2048)->nullable();
            $table->unsignedSmallInteger('batch_year')->nullable();
            $table->string('last_class', 150)->nullable();
            $table->string('current_position', 200)->nullable();
            $table->string('current_organization', 200)->nullable();
            $table->string('title', 200);
            $table->string('slug', 220);
            $table->longText('story_journey')->nullable();
            $table->text('key_achievements')->nullable();
            $table->text('contribution_to_school')->nullable();
            $table->text('advice_for_students')->nullable();
            $table->text('memorable_moments')->nullable();
            $table->string('video_interview_url', 2048)->nullable();
            $table->json('photo_gallery')->nullable();
            $table->text('quote')->nullable();
            $table->string('industry', 40)->nullable();
            $table->string('achievement_type', 40)->nullable();
            $table->string('country', 120)->nullable();
            $table->string('location_city', 120)->nullable();
            $table->string('privacy_setting', 30)->default('full_story_public');
            $table->string('status', 30)->default('pending_review');
            $table->text('review_note')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('revision_request_note')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('view_count')->default(0);
            $table->unsignedInteger('like_count')->default(0);
            $table->unsignedInteger('comment_count')->default(0);
            $table->unsignedInteger('share_count')->default(0);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'slug'], 'alumni_ss_slug_uq');
            $table->index(['tenant_id', 'status'], 'alumni_ss_status_idx');
            $table->index(['tenant_id', 'is_featured'], 'alumni_ss_feat_idx');
            $table->index(['tenant_id', 'batch_year'], 'alumni_ss_batch_idx');
            $table->index(['tenant_id', 'industry'], 'alumni_ss_industry_idx');
            $table->index(['tenant_id', 'country'], 'alumni_ss_country_idx');
            $table->index(['tenant_id', 'view_count'], 'alumni_ss_views_idx');
        });

        Schema::create('alumni_story_reactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('story_id')->constrained('alumni_success_stories')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->uuid('user_id')->nullable();
            $table->string('visitor_token', 100)->nullable();
            $table->string('reaction_type', 20)->default('like');
            $table->timestampsTz();

            $table->index(['tenant_id', 'story_id', 'reaction_type'], 'alumni_sr_type_idx');
            $table->index(['tenant_id', 'story_id', 'account_id'], 'alumni_sr_actor_idx');
        });

        Schema::create('alumni_story_comments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('story_id')->constrained('alumni_success_stories')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->uuid('user_id')->nullable();
            $table->string('author_name', 150)->nullable();
            $table->text('comment');
            $table->string('status', 20)->default('published');
            $table->timestampsTz();

            $table->index(['tenant_id', 'story_id', 'status'], 'alumni_sc_status_idx');
        });

        Schema::create('alumni_story_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('story_id')->constrained('alumni_success_stories')->cascadeOnDelete();
            $table->string('platform', 20);
            $table->foreignUuid('shared_by_alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('shared_by_account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->uuid('shared_by_user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'story_id', 'platform'], 'alumni_ssh_platform_idx');
        });

        Schema::create('alumni_story_views', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('story_id')->constrained('alumni_success_stories')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->nullable()->constrained('alumni')->nullOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('visitor_token', 100)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'story_id'], 'alumni_sv_story_idx');
            $table->index(['story_id', 'visitor_token'], 'alumni_sv_visitor_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alumni_story_views');
        Schema::dropIfExists('alumni_story_shares');
        Schema::dropIfExists('alumni_story_comments');
        Schema::dropIfExists('alumni_story_reactions');
        Schema::dropIfExists('alumni_success_stories');
        Schema::dropIfExists('alumni_mentorship_sessions');
        Schema::dropIfExists('alumni_mentorships');
        Schema::dropIfExists('alumni_mentee_applications');
        Schema::dropIfExists('alumni_mentors');
        Schema::dropIfExists('alumni_mentorship_programs');
        Schema::dropIfExists('alumni_batch_news');
        Schema::dropIfExists('alumni_reunion_coordinators');
        Schema::dropIfExists('alumni_reunion_memories');
        Schema::dropIfExists('alumni_reunion_photos');
        Schema::dropIfExists('alumni_reunion_registrations');
        Schema::dropIfExists('alumni_reunions');
        Schema::dropIfExists('alumni_newsletter_shares');
        Schema::dropIfExists('alumni_newsletter_subscriptions');
        Schema::dropIfExists('alumni_newsletter_events');
        Schema::dropIfExists('alumni_newsletter_recipients');
        Schema::dropIfExists('alumni_newsletter_articles');
        Schema::dropIfExists('alumni_newsletters');
    }
};
