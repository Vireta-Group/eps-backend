<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 19 Phase 2 - Alumni Portal:
     * Portal accounts + activation/login security tokens + login history,
     * field-level privacy, badges, education history, connections,
     * direct/batch messaging, alumni events + RSVP, news updates and portal notifications.
     */
    public function up(): void
    {
        // ===== Portal accounts (Sanctum tokenable for alumni) =====
        Schema::create('alumni_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->unique()->constrained('alumni')->cascadeOnDelete();
            $table->string('email', 150)->nullable();
            $table->string('mobile', 50)->nullable();
            $table->string('password_hash')->nullable();
            $table->string('account_status', 30)->default('pending_activation');
            $table->timestampTz('email_verified_at')->nullable();
            $table->timestampTz('mobile_verified_at')->nullable();
            $table->boolean('two_factor_enabled')->default(false);
            $table->string('two_factor_method', 20)->nullable();
            $table->string('google_id', 191)->nullable();
            $table->string('facebook_id', 191)->nullable();
            $table->timestampTz('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->string('last_login_method', 30)->nullable();
            $table->text('last_user_agent')->nullable();
            $table->unsignedSmallInteger('failed_login_count')->default(0);
            $table->timestampTz('locked_until')->nullable();
            $table->timestampTz('activation_sent_at')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('deactivated_at')->nullable();
            $table->text('deactivation_reason')->nullable();
            $table->timestampTz('deletion_requested_at')->nullable();
            $table->text('deletion_reason')->nullable();
            $table->timestampTz('deletion_reviewed_at')->nullable();
            $table->uuid('deletion_reviewed_by')->nullable();
            $table->text('deletion_review_notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'email']);
            $table->index(['tenant_id', 'mobile']);
            $table->index(['tenant_id', 'account_status']);
        });

        // ===== Hashed activation / password reset / OTP / 2FA / DOB tokens =====
        Schema::create('alumni_auth_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('alumni_accounts')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('purpose', 40);
            $table->string('channel', 20);
            $table->string('target', 200)->nullable();
            $table->string('token_hash', 128)->nullable()->unique();
            $table->string('code_hash', 128)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(5);
            $table->string('status', 20)->default('pending');
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('used_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'account_id', 'purpose', 'status']);
            $table->index(['tenant_id', 'purpose', 'status']);
        });

        // ===== Successful / failed / suspicious login history =====
        Schema::create('alumni_login_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('alumni_accounts')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('login_method', 30);
            $table->string('status', 20)->default('success');
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('device', 120)->nullable();
            $table->string('location', 180)->nullable();
            $table->boolean('is_suspicious')->default(false);
            $table->text('suspicious_reason')->nullable();
            $table->timestampTz('logged_in_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'account_id', 'logged_in_at']);
            $table->index(['tenant_id', 'account_id', 'status']);
        });

        // ===== Field-level profile privacy settings =====
        Schema::create('alumni_privacy_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('field_key', 80);
            $table->string('privacy', 20)->default('alumni_only');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'alumni_id', 'field_key']);
        });

        // ===== Profile badge system =====
        Schema::create('alumni_badges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('badge_type', 40);
            $table->string('badge_name', 150);
            $table->text('badge_description')->nullable();
            $table->string('badge_icon', 80)->nullable();
            $table->string('source', 20)->default('auto');
            $table->boolean('is_custom')->default(false);
            $table->string('status', 20)->default('active');
            $table->timestampTz('awarded_at')->nullable();
            $table->uuid('awarded_by')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->uuid('revoked_by')->nullable();
            $table->text('revoke_reason')->nullable();
            $table->timestampTz('linkedin_shared_at')->nullable();
            $table->unsignedInteger('linkedin_share_count')->default(0);
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'alumni_id', 'badge_type', 'badge_name']);
            $table->index(['tenant_id', 'alumni_id', 'status']);
        });

        // ===== Education history entries (portal profile) =====
        Schema::create('alumni_educations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('institution', 200);
            $table->string('degree', 120)->nullable();
            $table->string('field_of_study', 150)->nullable();
            $table->unsignedSmallInteger('start_year')->nullable();
            $table->unsignedSmallInteger('end_year')->nullable();
            $table->boolean('is_current')->default(false);
            $table->string('grade', 60)->nullable();
            $table->string('location', 180)->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'alumni_id', 'end_year']);
        });

        // ===== Connection / connection request system =====
        Schema::create('alumni_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('requester_alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->foreignUuid('addressee_alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->text('message')->nullable();
            $table->timestampTz('responded_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'requester_alumni_id', 'addressee_alumni_id'], 'alumni_connections_pair_unique');
            $table->index(['tenant_id', 'addressee_alumni_id', 'status']);
            $table->index(['tenant_id', 'requester_alumni_id', 'status']);
        });

        // ===== Messaging threads (direct + batch group) =====
        Schema::create('alumni_message_threads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('thread_type', 20)->default('direct');
            $table->string('direct_key', 120)->nullable();
            $table->foreignUuid('batch_id')->nullable()->constrained('alumni_batches')->nullOnDelete();
            $table->string('title', 200)->nullable();
            $table->uuid('created_by_alumni_id')->nullable();
            $table->string('request_status', 20)->default('accepted');
            $table->uuid('requested_by_alumni_id')->nullable();
            $table->timestampTz('last_message_at')->nullable();
            $table->text('last_message_preview')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'direct_key']);
            $table->index(['tenant_id', 'thread_type', 'last_message_at'], 'alumni_threads_type_idx');
            $table->index(['tenant_id', 'batch_id']);
        });

        // ===== Thread participants + read state =====
        Schema::create('alumni_thread_participants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('thread_id')->constrained('alumni_message_threads')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('role', 20)->default('member');
            $table->string('status', 20)->default('active');
            $table->timestampTz('joined_at')->nullable();
            $table->timestampTz('last_read_at')->nullable();
            $table->timestampTz('muted_until')->nullable();
            $table->timestampsTz();

            $table->unique(['thread_id', 'alumni_id']);
            $table->index(['tenant_id', 'alumni_id', 'status']);
        });

        // ===== Messages with attachment fields =====
        Schema::create('alumni_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('thread_id')->constrained('alumni_message_threads')->cascadeOnDelete();
            $table->foreignUuid('sender_alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->text('body')->nullable();
            $table->string('attachment_url', 2048)->nullable();
            $table->string('attachment_name', 255)->nullable();
            $table->string('attachment_type', 100)->nullable();
            $table->unsignedBigInteger('attachment_size')->nullable();
            $table->timestampTz('edited_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'thread_id', 'created_at']);
            $table->index(['tenant_id', 'sender_alumni_id']);
        });

        // ===== Alumni events with targeting + RSVP deadline =====
        Schema::create('alumni_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('event_type', 50);
            $table->timestampTz('start_at');
            $table->timestampTz('end_at')->nullable();
            $table->string('venue', 250)->nullable();
            $table->text('venue_address')->nullable();
            $table->string('cover_image_url', 2048)->nullable();
            $table->string('target_type', 20)->default('all');
            $table->foreignUuid('target_batch_id')->nullable()->constrained('alumni_batches')->nullOnDelete();
            $table->string('target_location', 180)->nullable();
            $table->string('target_industry', 50)->nullable();
            $table->timestampTz('rsvp_deadline')->nullable();
            $table->string('status', 20)->default('draft');
            $table->text('invitation_message')->nullable();
            $table->timestampTz('invitation_sent_at')->nullable();
            $table->timestampTz('reminder_sent_at')->nullable();
            $table->unsignedInteger('reminder_count')->default(0);
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status', 'start_at']);
            $table->index(['tenant_id', 'event_type']);
        });

        // ===== Event invitees (invitation delivery + RSVP) =====
        Schema::create('alumni_event_invitees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('alumni_events')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('alumni_accounts')->nullOnDelete();
            $table->string('invitee_name', 200)->nullable();
            $table->string('invitee_email', 150)->nullable();
            $table->string('invitee_mobile', 50)->nullable();
            $table->string('invitation_status', 20)->default('pending');
            $table->timestampTz('invited_at')->nullable();
            $table->timestampTz('email_sent_at')->nullable();
            $table->timestampTz('app_notified_at')->nullable();
            $table->string('rsvp_status', 20)->default('pending');
            $table->text('rsvp_note')->nullable();
            $table->timestampTz('rsvp_responded_at')->nullable();
            $table->unsignedInteger('rsvp_change_count')->default(0);
            $table->unsignedInteger('reminder_count')->default(0);
            $table->timestampTz('last_reminder_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['event_id', 'alumni_id']);
            $table->index(['tenant_id', 'alumni_id', 'rsvp_status']);
            $table->index(['tenant_id', 'event_id', 'rsvp_status']);
        });

        // ===== Recent news & updates (portal dashboard) =====
        Schema::create('alumni_news_updates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('summary')->nullable();
            $table->text('content')->nullable();
            $table->string('category', 40)->default('news');
            $table->string('cover_image_url', 2048)->nullable();
            $table->string('link_url', 2048)->nullable();
            $table->boolean('is_published')->default(true);
            $table->boolean('is_pinned')->default(false);
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_published', 'published_at']);
        });

        // ===== In-app portal notifications =====
        Schema::create('alumni_portal_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('alumni_accounts')->cascadeOnDelete();
            $table->foreignUuid('alumni_id')->constrained('alumni')->cascadeOnDelete();
            $table->string('event_key', 80)->nullable();
            $table->string('title', 200);
            $table->text('body')->nullable();
            $table->string('notification_type', 40)->default('system');
            $table->string('related_type', 60)->nullable();
            $table->uuid('related_id')->nullable();
            $table->string('action_url', 2048)->nullable();
            $table->json('data')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestampTz('read_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'account_id', 'is_read', 'created_at'], 'alumni_portal_notifications_inbox_idx');
        });

        // ===== Additive columns on Phase 1 tables =====
        Schema::table('alumni', function (Blueprint $table) {
            $table->string('religion', 50)->nullable();
            $table->text('bio_about')->nullable();
            $table->json('interests_hobbies')->nullable();
            $table->json('photo_crop')->nullable();
            $table->string('default_privacy', 20)->default('alumni_only');
        });

        Schema::table('alumni_professional_profiles', function (Blueprint $table) {
            $table->boolean('mentor_available')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('alumni_professional_profiles', function (Blueprint $table) {
            $table->dropColumn('mentor_available');
        });

        Schema::table('alumni', function (Blueprint $table) {
            $table->dropColumn(['religion', 'bio_about', 'interests_hobbies', 'photo_crop', 'default_privacy']);
        });

        Schema::dropIfExists('alumni_portal_notifications');
        Schema::dropIfExists('alumni_news_updates');
        Schema::dropIfExists('alumni_event_invitees');
        Schema::dropIfExists('alumni_events');
        Schema::dropIfExists('alumni_messages');
        Schema::dropIfExists('alumni_thread_participants');
        Schema::dropIfExists('alumni_message_threads');
        Schema::dropIfExists('alumni_connections');
        Schema::dropIfExists('alumni_educations');
        Schema::dropIfExists('alumni_badges');
        Schema::dropIfExists('alumni_privacy_settings');
        Schema::dropIfExists('alumni_login_histories');
        Schema::dropIfExists('alumni_auth_tokens');
        Schema::dropIfExists('alumni_accounts');
    }
};
