<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cctv_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('storage_total_gb', 12, 4)->default(1000);
            $table->decimal('storage_used_gb', 12, 4)->default(0);
            $table->unsignedSmallInteger('retention_days')->default(30);
            $table->unsignedSmallInteger('low_storage_threshold_percent')->default(80);
            $table->string('storage_full_action', 20)->default('alert'); // alert|delete_oldest
            $table->boolean('cloud_enabled')->default(false);
            $table->decimal('cloud_storage_total_gb', 12, 4)->nullable();
            $table->decimal('cloud_storage_used_gb', 12, 4)->nullable();
            $table->unsignedSmallInteger('heartbeat_timeout_minutes')->default(5);
            $table->boolean('auto_quality_detection')->default(false);
            $table->boolean('offline_alert_enabled')->default(true);
            $table->string('default_quality', 20)->default('high'); // high|medium|low
            $table->unsignedSmallInteger('default_fps')->default(15); // 15|30
            $table->string('default_compression', 10)->default('h264'); // h264|h265
            $table->boolean('night_vision_auto')->default(true);
            $table->timestampTz('low_storage_alerted_at')->nullable();
            $table->timestampTz('storage_full_alerted_at')->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        Schema::create('cctv_floor_maps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('building', 150)->nullable();
            $table->string('floor', 50)->nullable();
            $table->string('image_url', 500)->nullable();
            $table->unsignedSmallInteger('map_width')->nullable();
            $table->unsignedSmallInteger('map_height')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('cctv_cameras', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('camera_code', 40);
            $table->string('name', 150);
            $table->string('location_type', 40)->default('custom'); // main_gate|side_gate|corridor|classroom|library|canteen|playground|parking|principal_office|staff_room|lab|hostel_common|custom
            $table->string('location_details', 200)->nullable();
            $table->text('coverage_area')->nullable();
            $table->string('camera_type', 20)->default('ip'); // ip|analog|ptz|fisheye|dome|bullet
            $table->string('resolution', 20)->default('1080p'); // 720p|1080p|4k
            $table->string('environment', 20)->default('indoor'); // indoor|outdoor
            $table->string('ip_address', 100)->nullable();
            $table->string('rtsp_url', 500)->nullable();
            $table->string('username', 150)->nullable();
            $table->text('password')->nullable();
            $table->text('dvr_nvr_info')->nullable();
            $table->date('installation_date')->nullable();
            $table->foreignUuid('floor_map_id')->nullable()->constrained('cctv_floor_maps')->nullOnDelete();
            $table->decimal('map_x', 8, 2)->nullable();
            $table->decimal('map_y', 8, 2)->nullable();
            $table->decimal('coverage_radius', 8, 2)->nullable();
            $table->json('coverage_polygon')->nullable();
            $table->foreignUuid('school_class_id')->nullable()->constrained('school_classes')->nullOnDelete();
            $table->foreignUuid('school_section_id')->nullable()->constrained('school_sections')->nullOnDelete();
            $table->boolean('is_wireless')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('status', 20)->default('online'); // online|offline|maintenance|faulty
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampTz('status_updated_at')->nullable();
            $table->timestampTz('offline_alerted_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'camera_code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'location_type']);
            $table->index(['tenant_id', 'floor_map_id']);
            $table->index(['tenant_id', 'school_section_id']);
        });

        Schema::create('cctv_maintenance_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('camera_id')->constrained('cctv_cameras')->cascadeOnDelete();
            $table->string('maintenance_type', 30)->default('inspection'); // inspection|cleaning|repair|replacement|firmware_update|other
            $table->text('description')->nullable();
            $table->date('performed_at');
            $table->string('performed_by', 150)->nullable();
            $table->decimal('cost', 12, 2)->nullable();
            $table->date('next_maintenance_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'camera_id']);
        });

        Schema::create('cctv_blind_spots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('floor_map_id')->nullable()->constrained('cctv_floor_maps')->nullOnDelete();
            $table->foreignUuid('camera_id')->nullable()->constrained('cctv_cameras')->nullOnDelete();
            $table->string('label', 150);
            $table->text('description')->nullable();
            $table->decimal('map_x', 8, 2)->nullable();
            $table->decimal('map_y', 8, 2)->nullable();
            $table->decimal('area_radius', 8, 2)->nullable();
            $table->string('status', 20)->default('open'); // open|monitored|resolved
            $table->foreignUuid('identified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'floor_map_id']);
        });

        Schema::create('cctv_camera_permissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('camera_id')->nullable()->constrained('cctv_cameras')->nullOnDelete();
            $table->string('role_slug', 100)->nullable();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('can_view')->default(true);
            $table->boolean('can_control_ptz')->default(false);
            $table->boolean('can_export_clip')->default(false);
            $table->boolean('can_share_clip')->default(false);
            $table->text('notes')->nullable();
            $table->foreignUuid('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'user_id']);
            $table->index(['tenant_id', 'role_slug']);
        });

        Schema::create('cctv_ptz_presets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('camera_id')->constrained('cctv_cameras')->cascadeOnDelete();
            $table->string('name', 100);
            $table->unsignedTinyInteger('preset_number')->nullable();
            $table->decimal('pan', 8, 2)->nullable();
            $table->decimal('tilt', 8, 2)->nullable();
            $table->decimal('zoom', 8, 2)->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'camera_id']);
        });

        Schema::create('cctv_ptz_patrols', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('camera_id')->constrained('cctv_cameras')->cascadeOnDelete();
            $table->string('name', 100);
            $table->json('steps')->nullable();
            $table->unsignedSmallInteger('interval_seconds')->default(30);
            $table->boolean('is_active')->default(false);
            $table->timestampTz('last_started_at')->nullable();
            $table->timestampTz('last_stopped_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'camera_id']);
        });

        Schema::create('cctv_layouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 100);
            $table->string('layout_type', 20)->default('2x2'); // 1x1|2x2|3x3|4x4|custom
            $table->unsignedSmallInteger('grid_rows')->default(2);
            $table->unsignedSmallInteger('grid_cols')->default(2);
            $table->json('camera_slots')->nullable(); // [{slot,row,col,camera_id}]
            $table->boolean('auto_rotation')->default(false);
            $table->unsignedSmallInteger('rotation_seconds')->default(10);
            $table->boolean('fullscreen_default')->default(false);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_shared')->default(false);
            $table->timestampsTz();

            $table->index(['tenant_id', 'user_id']);
        });

        Schema::create('cctv_recording_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('camera_id')->constrained('cctv_cameras')->cascadeOnDelete();
            $table->string('name', 150)->nullable();
            $table->string('recording_type', 20)->default('continuous'); // continuous|schedule|motion|event
            $table->string('schedule_mode', 20)->nullable(); // school_hours|night_mode|custom
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->json('custom_days')->nullable();
            $table->json('event_types')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'camera_id']);
        });

        Schema::create('cctv_recording_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('camera_id')->unique()->constrained('cctv_cameras')->cascadeOnDelete();
            $table->string('quality', 20)->default('high'); // high|medium|low
            $table->unsignedSmallInteger('fps')->default(15); // 15|30
            $table->string('compression', 10)->default('h264'); // h264|h265
            $table->boolean('night_vision_auto')->default(true);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        Schema::create('cctv_recordings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('camera_id')->constrained('cctv_cameras')->cascadeOnDelete();
            $table->foreignUuid('recording_schedule_id')->nullable()->constrained('cctv_recording_schedules')->nullOnDelete();
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('file_url', 500)->nullable();
            $table->decimal('file_size_mb', 10, 2)->default(0);
            $table->string('storage_type', 20)->default('local'); // local|cloud
            $table->string('quality', 20)->nullable();
            $table->unsignedSmallInteger('fps')->nullable();
            $table->string('compression', 10)->nullable();
            $table->boolean('is_preserved')->default(false);
            $table->timestampTz('preserved_at')->nullable();
            $table->foreignUuid('preserved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('preserve_label', 150)->nullable();
            $table->string('status', 20)->default('available'); // available|deleted|archived
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deletion_reason', 100)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'camera_id', 'started_at']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('security_incidents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('incident_code', 40);
            $table->timestampTz('occurred_at');
            $table->foreignUuid('camera_id')->nullable()->constrained('cctv_cameras')->nullOnDelete();
            $table->string('location', 200)->nullable();
            $table->string('incident_type', 40); // unauthorized_entry|suspicious_activity|physical_altercation|theft_vandalism|accident_injury|fire_smoke|medical_emergency|security_breach|custom
            $table->string('custom_type', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('involved_person', 200)->nullable();
            $table->foreignUuid('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('severity', 20)->default('medium'); // low|medium|high|critical
            $table->timestampTz('video_clip_start_at')->nullable();
            $table->timestampTz('video_clip_end_at')->nullable();
            $table->string('photo_evidence_url', 500)->nullable();
            $table->text('action_taken')->nullable();
            $table->string('status', 20)->default('open'); // open|under_investigation|resolved|closed
            $table->foreignUuid('investigator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('investigation_started_at')->nullable();
            $table->text('final_report')->nullable();
            $table->timestampTz('final_report_generated_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'incident_code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'incident_type']);
            $table->index(['tenant_id', 'occurred_at']);
            $table->index(['tenant_id', 'severity']);
        });

        Schema::create('security_incident_evidence', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('incident_id')->constrained('security_incidents')->cascadeOnDelete();
            $table->foreignUuid('camera_id')->nullable()->constrained('cctv_cameras')->nullOnDelete();
            $table->string('evidence_type', 20)->default('photo'); // photo|video_clip|document|other
            $table->string('title', 150)->nullable();
            $table->text('description')->nullable();
            $table->string('file_url', 500)->nullable();
            $table->timestampTz('clip_start_at')->nullable();
            $table->timestampTz('clip_end_at')->nullable();
            $table->boolean('is_preserved')->default(true);
            $table->string('tamper_hash', 64)->nullable();
            $table->string('hash_algorithm', 20)->default('sha256');
            $table->string('shared_with', 200)->nullable();
            $table->text('share_reference')->nullable();
            $table->timestampTz('shared_at')->nullable();
            $table->foreignUuid('shared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('download_count')->default(0);
            $table->timestampTz('last_downloaded_at')->nullable();
            $table->foreignUuid('last_downloaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'incident_id']);
        });

        Schema::create('security_incident_investigation_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('incident_id')->constrained('security_incidents')->cascadeOnDelete();
            $table->text('note');
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'incident_id']);
        });

        Schema::create('security_incident_followups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('incident_id')->constrained('security_incidents')->cascadeOnDelete();
            $table->string('action', 200);
            $table->text('details')->nullable();
            $table->foreignUuid('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('responsible_name', 150)->nullable();
            $table->date('due_date')->nullable();
            $table->string('status', 20)->default('pending'); // pending|in_progress|completed
            $table->timestampTz('completed_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'incident_id']);
        });

        Schema::create('cctv_access_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('camera_id')->nullable()->constrained('cctv_cameras')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 150)->nullable();
            $table->string('role_slug', 100)->nullable();
            $table->string('action', 40);
            $table->boolean('permitted')->default(true);
            $table->string('reason', 200)->nullable();
            $table->foreignUuid('incident_id')->nullable()->constrained('security_incidents')->nullOnDelete();
            $table->string('ip_address', 60)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('session_id', 100)->nullable();
            $table->timestampTz('accessed_at');
            $table->timestampsTz();

            $table->index(['tenant_id', 'accessed_at']);
            $table->index(['tenant_id', 'camera_id']);
            $table->index(['tenant_id', 'permitted']);
            $table->index(['tenant_id', 'user_id']);
        });

        Schema::create('cctv_health_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('camera_id')->constrained('cctv_cameras')->cascadeOnDelete();
            $table->string('status', 20); // online|offline
            $table->timestampTz('checked_at');
            $table->string('quality_status', 20)->default('ok'); // ok|blurry|black|no_signal|unknown
            $table->boolean('is_flagged')->default(false);
            $table->boolean('is_blurry')->default(false);
            $table->boolean('is_black')->default(false);
            $table->unsignedTinyInteger('battery_percent')->nullable();
            $table->string('battery_status', 30)->nullable();
            $table->string('storage_status', 30)->nullable(); // ok|low|full|not_recording|unknown
            $table->decimal('storage_used_percent', 5, 2)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('source', 20)->default('manual'); // manual|auto|api
            $table->text('notes')->nullable();
            $table->json('raw_payload')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'camera_id', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cctv_health_checks');
        Schema::dropIfExists('cctv_access_logs');
        Schema::dropIfExists('security_incident_followups');
        Schema::dropIfExists('security_incident_investigation_notes');
        Schema::dropIfExists('security_incident_evidence');
        Schema::dropIfExists('security_incidents');
        Schema::dropIfExists('cctv_recordings');
        Schema::dropIfExists('cctv_recording_settings');
        Schema::dropIfExists('cctv_recording_schedules');
        Schema::dropIfExists('cctv_layouts');
        Schema::dropIfExists('cctv_ptz_patrols');
        Schema::dropIfExists('cctv_ptz_presets');
        Schema::dropIfExists('cctv_camera_permissions');
        Schema::dropIfExists('cctv_blind_spots');
        Schema::dropIfExists('cctv_maintenance_records');
        Schema::dropIfExists('cctv_cameras');
        Schema::dropIfExists('cctv_floor_maps');
        Schema::dropIfExists('cctv_settings');
    }
};
