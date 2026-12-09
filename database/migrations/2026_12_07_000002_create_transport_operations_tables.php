<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 8 (Transport Management) — operations tables:
     * maintenance (schedule + records), fuel (entries + budgets + expected mileage),
     * trips (checklist/GPS/boarding/cancel-log), driver attendance + salary,
     * charter trips, vehicle rent contracts + invoices, unified expense ledger,
     * depreciation settings.
     */
    public function up(): void
    {
        // Section 1 — expected mileage নির্ধারণ (Vehicle Type অনুযায়ী)
        Schema::table('vehicles', function (Blueprint $table) {
            $table->decimal('expected_mileage_kmpl', 6, 2)->nullable()->after('gps_device_id');
        });

        // ── Section 1: Maintenance ───────────────────────────────────

        // Scheduled Maintenance (km-based / time-based / both)
        Schema::create('vehicle_maintenance_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('maintenance_type', 30); // oil_change|tyre_change|brake_service|engine_service|battery_check|ac_service|full_service|custom
            $table->string('custom_type', 100)->nullable();
            $table->string('basis_type', 10); // km|time|both
            $table->integer('interval_km')->nullable(); // প্রতি ৫,০০০ km
            $table->integer('interval_months')->nullable(); // প্রতি ৩ মাস
            $table->integer('next_due_odometer')->nullable();
            $table->date('next_due_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('vehicle_id');
            $table->index(['tenant_id', 'is_active']);
        });

        // Maintenance Entry (parts + labor + cost + service center + invoice + work order)
        Schema::create('vehicle_maintenance_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('maintenance_type', 30);
            $table->string('custom_type', 100)->nullable();
            $table->date('maintenance_date');
            $table->integer('odometer_reading')->default(0);
            $table->text('description')->nullable();
            $table->json('parts')->nullable(); // [{name, part_number, quantity, unit_price, total}]
            $table->decimal('parts_cost', 12, 2)->default(0);
            $table->decimal('labor_cost', 12, 2)->default(0);
            $table->decimal('total_cost', 12, 2)->default(0);
            $table->string('service_center', 150)->nullable();
            $table->string('invoice_path', 255)->nullable();
            $table->string('work_order_number', 50)->nullable();
            $table->integer('next_due_odometer')->nullable();
            $table->date('next_due_date')->nullable();
            $table->string('status', 20)->default('in_progress'); // in_progress|completed
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('vehicle_id');
            $table->index(['tenant_id', 'maintenance_date']);
        });

        // ── Section 1: Fuel Management ───────────────────────────────

        Schema::create('fuel_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('entry_datetime');
            $table->integer('odometer_reading');
            $table->string('fuel_type', 20); // diesel|petrol|cng|electric|hybrid
            $table->decimal('quantity_liters', 10, 2);
            $table->decimal('rate_per_liter', 10, 2);
            $table->decimal('total_cost', 12, 2);
            $table->string('station_name', 150)->nullable();
            $table->string('station_location', 200)->nullable();
            $table->string('invoice_path', 255)->nullable();
            $table->foreignUuid('driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->string('payment_method', 10)->default('cash'); // cash|card
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->decimal('mileage_kmpl', 8, 2)->nullable(); // auto calculate
            $table->boolean('is_anomaly')->default(false); // theft/anomaly flag
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('vehicle_id');
            $table->index(['tenant_id', 'status']);
            $table->index(['vehicle_id', 'entry_datetime']);
        });

        // মাসিক Fuel Budget (vehicle-wise; null = overall)
        Schema::create('fuel_budgets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->integer('budget_year');
            $table->integer('budget_month');
            $table->decimal('budget_amount', 12, 2)->default(0);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'budget_year', 'budget_month']);
        });

        // ── Section 5: Daily Trip Management ─────────────────────────

        Schema::create('transport_trips', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('trip_code', 30);
            $table->foreignUuid('route_id')->constrained('transport_routes')->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('driver_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('helper_id')->nullable()->constrained()->nullOnDelete();
            $table->string('trip_type', 20); // morning_pickup|evening_drop|special
            $table->date('trip_date');
            $table->json('checklist')->nullable(); // {documents_ok, license_ok, fuel_level, condition_ok}
            $table->uuid('override_by')->nullable(); // expired doc এ Admin Override
            $table->text('override_reason')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->decimal('start_lat', 10, 7)->nullable();
            $table->decimal('start_lng', 10, 7)->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->decimal('end_lat', 10, 7)->nullable();
            $table->decimal('end_lng', 10, 7)->nullable();
            $table->decimal('total_distance_km', 10, 2)->nullable();
            $table->integer('total_duration_minutes')->nullable();
            $table->string('status', 20)->default('planned'); // planned|in_progress|completed|cancelled
            $table->boolean('report_incident')->default(false);
            $table->string('report_delay_reason', 255)->nullable();
            $table->integer('report_absent_count')->nullable();
            $table->boolean('report_vehicle_issue')->default(false);
            $table->text('report_notes')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'trip_code']);
            $table->index(['route_id', 'trip_date']);
            $table->index(['vehicle_id', 'status']);
            $table->index(['driver_id', 'trip_date']);
        });

        // Student Boarding/Deboarding per trip (manual/QR/RFID)
        Schema::create('trip_boardings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('trip_id')->constrained('transport_trips')->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('stop_id')->constrained('transport_route_stops')->cascadeOnDelete();
            $table->string('boarding_status', 20)->default('not_boarded'); // boarded|not_boarded
            $table->timestampTz('boarded_at')->nullable();
            $table->string('board_method', 20)->nullable(); // manual|qr|rfid
            $table->string('not_boarded_reason', 255)->nullable();
            $table->string('drop_status', 20)->nullable(); // dropped|not_dropped
            $table->timestampTz('dropped_at')->nullable();
            $table->foreignUuid('drop_stop_id')->nullable()->constrained('transport_route_stops')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['trip_id', 'student_id']);
            $table->index('student_id');
            $table->index('stop_id');
        });

        // GPS location pings (device প্রতি ১৫-৩০ সেকেন্ডে send করে)
        Schema::create('trip_locations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('trip_id')->constrained('transport_trips')->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('speed_kmh', 6, 2)->nullable();
            $table->timestampTz('recorded_at');
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['trip_id', 'recorded_at']);
            $table->index(['vehicle_id', 'recorded_at']);
        });

        // Trip/Partial Cancel Log (route + trip_type scope + reason + suggestion)
        Schema::create('transport_trip_cancellations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('route_id')->constrained('transport_routes')->cascadeOnDelete();
            $table->string('trip_type', 20); // morning_pickup|evening_drop|both
            $table->date('cancel_date');
            $table->string('reason_category', 30); // vehicle_breakdown|driver_absent|weather_emergency|school_holiday|security_concern|custom
            $table->string('reason', 255);
            $table->string('suggestion', 255)->nullable(); // alternative arrangement পরামর্শ
            $table->integer('affected_students')->default(0);
            $table->uuid('cancelled_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index('route_id');
            $table->index(['tenant_id', 'cancel_date']);
        });

        // ── Section 2: Driver Attendance ─────────────────────────────

        Schema::create('driver_attendances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('driver_id')->constrained()->cascadeOnDelete();
            $table->date('attendance_date');
            $table->string('shift', 20); // morning|evening|full_day
            $table->string('status', 10); // present|absent
            $table->string('method', 20)->default('manual'); // fingerprint|manual|auto_trip
            $table->foreignUuid('trip_id')->nullable()->constrained('transport_trips')->nullOnDelete();
            $table->foreignUuid('alternative_driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->uuid('marked_by')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['driver_id', 'attendance_date', 'shift']);
            $table->index(['tenant_id', 'attendance_date']);
        });

        // Driver Salary Structure (basic Employee Salary System থেকে; allowance rates এখানে)
        Schema::create('driver_salary_components', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('driver_id')->constrained()->cascadeOnDelete();
            $table->decimal('basic_salary', 12, 2)->default(0);
            $table->decimal('trip_allowance_per_trip', 10, 2)->default(0);
            $table->decimal('fuel_allowance_monthly', 10, 2)->default(0);
            $table->decimal('mobile_allowance_monthly', 10, 2)->default(0);
            $table->decimal('overtime_rate_per_trip', 10, 2)->default(0);
            $table->decimal('night_allowance_per_trip', 10, 2)->default(0);
            $table->decimal('festival_bonus', 12, 2)->default(0);
            $table->decimal('advance_recovery_monthly', 12, 2)->default(0);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('driver_id');
        });

        // Monthly Payslip (trip allowance সহ; payment record)
        Schema::create('driver_payslips', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('driver_id')->constrained()->cascadeOnDelete();
            $table->string('payslip_number', 30);
            $table->integer('payslip_year');
            $table->integer('payslip_month');
            $table->integer('trips_completed')->default(0);
            $table->integer('extra_trips')->default(0); // overtime
            $table->integer('night_trips')->default(0);
            $table->decimal('basic_salary', 12, 2)->default(0);
            $table->decimal('trip_allowance', 12, 2)->default(0);
            $table->decimal('fuel_allowance', 12, 2)->default(0);
            $table->decimal('mobile_allowance', 12, 2)->default(0);
            $table->decimal('overtime_pay', 12, 2)->default(0);
            $table->decimal('night_allowance', 12, 2)->default(0);
            $table->decimal('festival_bonus', 12, 2)->default(0);
            $table->decimal('attendance_deduction', 12, 2)->default(0);
            $table->decimal('traffic_fine_deduction', 12, 2)->default(0);
            $table->decimal('advance_recovery', 12, 2)->default(0);
            $table->decimal('gross_salary', 12, 2)->default(0);
            $table->decimal('total_deductions', 12, 2)->default(0);
            $table->decimal('net_salary', 12, 2)->default(0);
            $table->string('status', 20)->default('draft'); // draft|generated|paid
            $table->timestampTz('paid_at')->nullable();
            $table->uuid('paid_by')->nullable();
            $table->string('payment_method', 20)->nullable(); // cash|bank_transfer|bkash
            $table->string('payment_reference', 100)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'payslip_number']);
            $table->unique(['driver_id', 'payslip_year', 'payslip_month']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Section 6: Charter Trip Income ───────────────────────────

        Schema::create('transport_charter_trips', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('charter_code', 30);
            $table->string('organization_name', 150);
            $table->string('contact_phone', 20)->nullable();
            $table->timestampTz('trip_datetime');
            $table->string('destination', 200);
            $table->decimal('distance_km', 8, 2)->nullable();
            $table->decimal('duration_hours', 6, 2)->nullable();
            $table->foreignUuid('driver_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->decimal('agreed_amount', 12, 2);
            $table->decimal('advance_amount', 12, 2)->default(0);
            $table->decimal('balance_amount', 12, 2)->default(0);
            $table->string('purpose', 30)->nullable(); // school_trip|wedding|tour|custom
            $table->string('purpose_note', 255)->nullable();
            $table->string('agreement_path', 255)->nullable();
            $table->string('status', 20)->default('booked'); // booked|confirmed|completed|cancelled
            $table->string('payment_status', 20)->default('unpaid'); // unpaid|partial|paid
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'charter_code']);
            $table->index(['vehicle_id', 'trip_datetime']);
            $table->index(['tenant_id', 'status']);
        });

        // ── Section 6: Vehicle Rent Income (long-term) ───────────────

        Schema::create('vehicle_rent_contracts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('contract_number', 30);
            $table->string('renter_name', 150);
            $table->string('renter_phone', 20)->nullable();
            $table->text('renter_address')->nullable();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->date('rent_start_date');
            $table->date('rent_end_date');
            $table->decimal('monthly_rent_amount', 12, 2);
            $table->decimal('security_deposit', 12, 2)->default(0);
            $table->string('agreement_path', 255)->nullable();
            $table->integer('payment_day')->default(1); // monthly invoice day
            $table->string('status', 20)->default('active'); // active|ended|expired
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'contract_number']);
            $table->index('vehicle_id');
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('transport_rent_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->constrained('vehicle_rent_contracts')->cascadeOnDelete();
            $table->string('invoice_number', 30);
            $table->date('invoice_date');
            $table->integer('period_year');
            $table->integer('period_month');
            $table->decimal('amount', 12, 2);
            $table->date('due_date');
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->timestampTz('paid_at')->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->string('status', 20)->default('pending'); // pending|paid|overdue
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'invoice_number']);
            $table->unique(['contract_id', 'period_year', 'period_month']);
            $table->index(['tenant_id', 'status', 'due_date']);
        });

        // ── Section 7: Unified Expense Ledger (P&L এর source) ────────

        Schema::create('transport_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('expense_type', 30); // fuel|maintenance|driver_salary|helper_salary|vehicle_rent|toll|parking|traffic_fine|tyre_battery|insurance_premium|registration_renewal|washing|depreciation|custom
            $table->string('custom_category', 100)->nullable();
            $table->foreignUuid('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('route_id')->nullable()->constrained('transport_routes')->nullOnDelete();
            $table->foreignUuid('driver_id')->nullable()->constrained()->nullOnDelete();
            $table->date('expense_date');
            $table->decimal('amount', 12, 2);
            $table->text('description')->nullable();
            $table->string('vendor', 150)->nullable();
            $table->string('receipt_path', 255)->nullable();
            $table->boolean('deduct_from_driver')->default(false); // traffic fine এ
            $table->string('source', 20)->default('manual'); // manual|auto_fuel|auto_maintenance|auto_payroll|auto_rent|auto_depreciation
            $table->uuid('source_reference_id')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'expense_date']);
            $table->index(['tenant_id', 'expense_type']);
            $table->index('vehicle_id');
        });

        // ── Section 8: Depreciation ──────────────────────────────────

        Schema::create('vehicle_depreciation_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('method', 20)->default('straight_line'); // straight_line|reducing_balance
            $table->integer('useful_life_years')->default(10);
            $table->decimal('salvage_value', 12, 2)->default(0);
            $table->decimal('depreciation_rate', 5, 2)->nullable(); // reducing balance % (yearly)
            $table->string('last_depreciated_month', 7)->nullable(); // YYYY-MM
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique('vehicle_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_depreciation_settings');
        Schema::dropIfExists('transport_expenses');
        Schema::dropIfExists('transport_rent_invoices');
        Schema::dropIfExists('vehicle_rent_contracts');
        Schema::dropIfExists('transport_charter_trips');
        Schema::dropIfExists('driver_payslips');
        Schema::dropIfExists('driver_salary_components');
        Schema::dropIfExists('driver_attendances');
        Schema::dropIfExists('transport_trip_cancellations');
        Schema::dropIfExists('trip_locations');
        Schema::dropIfExists('trip_boardings');
        Schema::dropIfExists('transport_trips');
        Schema::dropIfExists('fuel_budgets');
        Schema::dropIfExists('fuel_entries');
        Schema::dropIfExists('vehicle_maintenance_records');
        Schema::dropIfExists('vehicle_maintenance_schedules');
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumnIfExists('expected_mileage_kmpl');
        });
    }
};
