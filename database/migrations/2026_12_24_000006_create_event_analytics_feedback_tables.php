<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 15 (Event Management) - Phase 4: Event Analytics, Reporting & Feedback
     * Comprehensive event reports with distribution/archive and post-event
     * attendee feedback forms with public collection and analytics.
     */
    public function up(): void
    {
        Schema::create('event_feedback_forms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->unique()->constrained('events')->cascadeOnDelete();
            $table->string('title', 200)->nullable();
            $table->text('description')->nullable();
            $table->string('public_token', 100)->unique();
            $table->boolean('is_active')->default(false);
            $table->timestampTz('opens_at')->nullable();
            $table->timestampTz('closes_at')->nullable();
            $table->boolean('collect_name')->default(true);
            $table->boolean('collect_email')->default(false);
            $table->boolean('collect_phone')->default(false);
            $table->string('thank_you_message', 500)->nullable();
            $table->timestampTz('link_sent_at')->nullable();
            $table->unsignedInteger('link_sent_count')->default(0);
            $table->timestampTz('last_reminder_at')->nullable();
            $table->unsignedInteger('reminder_sent_count')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('event_feedback_responses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('form_id')->constrained('event_feedback_forms')->cascadeOnDelete();
            $table->foreignUuid('participant_id')->nullable()->constrained('event_participants')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('respondent_name', 150)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->unsignedTinyInteger('overall_rating');
            $table->unsignedTinyInteger('program_quality')->nullable();
            $table->unsignedTinyInteger('organization')->nullable();
            $table->unsignedTinyInteger('venue_facility')->nullable();
            $table->unsignedTinyInteger('food_refreshment')->nullable();
            $table->unsignedTinyInteger('host_mc_performance')->nullable();
            $table->unsignedTinyInteger('time_management')->nullable();
            $table->text('highlights')->nullable();
            $table->text('improvements')->nullable();
            $table->string('attend_next_year', 10)->nullable();
            $table->text('suggestions')->nullable();
            $table->string('sentiment', 10)->default('neutral');
            $table->string('source', 20)->default('public');
            $table->string('ip_address', 45)->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'sentiment']);
            $table->index(['tenant_id', 'event_id', 'submitted_at']);
        });

        Schema::create('event_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('report_number', 40);
            $table->string('title', 200);
            $table->string('report_type', 30)->default('comprehensive');
            $table->text('executive_summary')->nullable();
            $table->jsonb('what_went_well')->nullable();
            $table->jsonb('what_could_improve')->nullable();
            $table->jsonb('recommendations')->nullable();
            $table->jsonb('photo_gallery')->nullable();
            $table->jsonb('snapshot')->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignUuid('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('generated_at')->nullable();
            $table->timestampTz('emailed_at')->nullable();
            $table->jsonb('email_recipients')->nullable();
            $table->jsonb('shared_to')->nullable();
            $table->timestampTz('shared_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'report_number']);
            $table->index(['tenant_id', 'event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_reports');
        Schema::dropIfExists('event_feedback_responses');
        Schema::dropIfExists('event_feedback_forms');
    }
};
