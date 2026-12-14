<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 9 (Hostel) — Sections 3-7 operations:
     * roll calls + attendance, out passes, visitor management,
     * discipline (rules/violations/warnings/actions), maintenance
     * (repair requests/costs/schedules/inspections), expenses + utilities.
     */
    public function up(): void
    {
        // ── Section 3: Hostel Attendance ────────────────────────────

        // Roll Call (রাতের ১০PM / সকালের ৬AM — multiple)
        Schema::create('hostel_roll_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained('hostel_buildings')->cascadeOnDelete();
            $table->string('roll_call_type', 20); // night|morning
            $table->date('roll_call_date');
            $table->time('roll_call_time');
            $table->uuid('marked_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['building_id', 'roll_call_type', 'roll_call_date']);
            $table->index(['tenant_id', 'roll_call_date']);
        });

        // Attendance per student per roll call
        Schema::create('hostel_attendances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('roll_call_id')->constrained('hostel_roll_calls')->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('room_id')->nullable()->constrained('hostel_rooms')->nullOnDelete();
            $table->string('status', 20)->default('present'); // present|absent|on_out_pass|on_leave|sick|on_school_trip
            $table->string('reason', 255)->nullable(); // present বাদে সবার কারণ
            $table->boolean('out_pass_verified')->default(false); // auto check: out pass active আছে কিনা
            $table->boolean('leave_verified')->default(false); // auto check: approved leave আছে কিনা
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['roll_call_id', 'student_id']);
            $table->index(['student_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });

        // Out Pass (Day/Night/Weekend/Festival/Emergency)
        Schema::create('hostel_out_passes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('pass_code', 30); // QR document reference
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->string('pass_type', 20); // day|night|weekend|festival|emergency
            $table->string('destination', 200);
            $table->text('purpose');
            $table->timestampTz('out_time');
            $table->timestampTz('expected_return_time');
            $table->string('companion_name', 150)->nullable(); // কার সাথে যাবে
            $table->string('companion_phone', 20)->nullable();
            $table->string('companion_relation', 50)->nullable();
            $table->string('status', 30)->default('pending_parent'); // pending_parent|pending_warden|approved|rejected|out|returned|expired
            $table->boolean('parent_notified')->default(false);
            $table->string('parent_response', 10)->nullable(); // confirmed|denied
            $table->timestampTz('parent_responded_at')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestampTz('actual_return_time')->nullable();
            $table->integer('late_minutes')->default(0);
            $table->boolean('is_late')->default(false);
            $table->integer('escalation_level')->default(0); // 0=none,1=reminder(30m),2=alert(1h),3=critical(2h)
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'pass_code']);
            $table->index(['student_id', 'status']);
            $table->index(['status', 'expected_return_time']);
            $table->index(['tenant_id', 'out_time']);
        });

        // ── Section 4: Visitor Management ───────────────────────────

        // Visitor entry log (digital log book)
        Schema::create('hostel_visitor_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name_en', 150);
            $table->string('name_bn', 200)->nullable();
            $table->string('nid_number', 50)->nullable();
            $table->string('phone', 20);
            $table->string('photo_path', 255)->nullable(); // gate camera
            $table->foreignUuid('host_student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUuid('host_room_id')->nullable()->constrained('hostel_rooms')->nullOnDelete();
            $table->string('relation', 50); // father|mother|guardian|relative|friend
            $table->string('visit_purpose', 30); // personal|drop_off|emergency|parent_meeting
            $table->timestampTz('entry_time');
            $table->timestampTz('expected_exit_time')->nullable();
            $table->timestampTz('actual_exit_time')->nullable();
            $table->string('vehicle_number', 30)->nullable();
            $table->string('items_brought', 255)->nullable();
            $table->string('badge_code', 30)->nullable(); // QR badge
            $table->string('id_verification', 20)->default('unknown'); // verified|unknown|blocked|failed
            $table->boolean('host_notified')->default(false);
            $table->string('host_response', 10)->nullable(); // confirmed|denied
            $table->timestampTz('host_responded_at')->nullable();
            $table->integer('extended_minutes')->default(0); // time limit extension
            $table->string('extension_reason', 255)->nullable();
            $table->uuid('extended_by')->nullable();
            $table->string('status', 20)->default('at_gate'); // at_gate|inside|exited|denied
            $table->boolean('is_overstay')->default(false);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'entry_time']);
            $table->index(['host_student_id']);
            $table->index(['tenant_id', 'status']);
        });

        // Visitor blacklist
        Schema::create('hostel_visitor_blacklist', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name_en', 150);
            $table->string('name_bn', 200)->nullable();
            $table->string('nid_number', 50)->nullable();
            $table->string('phone', 20)->nullable();
            $table->text('reason');
            $table->uuid('added_by')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->string('removal_reason', 255)->nullable();
            $table->string('status', 20)->default('active'); // active|removed
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        // Allowed visitor list (parent pre-approved)
        Schema::create('hostel_allowed_visitors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('relation', 50);
            $table->string('nid_number', 50)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->string('permission', 30)->default('visiting_hours'); // anytime|visiting_hours|weekend
            $table->boolean('parent_approved')->default(false);
            $table->uuid('added_by')->nullable();
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['student_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });

        // Hostel settings (one per tenant — visiting hours, duration limits, roll call times)
        Schema::create('hostel_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->time('visiting_hours_start')->default('10:00');
            $table->time('visiting_hours_end')->default('17:00');
            $table->json('visiting_days')->nullable(); // ['friday','saturday'] — null = সব দিন
            $table->integer('normal_visit_minutes')->default(120); // ২ ঘণ্টা
            $table->integer('parent_visit_minutes')->default(180); // ৩ ঘণ্টা
            $table->time('night_roll_call_time')->default('22:00');
            $table->time('morning_roll_call_time')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('tenant_id');
        });

        // ── Section 5: Hostel Discipline ────────────────────────────

        // Hostel rules setup
        Schema::create('hostel_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('rule_name', 150);
            $table->string('category', 40); // curfew_violation|unauthorized_absence|substance_abuse|noise_disturbance|property_damage|unauthorized_visitor|prohibited_items|food_policy|cleanliness_violation|bullying|theft|custom
            $table->string('custom_category', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('default_severity', 20)->default('minor'); // minor|moderate|serious|critical
            $table->string('status', 20)->default('active'); // active|inactive
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        // Violation records
        Schema::create('hostel_violations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUuid('rule_id')->nullable()->constrained('hostel_rules')->nullOnDelete();
            $table->date('violation_date');
            $table->time('violation_time')->nullable();
            $table->string('location', 150)->nullable(); // room, common area, gate
            $table->text('description');
            $table->string('witness', 150)->nullable();
            $table->string('evidence_path', 255)->nullable();
            $table->string('severity', 20)->default('minor'); // minor|moderate|serious|critical
            $table->string('action_taken', 255)->nullable();
            $table->uuid('recorded_by')->nullable();
            $table->boolean('student_informed')->default(false);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['student_id', 'violation_date']);
            $table->index(['tenant_id', 'severity']);
        });

        // Warnings (verbal → final, auto escalation)
        Schema::create('hostel_warnings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUuid('violation_id')->nullable()->constrained('hostel_violations')->nullOnDelete();
            $table->string('warning_type', 20); // verbal|written|formal|final
            $table->string('letter_path', 255)->nullable();
            $table->boolean('acknowledged')->default(false);
            $table->timestampTz('acknowledged_at')->nullable();
            $table->uuid('issued_by')->nullable();
            $table->string('escalation_action', 30)->nullable(); // parent_meeting|suspension|expulsion
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['student_id', 'warning_type']);
            $table->index(['tenant_id', 'warning_type']);
        });

        // Disciplinary actions (privilege restrict / community service / suspension / expulsion)
        Schema::create('hostel_disciplinary_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUuid('violation_id')->nullable()->constrained('hostel_violations')->nullOnDelete();
            $table->string('action_type', 30); // privilege_restrict|community_service|suspension|expulsion
            $table->json('restrictions')->nullable(); // {out_pass, visitor, common_room}
            $table->integer('days')->nullable(); // suspension duration
            $table->text('reason');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('status', 20)->default('active'); // active|completed|cancelled
            $table->uuid('action_by')->nullable();
            $table->text('committee_notes')->nullable(); // expulsion: committee decision
            $table->date('vacate_deadline')->nullable(); // expulsion এ
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['student_id', 'status']);
            $table->index(['tenant_id', 'action_type']);
        });

        // ── Section 6: Hostel Maintenance ───────────────────────────

        // Repair requests (student/warden)
        Schema::create('hostel_repair_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('tracking_number', 30);
            $table->foreignUuid('room_id')->constrained('hostel_rooms')->cascadeOnDelete();
            $table->string('reported_by_type', 20)->default('student'); // student|warden|staff
            $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->string('category', 30); // electrical|plumbing|furniture|door_window|wall_floor|ac_cooler|internet|custom
            $table->string('custom_category', 100)->nullable();
            $table->string('urgency', 20)->default('normal'); // normal|urgent|emergency
            $table->text('description');
            $table->string('photo_path', 255)->nullable();
            $table->string('student_available_time', 100)->nullable(); // entry এর জন্য
            $table->string('status', 20)->default('submitted'); // submitted|assigned|in_progress|resolved|closed
            $table->string('assigned_to', 150)->nullable(); // maintenance staff
            $table->timestampTz('assigned_at')->nullable();
            $table->boolean('student_confirmed')->default(false);
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampTz('auto_close_at')->nullable(); // ৪৮ ঘণ্টা পরে
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'tracking_number']);
            $table->index(['room_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });

        // Repair costs (student damage হলে fee module এ charge)
        Schema::create('hostel_repair_costs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('repair_request_id')->nullable()->constrained('hostel_repair_requests')->nullOnDelete();
            $table->foreignUuid('room_id')->constrained('hostel_rooms')->cascadeOnDelete();
            $table->json('parts')->nullable(); // [{name, quantity, unit_price, total}]
            $table->decimal('parts_cost', 12, 2)->default(0);
            $table->decimal('labor_cost', 12, 2)->default(0);
            $table->decimal('total_cost', 12, 2)->default(0);
            $table->string('vendor', 150)->nullable();
            $table->string('invoice_path', 255)->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->string('paid_by', 20)->default('school'); // school|student
            $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete(); // damage কারণে হলে
            $table->boolean('student_billed')->default(false); // fee module এ charge হয়েছে কিনা
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['room_id']);
            $table->index(['tenant_id', 'paid_by']);
        });

        // Preventive maintenance schedules (daily → annual)
        Schema::create('hostel_maintenance_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->nullable()->constrained('hostel_buildings')->nullOnDelete();
            $table->string('schedule_type', 20); // daily|weekly|monthly|quarterly|annual
            $table->string('title', 150);
            $table->json('checklist')->nullable(); // [{item, done}]
            $table->integer('completion_rate')->default(0);
            $table->date('last_completed_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'schedule_type']);
        });

        // Room inspections (regular / check-in / check-out)
        Schema::create('hostel_room_inspections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('room_id')->constrained('hostel_rooms')->cascadeOnDelete();
            $table->foreignUuid('allocation_id')->nullable()->constrained('hostel_allocations')->nullOnDelete();
            $table->string('inspection_type', 20)->default('regular'); // regular|check_in|check_out
            $table->json('checklist')->nullable(); // {cleanliness, furniture, electrical, locks, prohibited_items, general}
            $table->string('rating', 20); // excellent|good|fair|poor|critical
            $table->text('notes')->nullable();
            $table->json('damage_items')->nullable(); // check-out comparison: [{item, severity, liability_amount}]
            $table->string('photo_path', 255)->nullable();
            $table->uuid('inspected_by')->nullable();
            $table->date('inspection_date');
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['room_id', 'inspection_date']);
            $table->index(['allocation_id', 'inspection_type']);
            $table->index(['tenant_id', 'rating']);
        });

        // ── Section 7: Hostel Expense ───────────────────────────────

        // Utility bills (electricity meter reading, water, gas, internet, generator)
        Schema::create('hostel_utility_bills', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->nullable()->constrained('hostel_buildings')->nullOnDelete();
            $table->string('utility_type', 20); // electricity|water|gas|internet|generator
            $table->integer('bill_year');
            $table->integer('bill_month');
            $table->decimal('opening_reading', 12, 2)->nullable(); // electricity meter
            $table->decimal('closing_reading', 12, 2)->nullable();
            $table->decimal('units_consumed', 12, 2)->nullable();
            $table->decimal('rate_per_unit', 10, 2)->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('invoice_path', 255)->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->string('status', 20)->default('pending'); // pending|paid
            $table->decimal('per_head_allocation', 10, 2)->nullable(); // student অনুযায়ী
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['building_id', 'utility_type', 'bill_year', 'bill_month']);
            $table->index(['tenant_id', 'bill_year', 'bill_month']);
        });

        // Unified hostel expense ledger (P&L source)
        Schema::create('hostel_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('expense_type', 40); // electricity|water|gas|internet|generator|cleaning_materials|pest_control|waste_disposal|security_salary|security_equipment|furniture_purchase|furniture_repair|bedding_linen|common_equipment|medical_supplies|renovation|repair|other|custom
            $table->string('custom_category', 100)->nullable();
            $table->foreignUuid('building_id')->nullable()->constrained('hostel_buildings')->nullOnDelete();
            $table->foreignUuid('floor_id')->nullable()->constrained('hostel_floors')->nullOnDelete();
            $table->date('expense_date');
            $table->decimal('amount', 12, 2);
            $table->text('description')->nullable();
            $table->string('vendor', 150)->nullable();
            $table->string('invoice_path', 255)->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->string('source', 20)->default('manual'); // manual|auto_utility|auto_repair
            $table->uuid('source_reference_id')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'expense_date']);
            $table->index(['tenant_id', 'expense_type']);
            $table->index('building_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hostel_expenses');
        Schema::dropIfExists('hostel_utility_bills');
        Schema::dropIfExists('hostel_room_inspections');
        Schema::dropIfExists('hostel_maintenance_schedules');
        Schema::dropIfExists('hostel_repair_costs');
        Schema::dropIfExists('hostel_repair_requests');
        Schema::dropIfExists('hostel_disciplinary_actions');
        Schema::dropIfExists('hostel_warnings');
        Schema::dropIfExists('hostel_violations');
        Schema::dropIfExists('hostel_rules');
        Schema::dropIfExists('hostel_settings');
        Schema::dropIfExists('hostel_allowed_visitors');
        Schema::dropIfExists('hostel_visitor_blacklist');
        Schema::dropIfExists('hostel_visitor_logs');
        Schema::dropIfExists('hostel_out_passes');
        Schema::dropIfExists('hostel_attendances');
        Schema::dropIfExists('hostel_roll_calls');
    }
};
