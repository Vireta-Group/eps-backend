<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 11 (Library Management) — Section 3: Member Management.
     * Members (student/teacher/staff/guest with profile auto-link),
     * borrowing policies (per member type + class specific), special
     * limit overrides, status change history, library card templates
     * and issued/reissued cards (85.6 x 54mm standard card size).
     */
    public function up(): void
    {
        // ── Library Member ──────────────────────────────────────────
        Schema::create('library_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('member_id', 40); // Library specific ID (e.g. LIB-STU-00001)
            $table->string('member_type', 20)->default('student'); // student|teacher|staff|guest
            $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->foreignUuid('teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name_bn', 200)->nullable();
            $table->string('name_en', 200)->nullable();
            $table->string('photo_path', 500)->nullable();
            $table->foreignUuid('class_id')->nullable()->constrained('school_classes')->nullOnDelete();
            $table->foreignUuid('section_id')->nullable()->constrained('school_sections')->nullOnDelete();
            $table->string('roll_number', 40)->nullable();
            $table->string('department', 150)->nullable();
            $table->string('designation', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->date('membership_start_date')->nullable();
            $table->date('membership_expiry_date')->nullable();
            $table->string('status', 20)->default('active'); // active|inactive|suspended|blocked
            $table->text('status_reason')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'member_id']);
            $table->unique(['tenant_id', 'student_id']);
            $table->unique(['tenant_id', 'teacher_id']);
            $table->unique(['tenant_id', 'employee_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'member_type']);
            $table->index(['tenant_id', 'class_id']);
            $table->index(['tenant_id', 'user_id']);
            $table->index(['tenant_id', 'name_en']);
            $table->index(['tenant_id', 'name_bn']);
        });

        // ── Borrowing Policy (member type + optional class specific) ──
        Schema::create('library_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('member_type', 20)->default('student'); // student|teacher|staff|guest
            $table->foreignUuid('class_id')->nullable()->constrained('school_classes')->nullOnDelete();
            $table->unsignedInteger('max_books')->default(3);
            $table->unsignedInteger('max_days')->default(14);
            $table->unsignedInteger('max_renewals')->default(2);
            $table->decimal('fine_per_day', 10, 2)->default(2);
            $table->unsignedInteger('max_reservations')->default(2);
            $table->unsignedInteger('max_digital_borrowings')->nullable(); // null = use library setting
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'member_type', 'class_id']);
            $table->index(['tenant_id', 'is_active']);
        });

        // ── Special Limit Override (history preserved) ──────────────
        Schema::create('library_limit_overrides', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->unsignedInteger('max_books')->nullable();
            $table->unsignedInteger('max_days')->nullable();
            $table->unsignedInteger('max_renewals')->nullable();
            $table->unsignedInteger('max_reservations')->nullable();
            $table->unsignedInteger('max_digital_borrowings')->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('active'); // active|expired|revoked
            $table->uuid('granted_by')->nullable();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->uuid('revoked_by')->nullable();
            $table->text('revoke_reason')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'member_id', 'status']);
            $table->index(['tenant_id', 'expires_at']);
        });

        // ── Member Status Change History ────────────────────────────
        Schema::create('library_member_status_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->text('reason')->nullable();
            $table->uuid('changed_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'member_id', 'created_at']);
        });

        // ── Library Card Template (Front + Back design) ─────────────
        Schema::create('library_card_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->jsonb('front_layout')->nullable();
            $table->jsonb('back_layout')->nullable();
            $table->string('signature_path', 500)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_active']);
        });

        // ── Library Card (issue, reissue, invalidation history) ─────
        Schema::create('library_cards', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->foreignUuid('template_id')->nullable()->constrained('library_card_templates')->nullOnDelete();
            $table->string('card_number', 60);
            $table->string('barcode', 80);
            $table->string('qr_code', 100);
            $table->date('issue_date');
            $table->date('expiry_date')->nullable();
            $table->string('status', 20)->default('active'); // active|invalid|lost|reissued
            $table->decimal('reissue_fee', 10, 2)->nullable();
            $table->foreignUuid('reissued_from_card_id')->nullable()->constrained('library_cards')->nullOnDelete();
            $table->text('reissue_reason')->nullable();
            $table->timestampTz('invalidated_at')->nullable();
            $table->timestampTz('reissued_at')->nullable();
            $table->uuid('issued_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'card_number']);
            $table->unique(['tenant_id', 'barcode']);
            $table->unique('qr_code');
            $table->index(['tenant_id', 'member_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_cards');
        Schema::dropIfExists('library_card_templates');
        Schema::dropIfExists('library_member_status_histories');
        Schema::dropIfExists('library_limit_overrides');
        Schema::dropIfExists('library_policies');
        Schema::dropIfExists('library_members');
    }
};
