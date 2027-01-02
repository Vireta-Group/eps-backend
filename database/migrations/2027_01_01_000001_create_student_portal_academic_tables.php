<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 22 Student Portal - Phase 1: Academic Dashboard, Attendance,
     * Class Routine and Homework support tables.
     *
     * The portal consumes existing academic/attendance/exam/library/canteen
     * data. Only the routine and homework source tables are added here because
     * they are not present in the base academic schema.
     */
    public function up(): void
    {
        Schema::create('class_routines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('academic_year_id')->nullable()->constrained('academic_years')->nullOnDelete();
            $table->foreignUuid('school_class_id')->constrained('school_classes')->cascadeOnDelete();
            $table->foreignUuid('school_section_id')->nullable()->constrained('school_sections')->nullOnDelete();
            $table->unsignedTinyInteger('day_of_week'); // 0=Sunday ... 6=Saturday
            $table->unsignedSmallInteger('period_no');
            $table->string('period_name', 100)->nullable();
            $table->string('period_name_bn', 150)->nullable();
            $table->time('start_time');
            $table->time('end_time');
            $table->foreignUuid('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
            $table->foreignUuid('teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            $table->foreignUuid('substitute_teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            $table->string('room', 100)->nullable();
            $table->boolean('is_break')->default(false);
            $table->boolean('is_assembly')->default(false);
            $table->boolean('is_online')->default(false);
            $table->string('online_platform', 40)->nullable(); // zoom|google_meet|other
            $table->string('online_class_url', 500)->nullable();
            $table->text('substitute_note')->nullable();
            $table->text('change_note')->nullable();
            $table->timestampTz('changed_at')->nullable();
            $table->boolean('is_published')->default(true);
            $table->string('status', 20)->default('active');
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'school_class_id', 'school_section_id', 'day_of_week'], 'class_routines_class_day_idx');
            $table->index(['tenant_id', 'day_of_week', 'period_no'], 'class_routines_day_period_idx');
            $table->index(['tenant_id', 'status'], 'class_routines_status_idx');
            $table->index(['tenant_id', 'academic_year_id'], 'class_routines_year_idx');
        });

        Schema::create('homework_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('academic_year_id')->nullable()->constrained('academic_years')->nullOnDelete();
            $table->foreignUuid('school_class_id')->nullable()->constrained('school_classes')->nullOnDelete();
            $table->foreignUuid('school_section_id')->nullable()->constrained('school_sections')->nullOnDelete();
            $table->foreignUuid('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
            $table->foreignUuid('teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            $table->string('title', 300);
            $table->text('description')->nullable();
            $table->text('instructions')->nullable();
            $table->string('homework_type', 30)->default('written'); // written|project|presentation|research
            $table->date('assigned_date');
            $table->date('due_date');
            $table->time('due_time')->nullable();
            $table->decimal('total_marks', 8, 2)->nullable();
            $table->json('attachment_files')->nullable();
            $table->json('rubric')->nullable();
            $table->string('submission_type', 20)->default('both'); // text|file|both
            $table->json('allowed_file_types')->nullable();
            $table->unsignedInteger('max_file_size_kb')->nullable();
            $table->text('late_submission_rules')->nullable();
            $table->boolean('allow_late_submission')->default(false);
            $table->decimal('late_penalty_percent', 5, 2)->nullable();
            $table->boolean('allow_resubmit')->default(false);
            $table->string('status', 20)->default('published'); // draft|published|closed
            $table->timestampTz('published_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'school_class_id', 'school_section_id', 'due_date'], 'homework_class_due_idx');
            $table->index(['tenant_id', 'subject_id', 'due_date'], 'homework_subject_due_idx');
            $table->index(['tenant_id', 'status'], 'homework_status_idx');
            $table->index(['tenant_id', 'assigned_date'], 'homework_assigned_idx');
        });

        Schema::create('homework_submissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('homework_id')->constrained('homework_assignments')->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('status', 30)->default('draft'); // draft|submitted|late_submitted|graded
            $table->longText('submission_text')->nullable();
            $table->json('files')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->boolean('is_late')->default(false);
            $table->decimal('marks_obtained', 8, 2)->nullable();
            $table->string('grade', 20)->nullable();
            $table->text('feedback')->nullable();
            $table->string('annotated_file', 500)->nullable();
            $table->timestampTz('graded_at')->nullable();
            $table->foreignUuid('graded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('resubmit_count')->default(0);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['homework_id', 'student_id'], 'homework_submission_unique');
            $table->index(['tenant_id', 'student_id', 'status'], 'homework_submission_student_idx');
            $table->index(['tenant_id', 'homework_id', 'status'], 'homework_submission_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('homework_submissions');
        Schema::dropIfExists('homework_assignments');
        Schema::dropIfExists('class_routines');
    }
};
