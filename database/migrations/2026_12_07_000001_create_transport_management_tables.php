<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 8 (Transport Management) — Phase 1 foundation:
     * vehicles + documents/status/photos, drivers + licenses/medical, helpers,
     * routes + stops + stop fees, vehicle-route assignments, student transport
     * assignments (+ waitlist), expiry alert log.
     */
    public function up(): void
    {
        // ১. Vehicle Management — vehicle তথ্য (নাম, ধরন, ক্যাপাসিটি, মালিকানা, ইনস্যুরেন্স, GPS)
        Schema::create('vehicles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('vehicle_name', 100); // nickname: "Blue Bus 1"
            $table->string('vehicle_type', 30); // bus_large|mini_bus|microbus|van|cng_auto|custom
            $table->string('registration_number', 50); // plate number
            $table->string('chassis_number', 50)->nullable();
            $table->string('engine_number', 50)->nullable();
            $table->string('manufacturer', 100)->nullable();
            $table->string('model', 100)->nullable();
            $table->integer('manufacturing_year')->nullable();
            $table->string('color', 50)->nullable();
            $table->string('fuel_type', 20); // diesel|petrol|cng|electric|hybrid
            $table->integer('engine_capacity_cc')->nullable();
            $table->integer('seating_capacity')->default(0); // মোট Seat
            $table->integer('student_capacity')->default(0); // নিরাপদ সংখ্যা
            $table->string('ownership_type', 20); // owned|rented|leased
            $table->date('purchase_date')->nullable(); // নিজস্ব হলে
            $table->decimal('purchase_price', 12, 2)->nullable();
            $table->decimal('current_market_value', 12, 2)->nullable();
            $table->string('insurance_company', 150)->nullable();
            $table->string('insurance_policy_number', 100)->nullable();
            $table->string('gps_device_id', 100)->nullable(); // tracker থাকলে
            $table->string('status', 30)->default('active'); // active|on_trip|on_maintenance|parked|inactive|disposed
            $table->boolean('has_expired_documents')->default(false); // expired doc থাকলে auto flag
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'registration_number']);
            $table->index(['tenant_id', 'status']);
        });

        // Document tracking (RC, Fitness, Route Permit, Insurance, Tax Token, Emission, Custom)
        Schema::create('vehicle_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('doc_type', 40); // registration_certificate|fitness_certificate|route_permit|insurance|tax_token|emission_certificate|custom
            $table->string('custom_title', 150)->nullable(); // custom doc এর নাম
            $table->date('issue_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('issuing_authority', 150)->nullable(); // fitness এ
            $table->string('permit_area', 200)->nullable(); // route permit এ
            $table->string('policy_number', 100)->nullable(); // insurance এ
            $table->decimal('coverage_amount', 12, 2)->nullable(); // insurance এ
            $table->string('insurance_company', 150)->nullable(); // insurance এ
            $table->string('document_path', 255)->nullable(); // upload
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['vehicle_id', 'doc_type']);
            $table->index(['tenant_id', 'expiry_date']);
        });

        // Status change এর ইতিহাস (old → new + কারণ)
        Schema::create('vehicle_status_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('old_status', 30)->nullable();
            $table->string('new_status', 30);
            $table->string('reason', 255)->nullable();
            $table->uuid('changed_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('vehicle_id');
        });

        // Photo upload (একাধিক)
        Schema::create('vehicle_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('photo_path', 255);
            $table->string('caption', 200)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('vehicle_id');
        });

        // ২. Driver profile (Employee ID link সহ)
        Schema::create('drivers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name_en', 150);
            $table->string('name_bn', 200)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('nid_number', 50)->nullable();
            $table->string('phone_primary', 20);
            $table->string('phone_alternative', 20)->nullable();
            $table->text('present_address')->nullable();
            $table->text('permanent_address')->nullable();
            $table->string('emergency_contact_name', 150)->nullable();
            $table->string('emergency_contact_phone', 20)->nullable();
            $table->string('blood_group', 10)->nullable();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->nullOnDelete(); // Employee Management link
            $table->date('joining_date')->nullable();
            $table->string('employment_type', 30); // permanent|contractual|part_time
            $table->string('status', 20)->default('active'); // active|inactive|suspended
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index('employee_id');
        });

        // Driving license (renewal হলে পুরনো row is_current=false হয়ে ইতিহাস থাকে)
        Schema::create('driver_licenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('driver_id')->constrained()->cascadeOnDelete();
            $table->string('license_number', 50);
            $table->string('license_type', 20); // light|heavy|professional
            $table->date('issue_date');
            $table->date('expiry_date');
            $table->string('issuing_authority', 150)->nullable();
            $table->string('document_path', 255)->nullable();
            $table->json('categories')->nullable(); // কোন ধরনের vehicle চালাতে পারে
            $table->boolean('is_current')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'license_number']);
            $table->index(['driver_id', 'is_current']);
            $table->index('expiry_date');
        });

        // Annual medical fitness certificate (expiry alert সহ)
        Schema::create('driver_medical_certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('driver_id')->constrained()->cascadeOnDelete();
            $table->date('checkup_date');
            $table->date('expiry_date')->nullable();
            $table->string('eye_test', 50)->nullable();
            $table->string('blood_pressure', 50)->nullable();
            $table->string('general_health', 50)->nullable();
            $table->string('fit_status', 10)->default('fit'); // fit|unfit
            $table->text('notes')->nullable();
            $table->string('document_path', 255)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('driver_id');
            $table->index('expiry_date');
        });

        // ৩. Route setup (নাম, কোড, start/end, distance, duration, direction, polyline)
        Schema::create('transport_routes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('route_name', 150);
            $table->string('route_code', 30);
            $table->string('start_point', 200); // স্কুল বা Depot
            $table->string('end_point', 200); // শেষ Stop
            $table->decimal('total_distance_km', 8, 2)->nullable();
            $table->integer('estimated_duration_minutes')->nullable();
            $table->string('direction', 20)->default('both'); // morning|evening|both
            $table->string('fee_mode', 20)->default('custom'); // distance_based|zone_based|fixed_slab|custom
            $table->string('status', 20)->default('active'); // active|inactive
            $table->text('description')->nullable();
            $table->text('map_polyline')->nullable(); // Google Maps route polyline
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'route_code']);
            $table->index(['tenant_id', 'status']);
        });

        // Helper / Conductor profile (driver এর মতো personal তথ্য)
        Schema::create('helpers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name_en', 150);
            $table->string('name_bn', 200)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('nid_number', 50)->nullable();
            $table->string('phone_primary', 20);
            $table->string('phone_alternative', 20)->nullable();
            $table->text('present_address')->nullable();
            $table->text('permanent_address')->nullable();
            $table->string('emergency_contact_name', 150)->nullable();
            $table->string('emergency_contact_phone', 20)->nullable();
            $table->string('blood_group', 10)->nullable();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignUuid('assigned_vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->foreignUuid('assigned_route_id')->nullable()->constrained('transport_routes')->nullOnDelete();
            $table->string('training_certificate_path', 255)->nullable();
            $table->date('joining_date')->nullable();
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        // Helper assign/change/remove এর ইতিহাস
        Schema::create('helper_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('helper_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('route_id')->nullable()->constrained('transport_routes')->nullOnDelete();
            $table->string('action', 20); // assign|change|remove
            $table->date('effective_date');
            $table->text('note')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('helper_id');
        });

        // Route stops (GPS, sequence, pickup/drop time, max capacity)
        Schema::create('transport_route_stops', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('route_id')->constrained('transport_routes')->cascadeOnDelete();
            $table->string('stop_name', 150); // area/landmark
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('maps_link', 500)->nullable();
            $table->decimal('distance_from_school_km', 8, 2)->nullable();
            $table->integer('sequence_number'); // কততম stop
            $table->time('morning_pickup_time')->nullable();
            $table->time('evening_drop_time')->nullable();
            $table->string('landmark', 255)->nullable();
            $table->integer('max_capacity')->nullable(); // এই stop এ সর্বোচ্চ student
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['route_id', 'sequence_number']);
            $table->index(['tenant_id', 'route_id']);
        });

        // Stop অনুযায়ী fee (one-way / two-way আলাদা)
        Schema::create('transport_stop_fees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('route_id')->constrained('transport_routes')->cascadeOnDelete();
            $table->foreignUuid('stop_id')->constrained('transport_route_stops')->cascadeOnDelete();
            $table->decimal('one_way_fee', 12, 2)->default(0); // monthly
            $table->decimal('two_way_fee', 12, 2)->default(0); // monthly
            $table->date('effective_date')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('stop_id');
            $table->index('route_id');
        });

        // Vehicle-Route assignment (primary/backup vehicle, driver, helper, effective date, swap history)
        Schema::create('vehicle_route_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('route_id')->constrained('transport_routes')->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('driver_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('helper_id')->nullable()->constrained()->nullOnDelete();
            $table->string('assignment_role', 20)->default('primary'); // primary|backup
            $table->date('effective_date');
            $table->date('end_date')->nullable(); // assignment শেষ
            $table->string('status', 20)->default('active'); // active|ended|swapped
            $table->text('swap_reason')->nullable(); // emergency swap কারণসহ
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['vehicle_id', 'status']);
            $table->index(['driver_id', 'status']);
            $table->index('route_id');
        });

        // ৪. Student transport assignment (route/stop, direction, waitlist, admin override)
        Schema::create('student_transport_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('route_id')->constrained('transport_routes')->cascadeOnDelete();
            $table->foreignUuid('stop_id')->constrained('transport_route_stops')->cascadeOnDelete();
            $table->string('direction', 20)->default('both'); // morning_only|evening_only|both
            $table->string('transport_type', 20)->default('school_bus'); // school_bus|self
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('status', 20)->default('active'); // active|waitlisted|ended|cancelled
            $table->integer('waitlist_position')->nullable(); // first come first served
            $table->boolean('capacity_override')->default(false); // 100% block এ Admin Override
            $table->text('override_reason')->nullable();
            $table->uuid('override_by')->nullable();
            $table->text('cancel_reason')->nullable(); // TC বা অন্য কারণ
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['student_id', 'status']);
            $table->index(['route_id', 'status']);
            $table->index(['stop_id', 'status']);
        });

        // Expiry alert log — 60/30/7 দিনের alert একবারই যাবে (dedupe)
        Schema::create('transport_expiry_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('alert_type', 30); // vehicle_document|driver_license|driver_medical
            $table->uuid('vehicle_id')->nullable();
            $table->uuid('driver_id')->nullable();
            $table->uuid('reference_id'); // document/license/medical row
            $table->string('threshold', 10); // 60|30|7|expired
            $table->timestampTz('alerted_at');
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['reference_id', 'threshold']);
            $table->index(['tenant_id', 'alert_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transport_expiry_alerts');
        Schema::dropIfExists('student_transport_assignments');
        Schema::dropIfExists('vehicle_route_assignments');
        Schema::dropIfExists('transport_stop_fees');
        Schema::dropIfExists('transport_route_stops');
        Schema::dropIfExists('transport_routes');
        Schema::dropIfExists('helper_assignments');
        Schema::dropIfExists('helpers');
        Schema::dropIfExists('driver_medical_certificates');
        Schema::dropIfExists('driver_licenses');
        Schema::dropIfExists('drivers');
        Schema::dropIfExists('vehicle_photos');
        Schema::dropIfExists('vehicle_status_logs');
        Schema::dropIfExists('vehicle_documents');
        Schema::dropIfExists('vehicles');
    }
};
