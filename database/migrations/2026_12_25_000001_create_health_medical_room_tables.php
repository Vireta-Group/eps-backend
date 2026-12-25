<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_visits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('visit_code', 50);
            $table->date('visit_date');
            $table->string('visit_time', 5)->nullable();
            $table->string('patient_type', 20);
            $table->uuid('patient_id')->nullable();
            $table->string('patient_code', 50)->nullable();
            $table->string('patient_name', 150);
            $table->text('patient_photo_url')->nullable();
            $table->string('patient_gender', 20)->nullable();
            $table->date('patient_dob')->nullable();
            $table->string('blood_group', 10)->nullable();
            $table->json('known_allergies')->nullable();
            $table->json('chronic_conditions')->nullable();
            $table->uuid('school_class_id')->nullable();
            $table->string('class_name', 100)->nullable();
            $table->uuid('school_section_id')->nullable();
            $table->string('section_name', 100)->nullable();
            $table->string('department', 100)->nullable();
            $table->string('designation', 100)->nullable();
            $table->string('visit_type', 30);
            $table->foreignUuid('referred_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('referred_by_name', 150)->nullable();
            $table->text('chief_complaint');
            $table->string('symptom_duration', 100)->nullable();
            $table->decimal('temperature', 4, 1)->nullable();
            $table->string('temperature_unit', 2)->default('C');
            $table->unsignedSmallInteger('bp_systolic')->nullable();
            $table->unsignedSmallInteger('bp_diastolic')->nullable();
            $table->unsignedSmallInteger('pulse_rate')->nullable();
            $table->unsignedSmallInteger('respiratory_rate')->nullable();
            $table->decimal('oxygen_saturation', 5, 2)->nullable();
            $table->decimal('blood_glucose', 6, 2)->nullable();
            $table->decimal('weight_kg', 5, 1)->nullable();
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->decimal('bmi', 4, 1)->nullable();
            $table->string('status', 30)->default('active');
            $table->foreignUuid('attended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'visit_code']);
            $table->index(['tenant_id', 'visit_date']);
            $table->index(['tenant_id', 'patient_type', 'patient_id']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('health_visit_queues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visit_id')->unique()->constrained('health_visits')->cascadeOnDelete();
            $table->date('queue_date');
            $table->unsignedInteger('token_number');
            $table->string('token_code', 30);
            $table->string('priority', 20)->default('normal');
            $table->string('status', 20)->default('waiting');
            $table->timestampTz('queued_at');
            $table->timestampTz('called_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->unsignedInteger('estimated_wait_minutes')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'queue_date', 'token_number']);
            $table->index(['tenant_id', 'queue_date', 'status']);
        });

        Schema::create('health_diagnoses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visit_id')->unique()->constrained('health_visits')->cascadeOnDelete();
            $table->string('primary_diagnosis', 255);
            $table->string('icd_code', 20)->nullable();
            $table->text('secondary_diagnosis')->nullable();
            $table->string('category', 40);
            $table->string('severity', 20)->default('mild');
            $table->text('clinical_notes')->nullable();
            $table->text('differential_diagnosis')->nullable();
            $table->foreignUuid('diagnosed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'category']);
            $table->index(['tenant_id', 'severity']);
        });

        Schema::create('health_treatments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visit_id')->unique()->constrained('health_visits')->cascadeOnDelete();
            $table->text('treatment_plan')->nullable();
            $table->string('treatment_type', 30);
            $table->string('procedure_type', 30)->nullable();
            $table->string('procedure_name', 200)->nullable();
            $table->text('treatment_notes')->nullable();
            $table->text('response_to_treatment')->nullable();
            $table->boolean('follow_up_required')->default(false);
            $table->date('follow_up_date')->nullable();
            $table->unsignedInteger('rest_duration_minutes')->nullable();
            $table->foreignUuid('treated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'treatment_type']);
        });

        Schema::create('health_rest_beds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('bed_number', 30);
            $table->string('room_name', 100)->default('Medical Room');
            $table->string('bed_type', 30)->default('general');
            $table->string('status', 20)->default('available');
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'bed_number']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('health_rest_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visit_id')->nullable()->constrained('health_visits')->nullOnDelete();
            $table->foreignUuid('bed_id')->nullable()->constrained('health_rest_beds')->nullOnDelete();
            $table->string('bed_number', 30)->nullable();
            $table->string('patient_type', 20);
            $table->uuid('patient_id')->nullable();
            $table->string('patient_name', 150);
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 100)->nullable();
            $table->string('department', 100)->nullable();
            $table->timestampTz('started_at');
            $table->unsignedInteger('expected_duration_minutes')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->string('status', 20)->default('resting');
            $table->text('discharge_notes')->nullable();
            $table->foreignUuid('discharged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('parent_notified_at')->nullable();
            $table->timestampTz('teacher_notified_at')->nullable();
            $table->json('notification_result')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'started_at']);
            $table->index(['tenant_id', 'patient_type', 'patient_id']);
        });

        Schema::create('health_medicines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('medicine_code', 50);
            $table->string('name', 150);
            $table->string('generic_name', 150)->nullable();
            $table->string('brand_name', 150)->nullable();
            $table->string('category', 40);
            $table->string('dosage_form', 30);
            $table->string('strength', 100)->nullable();
            $table->string('unit', 30)->default('pcs');
            $table->decimal('min_stock_level', 10, 2)->default(0);
            $table->decimal('max_stock_level', 10, 2)->nullable();
            $table->decimal('reorder_quantity', 10, 2)->nullable();
            $table->string('storage_requirement', 30)->default('room_temperature');
            $table->boolean('prescription_required')->default(false);
            $table->boolean('is_controlled')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'medicine_code']);
            $table->index(['tenant_id', 'category']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('health_medicine_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('medicine_id')->constrained('health_medicines')->cascadeOnDelete();
            $table->string('batch_number', 80);
            $table->string('supplier_name', 150)->nullable();
            $table->date('purchase_date')->nullable();
            $table->date('manufacturing_date')->nullable();
            $table->date('expiry_date');
            $table->decimal('received_quantity', 10, 2);
            $table->decimal('current_quantity', 10, 2);
            $table->decimal('unit_price', 10, 2)->nullable();
            $table->decimal('total_cost', 12, 2)->nullable();
            $table->string('invoice_number', 80)->nullable();
            $table->text('invoice_url')->nullable();
            $table->foreignUuid('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('quality_check', 20)->default('ok');
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'medicine_id', 'batch_number']);
            $table->index(['tenant_id', 'medicine_id', 'expiry_date']);
            $table->index(['tenant_id', 'expiry_date']);
        });

        Schema::create('health_prescriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visit_id')->constrained('health_visits')->cascadeOnDelete();
            $table->string('prescription_code', 50);
            $table->string('patient_type', 20);
            $table->uuid('patient_id')->nullable();
            $table->string('patient_name', 150);
            $table->boolean('allergy_alert')->default(false);
            $table->text('allergy_check_notes')->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignUuid('prescribed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'prescription_code']);
            $table->index(['tenant_id', 'visit_id']);
        });

        Schema::create('health_prescription_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('prescription_id')->constrained('health_prescriptions')->cascadeOnDelete();
            $table->foreignUuid('medicine_id')->nullable()->constrained('health_medicines')->nullOnDelete();
            $table->string('medicine_name', 200);
            $table->string('dosage', 100);
            $table->string('frequency', 100);
            $table->string('duration', 100);
            $table->string('route', 20)->default('oral');
            $table->text('special_instructions')->nullable();
            $table->decimal('quantity', 10, 2)->nullable();
            $table->boolean('is_otc')->default(false);
            $table->boolean('is_controlled')->default(false);
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'prescription_id']);
            $table->index(['tenant_id', 'medicine_id']);
        });

        Schema::create('health_dispensings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('dispensing_code', 50);
            $table->foreignUuid('prescription_id')->nullable()->constrained('health_prescriptions')->nullOnDelete();
            $table->foreignUuid('prescription_item_id')->nullable()->constrained('health_prescription_items')->nullOnDelete();
            $table->foreignUuid('visit_id')->nullable()->constrained('health_visits')->nullOnDelete();
            $table->string('patient_type', 20);
            $table->uuid('patient_id')->nullable();
            $table->string('patient_name', 150);
            $table->foreignUuid('medicine_id')->nullable()->constrained('health_medicines')->nullOnDelete();
            $table->string('medicine_name', 200);
            $table->foreignUuid('batch_id')->nullable()->constrained('health_medicine_batches')->nullOnDelete();
            $table->string('batch_number', 80)->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('quantity_dispensed', 10, 2);
            $table->text('dosage_instructions')->nullable();
            $table->string('prescription_type', 20)->default('otc');
            $table->boolean('is_controlled')->default(false);
            $table->foreignUuid('dispensed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('prescribed_by_name', 150)->nullable();
            $table->boolean('patient_acknowledgement')->default(false);
            $table->timestampTz('dispensed_at');
            $table->text('notes')->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('verified_at')->nullable();
            $table->string('witness_name', 150)->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'dispensing_code']);
            $table->index(['tenant_id', 'dispensed_at']);
            $table->index(['tenant_id', 'medicine_id']);
            $table->index(['tenant_id', 'patient_type', 'patient_id']);
            $table->index(['tenant_id', 'is_controlled']);
        });

        Schema::create('health_controlled_medicine_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('dispensing_id')->constrained('health_dispensings')->cascadeOnDelete();
            $table->foreignUuid('medicine_id')->nullable()->constrained('health_medicines')->nullOnDelete();
            $table->foreignUuid('batch_id')->nullable()->constrained('health_medicine_batches')->nullOnDelete();
            $table->string('patient_type', 20);
            $table->uuid('patient_id')->nullable();
            $table->string('patient_name', 150);
            $table->decimal('quantity', 10, 2);
            $table->string('batch_number', 80)->nullable();
            $table->date('expiry_date')->nullable();
            $table->foreignUuid('dispensed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('witness_name', 150)->nullable();
            $table->text('indication')->nullable();
            $table->text('notes')->nullable();
            $table->timestampTz('logged_at');
            $table->timestampsTz();

            $table->index(['tenant_id', 'logged_at']);
            $table->index(['tenant_id', 'medicine_id']);
        });

        Schema::create('health_referrals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('visit_id')->nullable()->constrained('health_visits')->nullOnDelete();
            $table->string('referral_code', 50);
            $table->string('patient_type', 20);
            $table->uuid('patient_id')->nullable();
            $table->string('patient_name', 150);
            $table->date('referral_date');
            $table->string('referral_time', 5)->nullable();
            $table->foreignUuid('referring_staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('referring_name', 150)->nullable();
            $table->string('referred_to_type', 30);
            $table->string('referred_to_name', 200);
            $table->string('specialty', 150)->nullable();
            $table->text('destination_address')->nullable();
            $table->text('referral_reason');
            $table->string('urgency', 20)->default('routine');
            $table->text('referral_note')->nullable();
            $table->json('documents_sent')->nullable();
            $table->boolean('transport_arranged')->default(false);
            $table->string('accompanied_by', 200)->nullable();
            $table->foreignUuid('accompanying_staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_emergency')->default(false);
            $table->timestampTz('ambulance_called_at')->nullable();
            $table->string('ambulance_contact_number', 30)->nullable();
            $table->text('ambulance_call_notes')->nullable();
            $table->string('hospital_contact_name', 150)->nullable();
            $table->string('hospital_contact_phone', 30)->nullable();
            $table->string('status', 20)->default('pending');
            $table->json('parent_notification_result')->nullable();
            $table->json('admin_notification_result')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'referral_code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'urgency']);
            $table->index(['tenant_id', 'patient_type', 'patient_id']);
        });

        Schema::create('health_referral_followups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('referral_id')->constrained('health_referrals')->cascadeOnDelete();
            $table->date('appointment_date')->nullable();
            $table->text('doctor_findings')->nullable();
            $table->text('external_diagnosis')->nullable();
            $table->text('treatment_plan')->nullable();
            $table->text('followup_instructions')->nullable();
            $table->date('next_appointment_date')->nullable();
            $table->json('report_uploads')->nullable();
            $table->timestampTz('parent_reminder_sent_at')->nullable();
            $table->json('reminder_result')->nullable();
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'referral_id']);
        });

        Schema::create('health_doctors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('doctor_code', 50);
            $table->string('name', 150);
            $table->text('photo_url')->nullable();
            $table->string('qualification', 200);
            $table->string('specialty', 150)->nullable();
            $table->string('registration_number', 80)->nullable();
            $table->string('mobile', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->text('address')->nullable();
            $table->text('chamber_info')->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'doctor_code']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('health_doctor_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('doctor_id')->constrained('health_doctors')->cascadeOnDelete();
            $table->date('visit_date');
            $table->string('start_time', 5);
            $table->string('end_time', 5)->nullable();
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->string('purpose', 40)->default('general_consultation');
            $table->text('purpose_notes')->nullable();
            $table->string('location', 150)->nullable();
            $table->unsignedSmallInteger('max_patients')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('reminder_sent_at')->nullable();
            $table->json('notification_result')->nullable();
            $table->json('reminder_result')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'visit_date', 'status']);
            $table->index(['tenant_id', 'doctor_id']);
        });

        Schema::create('health_appointments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('schedule_id')->nullable()->constrained('health_doctor_schedules')->nullOnDelete();
            $table->foreignUuid('doctor_id')->constrained('health_doctors')->cascadeOnDelete();
            $table->string('appointment_code', 50);
            $table->string('patient_type', 20);
            $table->uuid('patient_id')->nullable();
            $table->string('patient_name', 150);
            $table->string('patient_code', 50)->nullable();
            $table->string('class_name', 100)->nullable();
            $table->string('section_name', 100)->nullable();
            $table->string('department', 100)->nullable();
            $table->foreignUuid('booked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('booking_source', 20)->default('walk_in');
            $table->date('appointment_date');
            $table->string('appointment_time', 5)->nullable();
            $table->unsignedInteger('token_number')->nullable();
            $table->string('token_code', 30)->nullable();
            $table->string('status', 20)->default('booked');
            $table->timestampTz('checked_in_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->text('chief_complaint')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('visit_id')->nullable()->constrained('health_visits')->nullOnDelete();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'appointment_code']);
            $table->index(['tenant_id', 'appointment_date', 'status']);
            $table->index(['tenant_id', 'doctor_id', 'appointment_date']);
            $table->index(['tenant_id', 'patient_type', 'patient_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_appointments');
        Schema::dropIfExists('health_doctor_schedules');
        Schema::dropIfExists('health_doctors');
        Schema::dropIfExists('health_referral_followups');
        Schema::dropIfExists('health_referrals');
        Schema::dropIfExists('health_controlled_medicine_logs');
        Schema::dropIfExists('health_dispensings');
        Schema::dropIfExists('health_prescription_items');
        Schema::dropIfExists('health_prescriptions');
        Schema::dropIfExists('health_medicine_batches');
        Schema::dropIfExists('health_medicines');
        Schema::dropIfExists('health_rest_records');
        Schema::dropIfExists('health_rest_beds');
        Schema::dropIfExists('health_treatments');
        Schema::dropIfExists('health_diagnoses');
        Schema::dropIfExists('health_visit_queues');
        Schema::dropIfExists('health_visits');
    }
};
