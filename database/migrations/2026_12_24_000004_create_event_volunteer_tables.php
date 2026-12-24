<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 15 (Event Management) - Phase 3B: Volunteer Management
     * Recruitment call + application form, volunteer profiles, shifts, assignments
     * (accept/decline/replace), shift swaps, attendance check-in/out, ratings,
     * briefing sessions and certificates with online verification.
     */
    public function up(): void
    {
        Schema::create('event_volunteer_recruitments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->unique()->constrained('events')->cascadeOnDelete();
            $table->string('public_token', 80)->unique();
            $table->string('status', 20)->default('draft'); // draft|open|closed
            $table->string('notice_title', 200)->nullable();
            $table->text('notice_body')->nullable();
            $table->timestampTz('application_deadline')->nullable();
            $table->unsignedInteger('max_volunteers')->nullable();
            $table->timestampTz('notice_sent_at')->nullable();
            $table->unsignedInteger('notice_recipients_count')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('event_volunteers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->string('name', 150);
            $table->string('email', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('photo_url', 500)->nullable();
            $table->string('volunteer_code', 40)->nullable();
            $table->string('qr_code', 255)->nullable()->unique();
            $table->string('barcode', 80)->nullable();
            $table->timestampTz('first_volunteered_at')->nullable();
            $table->timestampTz('last_volunteered_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'volunteer_code']);
            $table->index(['tenant_id', 'email']);
            $table->index(['tenant_id', 'phone']);
            $table->index(['tenant_id', 'user_id']);
            $table->index(['tenant_id', 'student_id']);
        });

        Schema::create('event_volunteer_applications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('recruitment_id')->nullable()->constrained('event_volunteer_recruitments')->nullOnDelete();
            $table->foreignUuid('volunteer_id')->constrained('event_volunteers')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('photo_url', 500)->nullable();
            $table->string('availability', 20)->default('all_days'); // pre_event|event_day|post_event|all_days
            $table->string('preferred_role', 40)->default('any_role');
            $table->text('previous_experience')->nullable();
            $table->text('special_skills')->nullable();
            $table->string('emergency_contact_name', 150)->nullable();
            $table->string('emergency_contact_phone', 30)->nullable();
            $table->string('tshirt_size', 20)->nullable();
            $table->string('status', 20)->default('pending'); // pending|selected|waitlisted|rejected|withdrawn
            $table->unsignedInteger('waitlist_position')->nullable();
            $table->text('review_notes')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampTz('selection_notified_at')->nullable();
            $table->string('source', 20)->default('internal'); // internal|public
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'status']);
            $table->index(['event_id', 'preferred_role']);
            $table->index(['tenant_id', 'email']);
            $table->index(['tenant_id', 'phone']);
            $table->index(['volunteer_id']);
        });

        Schema::create('event_volunteer_shifts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('role_id')->nullable()->constrained('event_volunteer_roles')->nullOnDelete();
            $table->string('title', 150);
            $table->timestampTz('start_at');
            $table->timestampTz('end_at');
            $table->string('location', 150)->nullable();
            $table->unsignedInteger('required_count')->default(1);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'start_at']);
            $table->index(['role_id']);
        });

        Schema::create('event_volunteer_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('role_id')->constrained('event_volunteer_roles')->restrictOnDelete();
            $table->foreignUuid('volunteer_id')->constrained('event_volunteers')->cascadeOnDelete();
            $table->foreignUuid('application_id')->nullable()->constrained('event_volunteer_applications')->nullOnDelete();
            $table->foreignUuid('shift_id')->nullable()->constrained('event_volunteer_shifts')->nullOnDelete();
            $table->string('status', 20)->default('pending'); // pending|accepted|declined|replaced|cancelled|completed
            $table->timestampTz('assigned_at')->nullable();
            $table->timestampTz('responded_at')->nullable();
            $table->text('decline_reason')->nullable();
            $table->timestampTz('reporting_time')->nullable();
            $table->foreignUuid('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('notification_sent_at')->nullable();
            $table->timestampTz('absent_alert_sent_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'status']);
            $table->index(['role_id', 'status']);
            $table->index(['volunteer_id']);
            $table->index(['shift_id']);
            $table->index(['application_id']);
        });

        Schema::create('event_volunteer_shift_swap_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('shift_id')->constrained('event_volunteer_shifts')->cascadeOnDelete();
            $table->foreignUuid('requester_assignment_id')->constrained('event_volunteer_assignments')->cascadeOnDelete();
            $table->foreignUuid('target_assignment_id')->nullable()->constrained('event_volunteer_assignments')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('pending'); // pending|approved|rejected|cancelled
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('response_notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'status']);
            $table->index(['shift_id']);
            $table->index(['requester_assignment_id']);
            $table->index(['target_assignment_id']);
        });

        Schema::create('event_volunteer_attendances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('volunteer_id')->constrained('event_volunteers')->cascadeOnDelete();
            $table->foreignUuid('assignment_id')->nullable()->constrained('event_volunteer_assignments')->nullOnDelete();
            $table->foreignUuid('shift_id')->nullable()->constrained('event_volunteer_shifts')->nullOnDelete();
            $table->timestampTz('check_in_at');
            $table->timestampTz('check_out_at')->nullable();
            $table->unsignedInteger('worked_minutes')->nullable();
            $table->decimal('worked_hours', 8, 2)->nullable();
            $table->string('check_in_method', 30)->default('supervisor_manual'); // qr_scan|supervisor_manual|app_gps
            $table->decimal('check_in_latitude', 10, 7)->nullable();
            $table->decimal('check_in_longitude', 10, 7)->nullable();
            $table->string('check_out_method', 30)->nullable();
            $table->decimal('check_out_latitude', 10, 7)->nullable();
            $table->decimal('check_out_longitude', 10, 7)->nullable();
            $table->foreignUuid('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('checked_out_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'volunteer_id']);
            $table->index(['tenant_id', 'event_id', 'check_in_at']);
            $table->index(['assignment_id']);
            $table->index(['shift_id']);
        });

        Schema::create('event_volunteer_ratings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('volunteer_id')->constrained('event_volunteers')->cascadeOnDelete();
            $table->foreignUuid('assignment_id')->nullable()->constrained('event_volunteer_assignments')->nullOnDelete();
            $table->unsignedTinyInteger('punctuality');
            $table->unsignedTinyInteger('task_completion');
            $table->unsignedTinyInteger('teamwork');
            $table->unsignedTinyInteger('initiative');
            $table->decimal('overall', 3, 2);
            $table->text('comments')->nullable();
            $table->foreignUuid('rated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('rated_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'volunteer_id']);
            $table->index(['event_id', 'volunteer_id']);
            $table->index(['assignment_id']);
        });

        Schema::create('event_volunteer_briefings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('role_id')->nullable()->constrained('event_volunteer_roles')->nullOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->timestampTz('scheduled_at');
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->string('location', 200)->nullable();
            $table->string('meeting_link', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('notified_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'scheduled_at']);
            $table->index(['role_id']);
        });

        Schema::create('event_volunteer_certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('volunteer_id')->constrained('event_volunteers')->cascadeOnDelete();
            $table->foreignUuid('assignment_id')->nullable()->constrained('event_volunteer_assignments')->nullOnDelete();
            $table->string('certificate_number', 60);
            $table->string('certificate_type', 30)->default('volunteering'); // appreciation|volunteering
            $table->string('title', 200);
            $table->string('volunteer_name', 150);
            $table->string('role_position', 150)->nullable();
            $table->string('event_name', 200);
            $table->date('event_date')->nullable();
            $table->decimal('total_hours', 8, 2)->nullable();
            $table->string('school_name', 200);
            $table->string('school_logo', 500)->nullable();
            $table->string('recognition_text', 500)->nullable();
            $table->string('organizer_signature', 200)->nullable();
            $table->string('principal_signature', 200)->nullable();
            $table->string('verify_code', 255)->unique();
            $table->date('issue_date');
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('email_sent_at')->nullable();
            $table->timestampTz('downloaded_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'certificate_number']);
            $table->index(['tenant_id', 'event_id', 'volunteer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_volunteer_certificates');
        Schema::dropIfExists('event_volunteer_briefings');
        Schema::dropIfExists('event_volunteer_ratings');
        Schema::dropIfExists('event_volunteer_attendances');
        Schema::dropIfExists('event_volunteer_shift_swap_requests');
        Schema::dropIfExists('event_volunteer_assignments');
        Schema::dropIfExists('event_volunteer_shifts');
        Schema::dropIfExists('event_volunteer_applications');
        Schema::dropIfExists('event_volunteers');
        Schema::dropIfExists('event_volunteer_recruitments');
    }
};
