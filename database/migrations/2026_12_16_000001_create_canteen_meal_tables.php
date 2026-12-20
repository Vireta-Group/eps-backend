<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 10 (Canteen Management) — Section 6: Residential Meal Management:
     * meal attendances, diet profiles + change requests, guest meals,
     * monthly meal bills + settings.
     */
    public function up(): void
    {
        // ── Meal Attendance (resident প্রতি meal এ) ────────────────
        Schema::create('canteen_meal_attendances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete();
            $table->date('meal_date');
            $table->string('meal_type', 20); // breakfast|lunch|snacks|dinner
            $table->string('attendance_method', 20)->default('manual'); // qr_scan|manual|fingerprint
            $table->string('status', 20)->default('present'); // present|absent
            $table->string('absence_reason', 255)->nullable(); // কারণ নেওয়া যাবে
            $table->boolean('on_leave')->default(false); // Leave এ থাকলে charge হবে না
            $table->uuid('marked_by')->nullable();
            $table->boolean('special_diet_served')->default(false); // Special Meal Serve হলে Mark
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['student_id', 'meal_date', 'meal_type']);
            $table->index(['tenant_id', 'meal_date']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Diet Profile (medical/religious/allergy-linked) ────────
        Schema::create('canteen_diet_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->unique()->constrained('students')->cascadeOnDelete();
            $table->text('medical_restriction')->nullable(); // Doctor Advised
            $table->string('religious_restriction', 30)->nullable(); // halal_only|vegetarian
            $table->text('personal_preference')->nullable();
            $table->boolean('allergy_linked')->default(false); // Allergy থেকে Auto-link (Health Module)
            $table->text('allergy_summary')->nullable(); // auto-linked allergy snapshot
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        // ── Diet Change Request (student/parent → admin approve) ──
        Schema::create('canteen_diet_change_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('diet_profile_id')->constrained('canteen_diet_profiles')->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete();
            $table->text('requested_change');
            $table->string('doctor_certificate_path', 255)->nullable(); // প্রয়োজন হতে পারবে
            $table->date('effective_date'); // Effective Date থেকে Apply
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->text('admin_notes')->nullable();
            $table->uuid('requested_by')->nullable(); // student বা parent user
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index('student_id');
        });

        // ── Guest Meal (visitor/guest pre-booking + walk-in) ───────
        Schema::create('canteen_guest_meals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('guest_name', 150);
            $table->foreignUuid('host_student_id')->constrained('students')->cascadeOnDelete();
            $table->string('meal_type', 20); // breakfast|lunch|snacks|dinner
            $table->date('meal_date');
            $table->integer('number_of_guests')->default(1);
            $table->text('special_requirement')->nullable();
            $table->string('booking_type', 20)->default('pre_booked'); // pre_booked|walk_in
            $table->decimal('per_guest_price', 10, 2); // আলাদা Price
            $table->decimal('total_amount', 12, 2);
            $table->string('payment_method', 20)->default('cash'); // cash|host_wallet
            $table->uuid('wallet_id')->nullable(); // Host Student এর Wallet থেকে
            $table->string('payment_status', 20)->default('pending'); // pending|paid
            $table->string('receipt_number', 30)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'meal_date']);
            $table->index('host_student_id');
        });

        // ── Monthly Meal Bill (per resident student) ───────────────
        Schema::create('canteen_meal_bills', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete();
            $table->date('bill_month'); // first day of month
            $table->string('bill_method', 30)->default('attendance_based'); // fixed_monthly|attendance_based|hybrid
            $table->integer('meals_available')->default(0);
            $table->integer('meals_taken')->default(0);
            $table->integer('meals_missed')->default(0);
            $table->decimal('fixed_rate', 12, 2)->default(0); // Fixed Monthly Rate
            $table->decimal('per_meal_rate', 10, 2)->default(0); // Per Meal Rate
            $table->decimal('meal_charge', 12, 2)->default(0);
            $table->decimal('absence_deduction', 12, 2)->default(0); // নিয়ম থাকলে
            $table->decimal('extra_meal_charge', 12, 2)->default(0);
            $table->decimal('guest_meal_charge', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('status', 20)->default('draft'); // draft|confirmed|sent_to_fees
            $table->timestampTz('confirmed_at')->nullable();
            $table->uuid('confirmed_by')->nullable();
            $table->string('fee_bill_id', 100)->nullable(); // Fee Module এ Send হলে reference
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['student_id', 'bill_month']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'bill_month']);
        });

        // ── Meal Bill Breakdown (প্রতিটি meal এর Record) ───────────
        Schema::create('canteen_meal_bill_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('meal_bill_id')->constrained('canteen_meal_bills')->cascadeOnDelete();
            $table->date('meal_date');
            $table->string('meal_type', 20);
            $table->string('status', 20); // present|absent|on_leave
            $table->decimal('amount', 10, 2);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('meal_bill_id');
        });

        // ── Meal Settings (tenant-level config) ────────────────────
        Schema::create('canteen_meal_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('billing_method', 30)->default('attendance_based'); // fixed_monthly|attendance_based|hybrid
            $table->decimal('fixed_monthly_rate', 12, 2)->default(0);
            $table->decimal('per_meal_rate', 10, 2)->default(0);
            $table->decimal('absence_deduction_per_meal', 10, 2)->default(0); // Absence Deduction নিয়ম
            $table->boolean('absence_chargeable')->default(true); // Policy: miss করলে charge একই থাকবে
            $table->decimal('guest_meal_price', 10, 2)->default(0); // Guest Meal এর আলাদা Price
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canteen_meal_settings');
        Schema::dropIfExists('canteen_meal_bill_items');
        Schema::dropIfExists('canteen_meal_bills');
        Schema::dropIfExists('canteen_guest_meals');
        Schema::dropIfExists('canteen_diet_change_requests');
        Schema::dropIfExists('canteen_diet_profiles');
        Schema::dropIfExists('canteen_meal_attendances');
    }
};
