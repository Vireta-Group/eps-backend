<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_gate_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->time('school_start_time')->default('08:00');
            $table->time('school_end_time')->default('14:30');
            $table->time('staff_start_time')->default('08:00');
            $table->time('staff_end_time')->default('16:00');
            $table->unsignedSmallInteger('late_grace_minutes')->default(10);
            $table->unsignedSmallInteger('very_late_minutes')->default(30);
            $table->unsignedSmallInteger('extremely_late_minutes')->default(60);
            $table->unsignedSmallInteger('staff_late_grace_minutes')->default(10);
            $table->unsignedSmallInteger('staff_overtime_after_minutes')->default(30);
            $table->unsignedSmallInteger('early_departure_grace_minutes')->default(0);
            $table->decimal('working_hours_standard', 4, 2)->default(8);
            $table->boolean('auto_mark_attendance')->default(true);
            $table->boolean('parent_entry_notification')->default(true);
            $table->boolean('late_slip_required')->default(true);
            $table->unsignedSmallInteger('late_parent_meeting_threshold')->default(3);
            $table->boolean('unauthorized_exit_alert')->default(true);
            $table->boolean('offline_sync_enabled')->default(true);
            $table->json('notification_channels')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        Schema::create('security_gates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('code', 50);
            $table->string('gate_type', 20)->default('both'); // student|staff|both|visitor
            $table->string('location_type', 30)->default('main_gate');
            $table->string('building_name', 150)->nullable();
            $table->string('campus_name', 150)->nullable();
            $table->boolean('supports_qr')->default(true);
            $table->boolean('supports_rfid')->default(false);
            $table->boolean('supports_fingerprint')->default(false);
            $table->boolean('supports_manual')->default(true);
            $table->boolean('has_ip_camera')->default(false);
            $table->boolean('has_display_screen')->default(false);
            $table->boolean('has_boom_barrier')->default(false);
            $table->boolean('has_turnstile')->default(false);
            $table->boolean('offline_mode_enabled')->default(true);
            $table->string('device_identifier', 100)->nullable();
            $table->string('ip_camera_url', 500)->nullable();
            $table->string('status', 20)->default('active'); // active|inactive|maintenance
            $table->boolean('is_default')->default(false);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('security_staff_location_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('staff_type', 20)->default('teacher'); // teacher|employee
            $table->uuid('staff_id')->nullable();
            $table->string('staff_code', 50)->nullable();
            $table->string('staff_name', 150)->nullable();
            $table->string('department', 150)->nullable();
            $table->foreignUuid('primary_gate_id')->nullable()->constrained('security_gates')->nullOnDelete();
            $table->string('work_location', 200)->nullable();
            $table->boolean('is_active')->default(true);
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'user_id']);
            $table->index(['tenant_id', 'primary_gate_id']);
        });

        Schema::create('security_gate_passes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('pass_number', 40);
            $table->string('holder_type', 20)->default('student'); // student|staff|visitor
            $table->uuid('holder_id')->nullable();
            $table->string('holder_code', 60)->nullable();
            $table->string('holder_name', 150);
            $table->string('holder_photo_url', 500)->nullable();
            $table->foreignUuid('school_class_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('school_section_id')->nullable()->constrained()->nullOnDelete();
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 100)->nullable();
            $table->string('department', 150)->nullable();
            $table->string('pass_type', 40);
            $table->text('purpose');
            $table->timestampTz('exit_time')->nullable();
            $table->timestampTz('expected_return_time')->nullable();
            $table->boolean('is_reentry')->default(false);
            $table->string('approver_role', 40)->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->string('qr_token', 100)->unique();
            $table->string('status', 20)->default('pending'); // pending|approved|rejected|issued|used|expired|cancelled
            $table->timestampTz('used_at')->nullable();
            $table->uuid('exit_gate_log_id')->nullable();
            $table->uuid('reentry_gate_log_id')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'pass_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'holder_type', 'holder_id']);
        });

        Schema::create('security_gate_pass_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('gate_pass_id')->constrained('security_gate_passes')->cascadeOnDelete();
            $table->string('event_type', 30);
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['gate_pass_id', 'event_type']);
        });

        Schema::create('security_gate_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('person_type', 20)->default('student'); // student|staff
            $table->uuid('person_id');
            $table->string('person_code', 60)->nullable();
            $table->string('person_name', 150);
            $table->string('photo_url', 500)->nullable();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('department', 150)->nullable();
            $table->string('designation', 150)->nullable();
            $table->foreignUuid('school_class_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('school_section_id')->nullable()->constrained()->nullOnDelete();
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 100)->nullable();
            $table->integer('roll_number')->nullable();
            $table->foreignUuid('gate_id')->nullable()->constrained('security_gates')->nullOnDelete();
            $table->string('log_type', 20); // entry|exit
            $table->string('method', 20)->default('manual'); // qr|rfid|fingerprint|manual
            $table->timestampTz('occurred_at');
            $table->date('log_date');
            $table->string('status', 30)->default('normal'); // normal|late|reentry|early_departure|unauthorized_exit|after_hours_exit
            $table->string('late_level', 20)->nullable(); // late|very_late|extremely_late
            $table->string('exit_type', 20)->nullable(); // normal|early_departure|unauthorized
            $table->foreignUuid('gate_pass_id')->nullable()->constrained('security_gate_passes')->nullOnDelete();
            $table->boolean('attendance_synced')->default(false);
            $table->uuid('attendance_id')->nullable();
            $table->string('attendance_type', 30)->nullable();
            $table->timestampTz('parent_notified_at')->nullable();
            $table->timestampTz('alert_sent_at')->nullable();
            $table->boolean('is_primary_location')->nullable();
            $table->boolean('is_cross_location')->default(false);
            $table->boolean('left_by_bus')->nullable();
            $table->boolean('picked_by_parent')->nullable();
            $table->decimal('work_hours', 6, 2)->nullable();
            $table->decimal('overtime_hours', 6, 2)->nullable();
            $table->string('offline_uuid', 64)->nullable();
            $table->text('reason')->nullable();
            $table->text('notes')->nullable();
            $table->json('meta')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'log_date']);
            $table->index(['tenant_id', 'person_type', 'person_id', 'occurred_at']);
            $table->index(['tenant_id', 'gate_id', 'log_date']);
            $table->unique(['tenant_id', 'offline_uuid']);
        });

        Schema::create('security_late_slips', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUuid('gate_log_id')->nullable()->constrained('security_gate_logs')->nullOnDelete();
            $table->foreignUuid('gate_id')->nullable()->constrained('security_gates')->nullOnDelete();
            $table->string('slip_number', 40);
            $table->date('slip_date');
            $table->timestampTz('arrival_time');
            $table->string('late_level', 20)->nullable();
            $table->text('reason')->nullable();
            $table->string('gate_staff_signature', 150)->nullable();
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('issued'); // issued|confirmed|flagged
            $table->foreignUuid('teacher_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('teacher_confirmed_at')->nullable();
            $table->timestampTz('parent_notified_at')->nullable();
            $table->boolean('parent_meeting_required')->default(false);
            $table->unsignedInteger('print_count')->default(0);
            $table->timestampTz('last_printed_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'slip_number']);
            $table->index(['tenant_id', 'slip_date']);
            $table->index(['tenant_id', 'student_id', 'slip_date']);
        });

        Schema::create('security_student_releases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUuid('gate_log_id')->nullable()->constrained('security_gate_logs')->nullOnDelete();
            $table->foreignUuid('gate_pass_id')->nullable()->constrained('security_gate_passes')->nullOnDelete();
            $table->foreignUuid('gate_id')->nullable()->constrained('security_gates')->nullOnDelete();
            $table->timestampTz('released_at');
            $table->string('released_to_name', 150);
            $table->string('relation', 80);
            $table->string('id_type', 40)->nullable();
            $table->string('id_number', 80)->nullable();
            $table->boolean('id_verified')->default(false);
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->string('parent_contact', 40)->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'student_id']);
            $table->index(['tenant_id', 'released_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_student_releases');
        Schema::dropIfExists('security_late_slips');
        Schema::dropIfExists('security_gate_logs');
        Schema::dropIfExists('security_gate_pass_events');
        Schema::dropIfExists('security_gate_passes');
        Schema::dropIfExists('security_staff_location_assignments');
        Schema::dropIfExists('security_gates');
        Schema::dropIfExists('security_gate_settings');
    }
};
