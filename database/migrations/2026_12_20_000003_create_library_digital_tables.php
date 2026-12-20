<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 11 (Library Management) — Section 2: Digital Resource.
     * Tenant library settings, digital resources (e-book/PDF/EPUB/audio/
     * video/link with DRM flags, license/access level, virus scan, cloud
     * storage), digital borrowings, reservation queue, online reading
     * progress/sessions/bookmarks/chapter analytics.
     */
    public function up(): void
    {
        // ── Library Settings (per tenant) ───────────────────────────
        Schema::create('library_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('digital_max_file_size_mb')->default(50);
            $table->boolean('virus_scan_enabled')->default(true);
            $table->unsignedInteger('digital_max_borrowings')->default(3);
            $table->unsignedInteger('digital_borrowing_period_days')->default(14);
            $table->unsignedInteger('digital_max_renewals')->default(2);
            $table->unsignedInteger('digital_reservation_expiry_days')->default(3);
            $table->unsignedInteger('digital_default_simultaneous_access')->default(1);
            $table->unsignedInteger('digital_default_time_limit_minutes')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();
        });

        // ── Digital Resource ────────────────────────────────────────
        Schema::create('library_digital_resources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 255);
            $table->string('title_bn', 255)->nullable();
            $table->string('author', 200)->nullable();
            $table->string('subject', 150)->nullable();
            $table->foreignUuid('category_id')->nullable()->constrained('library_categories')->nullOnDelete();
            $table->string('class_level', 100)->nullable();
            $table->string('file_type', 20); // pdf|epub|mobi|docx|ppt|mp4|link|mp3|image
            $table->string('file_name', 255)->nullable();
            $table->string('file_path', 500)->nullable();
            $table->string('external_url', 1000)->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('file_size_bytes')->nullable();
            $table->timestampTz('upload_date')->nullable();
            $table->string('source', 30)->default('custom'); // publisher|free_resource|custom
            $table->string('license_type', 30)->default('open_access'); // open_access|school_licensed|restricted_class_only
            $table->text('copyright_note')->nullable();
            $table->string('access_level', 30)->default('all_members'); // all_members|specific_class|teachers_only|admin_only
            $table->jsonb('class_ids')->nullable(); // specific class access
            $table->string('storage_disk', 30)->nullable();
            $table->string('virus_scan_status', 20)->default('pending'); // pending|clean|infected|skipped|failed
            $table->timestampTz('virus_scanned_at')->nullable();
            $table->text('virus_scan_details')->nullable();
            $table->unsignedInteger('max_simultaneous_access')->nullable();
            $table->unsignedInteger('total_pages')->nullable();
            $table->boolean('download_prevented')->default(true);
            $table->boolean('print_prevented')->default(true);
            $table->boolean('copy_prevented')->default(true);
            $table->boolean('screen_recording_detect')->default(false);
            $table->boolean('watermark_enabled')->default(true);
            $table->unsignedInteger('access_time_limit_minutes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'category_id']);
            $table->index(['tenant_id', 'file_type']);
            $table->index(['tenant_id', 'access_level']);
            $table->index(['tenant_id', 'license_type']);
            $table->index(['tenant_id', 'is_active']);
            $table->index(['tenant_id', 'created_at']);
        });

        // ── Digital Borrowing ───────────────────────────────────────
        Schema::create('library_digital_borrowings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('resource_id')->constrained('library_digital_resources')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->timestampTz('borrowed_at');
            $table->timestampTz('due_at');
            $table->timestampTz('returned_at')->nullable();
            $table->string('status', 20)->default('active'); // active|returned|expired
            $table->unsignedInteger('renewed_count')->default(0);
            $table->timestampsTz();

            $table->index(['tenant_id', 'resource_id', 'status']);
            $table->index(['tenant_id', 'member_id', 'status']);
            $table->index(['tenant_id', 'due_at']);
        });

        // ── Digital Reservation / Queue ─────────────────────────────
        Schema::create('library_digital_reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('resource_id')->constrained('library_digital_resources')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->unsignedInteger('queue_position')->default(0);
            $table->string('status', 20)->default('waiting'); // waiting|available|fulfilled|expired|cancelled
            $table->timestampTz('requested_at');
            $table->timestampTz('available_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('notified_at')->nullable();
            $table->timestampTz('expiry_reminded_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'resource_id', 'status', 'queue_position']);
            $table->index(['tenant_id', 'member_id', 'status']);
            $table->index(['tenant_id', 'expires_at']);
        });

        // ── Reading Progress (PDF page, EPUB position/font/theme, auto-save) ──
        Schema::create('library_reading_progress', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->foreignUuid('resource_id')->constrained('library_digital_resources')->cascadeOnDelete();
            $table->unsignedInteger('last_page')->nullable();
            $table->unsignedInteger('total_pages')->nullable();
            $table->decimal('progress_percent', 5, 2)->default(0);
            $table->string('last_position', 255)->nullable(); // EPUB CFI / scroll position
            $table->string('current_chapter', 255)->nullable();
            $table->string('current_section', 255)->nullable();
            $table->unsignedInteger('font_size')->nullable();
            $table->string('background_color', 30)->nullable();
            $table->string('reading_mode', 20)->nullable(); // light|dark|sepia
            $table->unsignedBigInteger('total_reading_seconds')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('last_read_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['member_id', 'resource_id']);
            $table->index(['tenant_id', 'resource_id']);
            $table->index(['tenant_id', 'last_read_at']);
        });

        // ── Reading Session (time-limited access grant + duration tracking) ──
        Schema::create('library_reading_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->foreignUuid('resource_id')->constrained('library_digital_resources')->cascadeOnDelete();
            $table->foreignUuid('borrowing_id')->nullable()->constrained('library_digital_borrowings')->nullOnDelete();
            $table->string('token', 100)->unique();
            $table->timestampTz('started_at');
            $table->timestampTz('last_activity_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->unsignedBigInteger('duration_seconds')->default(0);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'member_id', 'resource_id']);
            $table->index(['tenant_id', 'resource_id', 'started_at']);
            $table->index(['tenant_id', 'expires_at']);
        });

        // ── Reading Bookmark ────────────────────────────────────────
        Schema::create('library_reading_bookmarks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->foreignUuid('resource_id')->constrained('library_digital_resources')->cascadeOnDelete();
            $table->unsignedInteger('page_number')->nullable();
            $table->string('position', 255)->nullable();
            $table->string('chapter', 255)->nullable();
            $table->string('label', 200)->nullable();
            $table->text('note')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'member_id', 'resource_id']);
        });

        // ── Chapter / Section Reading Log (popular chapter analytics) ──
        Schema::create('library_reading_chapter_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('library_members')->cascadeOnDelete();
            $table->foreignUuid('resource_id')->constrained('library_digital_resources')->cascadeOnDelete();
            $table->string('chapter_name', 255);
            $table->string('section_name', 255)->nullable();
            $table->unsignedInteger('read_count')->default(1);
            $table->unsignedBigInteger('duration_seconds')->default(0);
            $table->timestampTz('first_read_at')->nullable();
            $table->timestampTz('last_read_at')->nullable();
            $table->timestampsTz();

            $table->unique(['member_id', 'resource_id', 'chapter_name']);
            $table->index(['tenant_id', 'resource_id', 'chapter_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_reading_chapter_logs');
        Schema::dropIfExists('library_reading_bookmarks');
        Schema::dropIfExists('library_reading_sessions');
        Schema::dropIfExists('library_reading_progress');
        Schema::dropIfExists('library_digital_reservations');
        Schema::dropIfExists('library_digital_borrowings');
        Schema::dropIfExists('library_digital_resources');
        Schema::dropIfExists('library_settings');
    }
};
