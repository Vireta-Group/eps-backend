<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 9 (Hostel / Residential Management) — Section 1-2 foundation:
     * buildings, floors, room types, rooms, beds, allocations, room changes,
     * admission applications, security deposits + refunds.
     */
    public function up(): void
    {
        // ── Section 1: Room Management ─────────────────────────────

        // Building (Boys/Girls/Mixed/Staff Quarters/Guest House)
        Schema::create('hostel_buildings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('building_name', 150);
            $table->string('building_code', 30);
            $table->string('building_type', 30); // boys_hostel|girls_hostel|mixed|staff_quarters|guest_house
            $table->integer('total_floors')->default(0);
            $table->integer('construction_year')->nullable();
            $table->integer('total_capacity')->default(0);
            $table->string('warden_name', 150)->nullable(); // assigned staff
            $table->string('warden_phone', 20)->nullable();
            $table->string('location_description', 255)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'building_code']);
            $table->index(['tenant_id', 'status']);
        });

        // Floor (per building)
        Schema::create('hostel_floors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained('hostel_buildings')->cascadeOnDelete();
            $table->string('floor_name', 50); // Ground, 1st, 2nd বা custom
            $table->string('floor_code', 20)->nullable();
            $table->string('supervisor_name', 150)->nullable(); // floor warden/supervisor
            $table->boolean('has_common_room')->default(false);
            $table->integer('bathroom_count')->default(0);
            $table->integer('toilet_count')->default(0);
            $table->integer('total_rooms')->default(0);
            $table->integer('total_capacity')->default(0);
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['building_id', 'floor_name']);
            $table->index(['tenant_id', 'status']);
        });

        // Room Type (Single → VIP, amenities, monthly fee)
        Schema::create('hostel_room_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type_name', 100); // Single Room, Double Sharing, Dormitory...
            $table->text('description')->nullable();
            $table->integer('max_occupancy')->default(1);
            $table->boolean('has_attached_bathroom')->default(false);
            $table->boolean('has_ac')->default(false);
            $table->boolean('has_fan')->default(true);
            $table->integer('study_tables')->default(0);
            $table->integer('wardrobes')->default(0);
            $table->boolean('has_balcony')->default(false);
            $table->boolean('has_tv')->default(false);
            $table->boolean('has_wifi')->default(false);
            $table->string('custom_amenity', 255)->nullable();
            $table->decimal('monthly_fee', 12, 2)->default(0); // Fee Module এ connect
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        // Room
        Schema::create('hostel_rooms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained('hostel_buildings')->cascadeOnDelete();
            $table->foreignUuid('floor_id')->constrained('hostel_floors')->cascadeOnDelete();
            $table->foreignUuid('room_type_id')->nullable()->constrained('hostel_room_types')->nullOnDelete();
            $table->string('room_number', 30);
            $table->decimal('floor_area_sqft', 8, 2)->nullable();
            $table->integer('max_capacity')->default(1);
            $table->integer('current_occupancy')->default(0);
            $table->string('room_condition', 30)->default('good'); // excellent|good|fair|poor|under_repair
            $table->date('last_renovation_date')->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->string('status', 30)->default('available'); // available|occupied|partially_occupied|reserved|under_maintenance|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['building_id', 'room_number']);
            $table->index(['tenant_id', 'status']);
            $table->index('floor_id');
        });

        // Bed (individual, allocation unit)
        Schema::create('hostel_beds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('room_id')->constrained('hostel_rooms')->cascadeOnDelete();
            $table->string('bed_number', 30); // Room 101 - Bed A
            $table->string('bed_type', 20)->default('single'); // single|bunk_upper|bunk_lower|double
            $table->string('bed_condition', 20)->default('good'); // good|damaged|under_repair
            $table->string('status', 20)->default('available'); // available|occupied|reserved|under_repair
            $table->uuid('assigned_student_id')->nullable(); // current resident (allocation link)
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['room_id', 'bed_number']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Section 2: Seat application (allocation এর আগে — FK) ────

        // Seat application (student/parent online)
        Schema::create('hostel_applications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('application_number', 30);
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('academic_year_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('preferred_building_id')->nullable()->constrained('hostel_buildings')->nullOnDelete();
            $table->foreignUuid('room_type_preference_id')->nullable()->constrained('hostel_room_types')->nullOnDelete();
            $table->string('bed_preference', 30)->nullable(); // bunk_upper|bunk_lower|window_side|door_side|ground_floor
            $table->string('meal_plan_preference', 50)->nullable();
            $table->text('special_requirements')->nullable(); // medical/dietary
            $table->string('roommate_preference', 255)->nullable(); // same class/same region
            $table->text('application_reason')->nullable();
            $table->string('parent_consent_path', 255)->nullable(); // digital signature/upload
            $table->text('emergency_medical')->nullable();
            $table->string('status', 20)->default('submitted'); // submitted|approved|rejected|waitlisted|assigned
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'application_number']);
            $table->index(['student_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });

        // Allocation (student → building/floor/room/bed)
        Schema::create('hostel_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained('hostel_buildings')->cascadeOnDelete();
            $table->foreignUuid('floor_id')->constrained('hostel_floors')->cascadeOnDelete();
            $table->foreignUuid('room_id')->constrained('hostel_rooms')->cascadeOnDelete();
            $table->foreignUuid('bed_id')->constrained('hostel_beds')->cascadeOnDelete();
            $table->foreignUuid('application_id')->nullable()->constrained('hostel_applications')->nullOnDelete();
            $table->date('allocation_date');
            $table->date('expected_vacate_date')->nullable();
            $table->string('allocation_reason', 255)->nullable();
            $table->string('security_deposit_status', 20)->default('not_paid'); // not_paid|paid|partial|refunded|adjusted
            $table->string('status', 20)->default('active'); // active|ended|cancelled
            $table->date('end_date')->nullable();
            $table->string('end_reason', 30)->nullable(); // vacate|tc|expulsion|room_change
            $table->text('end_note')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['student_id', 'status']); // app-level guard: একটাই active allocation
            $table->index(['building_id', 'status']);
            $table->index(['room_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });

        // Room Change request (warden approve + fee adjustment + history)
        Schema::create('hostel_room_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('from_room_id')->nullable()->constrained('hostel_rooms')->nullOnDelete();
            $table->foreignUuid('from_bed_id')->nullable()->constrained('hostel_beds')->nullOnDelete();
            $table->foreignUuid('to_room_id')->nullable()->constrained('hostel_rooms')->nullOnDelete();
            $table->foreignUuid('to_bed_id')->nullable()->constrained('hostel_beds')->nullOnDelete();
            $table->text('reason');
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->date('effective_date')->nullable();
            $table->uuid('requested_by')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('fee_adjustment_note')->nullable(); // fee আলাদা হলে
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['student_id', 'status']);
        });

        // ── Section 2: Security Deposit ─────────────────────────────

        // Security Deposit ledger (room type অনুযায়ী)
        Schema::create('hostel_security_deposits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('allocation_id')->nullable()->constrained('hostel_allocations')->nullOnDelete();
            $table->foreignUuid('room_type_id')->nullable()->constrained('hostel_room_types')->nullOnDelete();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('receipt_number', 30)->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->string('status', 20)->default('unpaid'); // unpaid|paid|partially_refunded|refunded|adjusted
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['student_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });

        // Deposit refund (vacate inspection → damage assessment → net refund)
        Schema::create('hostel_deposit_refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('deposit_id')->constrained('hostel_security_deposits')->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->decimal('gross_amount', 12, 2)->default(0);
            $table->json('deductions')->nullable(); // [{reason, amount}] — damage repair/disciplinary
            $table->decimal('total_deduction', 12, 2)->default(0);
            $table->decimal('net_amount', 12, 2)->default(0);
            $table->foreignUuid('inspection_id')->nullable(); // vacate check-out inspection link
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('requested'); // requested|approved|rejected|paid
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejected_reason')->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->string('receipt_number', 30)->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->uuid('paid_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index('student_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hostel_deposit_refunds');
        Schema::dropIfExists('hostel_security_deposits');
        Schema::dropIfExists('hostel_applications');
        Schema::dropIfExists('hostel_room_changes');
        Schema::dropIfExists('hostel_allocations');
        Schema::dropIfExists('hostel_beds');
        Schema::dropIfExists('hostel_rooms');
        Schema::dropIfExists('hostel_room_types');
        Schema::dropIfExists('hostel_floors');
        Schema::dropIfExists('hostel_buildings');
    }
};
