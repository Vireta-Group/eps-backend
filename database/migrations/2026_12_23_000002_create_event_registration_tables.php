<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 15 (Event Management) - Phase 2: Event Registration
     * Public/internal registration forms, participants with categories and waiting list,
     * entry passes (QR/barcode + pass types), entry gates, attendance scan logs,
     * group communications and bulk import batches.
     */
    public function up(): void
    {
        Schema::create('event_registration_forms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->unique()->constrained('events')->cascadeOnDelete();
            $table->string('public_token', 80)->unique();
            $table->string('status', 20)->default('draft'); // draft|open|closed
            $table->timestampTz('opens_at')->nullable();
            $table->timestampTz('closes_at')->nullable();
            $table->unsignedInteger('capacity_limit')->nullable();
            $table->decimal('fee_amount', 14, 2)->default(0);
            $table->string('currency', 8)->default('BDT');
            $table->boolean('allow_waiting_list')->default(true);
            $table->unsignedInteger('waiting_confirm_deadline_hours')->default(24);
            $table->boolean('require_consent')->default(true);
            $table->text('consent_text')->nullable();
            $table->text('instructions')->nullable();
            $table->text('cancellation_policy')->nullable();
            $table->jsonb('custom_fields')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('event_participants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('form_id')->nullable()->constrained('event_registration_forms')->nullOnDelete();
            $table->string('registration_number', 40);
            $table->string('participant_type', 30)->default('external_guest'); // student|parent|alumni|external_guest|competitor|staff
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->string('student_code', 50)->nullable();
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('photo_url', 500)->nullable();
            $table->foreignUuid('school_class_id')->nullable()->constrained('school_classes')->nullOnDelete();
            $table->foreignUuid('school_section_id')->nullable()->constrained('school_sections')->nullOnDelete();
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 100)->nullable();
            $table->string('age_group', 50)->nullable();
            $table->string('team_name', 150)->nullable();
            $table->string('event_category', 60)->nullable();
            $table->string('tshirt_size', 20)->nullable();
            $table->string('food_preference', 20)->nullable(); // veg|non_veg
            $table->string('emergency_contact_name', 150)->nullable();
            $table->string('emergency_contact_phone', 30)->nullable();
            $table->string('emergency_contact_relation', 80)->nullable();
            $table->jsonb('custom_field_values')->nullable();
            $table->boolean('consent_accepted')->default(false);
            $table->timestampTz('consent_accepted_at')->nullable();
            $table->string('source', 20)->default('public'); // public|internal|one_click|class_bulk|admin_manual|import
            $table->foreignUuid('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('confirmed'); // confirmed|waiting|offered|cancelled
            $table->unsignedInteger('waiting_list_position')->nullable();
            $table->timestampTz('waiting_notified_at')->nullable();
            $table->timestampTz('waiting_confirm_deadline')->nullable();
            $table->timestampTz('offered_at')->nullable();
            $table->timestampTz('promoted_at')->nullable();
            $table->timestampTz('registered_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('payment_status', 20)->default('not_required'); // not_required|unpaid|paid|waived|refunded
            $table->decimal('payment_amount', 14, 2)->default(0);
            $table->string('payment_reference', 100)->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->string('attendance_status', 20)->default('not_attended'); // not_attended|checked_in
            $table->timestampTz('checked_in_at')->nullable();
            $table->uuid('check_in_gate_id')->nullable();
            $table->string('seat_number', 30)->nullable();
            $table->string('pass_type', 30)->nullable();
            $table->timestampTz('confirmation_email_sent_at')->nullable();
            $table->timestampTz('confirmation_sms_sent_at')->nullable();
            $table->timestampTz('confirmation_push_sent_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'registration_number']);
            $table->index(['tenant_id', 'event_id', 'status']);
            $table->index(['tenant_id', 'event_id', 'participant_type']);
            $table->index(['tenant_id', 'event_id', 'payment_status']);
            $table->index(['tenant_id', 'event_id', 'attendance_status']);
            $table->index(['tenant_id', 'event_id', 'registered_at']);
            $table->index(['tenant_id', 'email']);
            $table->index(['tenant_id', 'phone']);
        });

        Schema::create('event_entry_passes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('participant_id')->unique()->constrained('event_participants')->cascadeOnDelete();
            $table->string('pass_number', 50);
            $table->string('pass_type', 30)->default('general'); // general|vip|competitor|staff_volunteer|guest|media
            $table->string('color', 20)->nullable();
            $table->jsonb('access_levels')->nullable();
            $table->string('qr_code', 255)->unique();
            $table->string('barcode', 80)->nullable();
            $table->string('status', 20)->default('active'); // active|used|revoked|expired
            $table->string('seat_number', 30)->nullable();
            $table->timestampTz('valid_from')->nullable();
            $table->timestampTz('valid_until')->nullable();
            $table->text('instructions')->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('email_sent_at')->nullable();
            $table->timestampTz('printed_at')->nullable();
            $table->unsignedInteger('scan_count')->default(0);
            $table->timestampTz('last_scanned_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'pass_number']);
            $table->index(['tenant_id', 'event_id', 'status']);
            $table->index(['tenant_id', 'event_id', 'pass_type']);
        });

        Schema::create('event_entry_gates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('code', 40);
            $table->string('location', 150)->nullable();
            $table->foreignUuid('scanner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['event_id', 'code']);
            $table->index(['tenant_id', 'event_id']);
        });

        Schema::create('event_attendance_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('gate_id')->nullable()->constrained('event_entry_gates')->nullOnDelete();
            $table->string('gate_name', 120)->nullable();
            $table->foreignUuid('participant_id')->nullable()->constrained('event_participants')->nullOnDelete();
            $table->foreignUuid('pass_id')->nullable()->constrained('event_entry_passes')->nullOnDelete();
            $table->string('scanned_code', 255)->nullable();
            $table->string('result', 20); // valid|invalid|already_used|expired
            $table->foreignUuid('scanned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('device_info', 255)->nullable();
            $table->string('photo_url', 500)->nullable();
            $table->timestampTz('scanned_at');
            $table->boolean('is_offline_sync')->default(false);
            $table->timestampTz('offline_captured_at')->nullable();
            $table->string('message', 255)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'scanned_at']);
            $table->index(['tenant_id', 'event_id', 'result']);
            $table->index(['tenant_id', 'gate_id']);
        });

        Schema::create('event_communications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('channel', 20)->default('email'); // email|sms|push|all
            $table->string('type', 30)->default('update'); // update|reminder|cancellation|change|group
            $table->string('subject', 200)->nullable();
            $table->text('body');
            $table->unsignedInteger('recipient_count')->default(0);
            $table->jsonb('recipient_ids')->nullable();
            $table->jsonb('filters')->nullable();
            $table->string('status', 20)->default('sent');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'type']);
        });

        Schema::create('event_registration_import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('filename', 255)->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('imported')->default(0);
            $table->unsignedInteger('waiting')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->jsonb('errors')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_registration_import_batches');
        Schema::dropIfExists('event_communications');
        Schema::dropIfExists('event_attendance_logs');
        Schema::dropIfExists('event_entry_gates');
        Schema::dropIfExists('event_entry_passes');
        Schema::dropIfExists('event_participants');
        Schema::dropIfExists('event_registration_forms');
    }
};
