<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 20 Phase 3 - Maintenance Management:
     * Preventive maintenance schedules with predefined category templates and
     * automation, repair requests with mandatory issue photo, auto-assignment
     * rules, SLA tracking, status workflow, comments/progress photos, cost
     * estimates with threshold approvals, cost records/parts/accounting posting,
     * service certificates, warranty work records, downtime and performance.
     */
    public function up(): void
    {
        // ===== Preventive maintenance schedules =====
        Schema::create('asset_maintenance_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->restrictOnDelete();
            $table->foreignUuid('category_id')->nullable()->constrained('asset_categories')->nullOnDelete();
            $table->string('schedule_number', 40);
            $table->string('task_name', 200);
            $table->text('description')->nullable();
            $table->string('frequency', 30);
            $table->unsignedTinyInteger('day_of_week')->nullable();
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->unsignedInteger('custom_interval_days')->nullable();
            $table->string('usage_metric', 20)->nullable();
            $table->decimal('usage_interval', 14, 2)->nullable();
            $table->decimal('current_usage', 14, 2)->default(0);
            $table->timestampTz('last_usage_recorded_at')->nullable();
            $table->decimal('estimated_duration_hours', 8, 2)->nullable();
            $table->string('assignment_type', 20)->default('internal_staff');
            $table->foreignUuid('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('assigned_vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('assigned_name', 200)->nullable();
            $table->decimal('estimated_cost', 14, 2)->default(0);
            $table->json('checklist')->nullable();
            $table->json('tools_required')->nullable();
            $table->string('priority', 20)->default('normal');
            $table->boolean('service_interruption')->default(false);
            $table->text('interruption_details')->nullable();
            $table->date('next_due_date')->nullable();
            $table->date('last_completed_date')->nullable();
            $table->uuid('last_work_order_id')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestampTz('due_processed_at')->nullable();
            $table->timestampTz('overdue_notified_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'schedule_number']);
            $table->index(['tenant_id', 'asset_id', 'status']);
            $table->index(['tenant_id', 'next_due_date']);
            $table->index(['tenant_id', 'priority']);
            $table->index(['tenant_id', 'category_id']);
        });

        // ===== Auto-assign rules by asset category =====
        Schema::create('asset_maintenance_assignment_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_category_id')->nullable()->constrained('asset_categories')->nullOnDelete();
            $table->string('rule_name', 150);
            $table->unsignedInteger('priority')->default(0);
            $table->string('assignment_type', 20);
            $table->foreignUuid('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('assigned_vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('assigned_name', 200)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'asset_category_id', 'is_active']);
            $table->index(['tenant_id', 'sort_order']);
        });

        // ===== Extend Phase 2 maintenance requests into full work orders/repair requests =====
        Schema::table('asset_maintenance_requests', function (Blueprint $table) {
            $table->foreignUuid('schedule_id')->nullable()->constrained('asset_maintenance_schedules')->nullOnDelete();
            $table->string('request_type', 20)->default('repair');
            $table->string('requester_name', 200)->nullable();
            $table->timestampTz('requested_at')->nullable();
            $table->string('priority', 20)->default('normal');
            $table->unsignedInteger('sla_hours')->nullable();
            $table->timestampTz('sla_due_at')->nullable();
            $table->boolean('sla_breached')->default(false);
            $table->timestampTz('sla_breached_at')->nullable();
            $table->timestampTz('sla_escalated_at')->nullable();
            $table->string('assignment_type', 20)->nullable();
            $table->foreignUuid('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('assigned_vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('assigned_name', 200)->nullable();
            $table->timestampTz('assigned_at')->nullable();
            $table->foreignUuid('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('auto_assigned')->default(false);
            $table->foreignUuid('assignment_rule_id')->nullable()->constrained('asset_maintenance_assignment_rules')->nullOnDelete();
            $table->boolean('is_emergency_repair')->default(false);
            $table->boolean('is_warranty_work')->default(false);
            $table->string('warranty_reference', 200)->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('completion_notes')->nullable();
            $table->text('verification_notes')->nullable();

            $table->index(['tenant_id', 'schedule_id']);
            $table->index(['tenant_id', 'request_type']);
            $table->index(['tenant_id', 'assignment_type']);
            $table->index(['tenant_id', 'sla_due_at']);
            $table->index(['tenant_id', 'assigned_user_id']);
            $table->index(['tenant_id', 'assigned_vendor_id']);
        });

        // ===== Status changes, comments and progress photo updates =====
        Schema::create('asset_maintenance_updates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('request_id')->constrained('asset_maintenance_requests')->cascadeOnDelete();
            $table->string('update_type', 20)->default('status_change');
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->text('comment')->nullable();
            $table->json('photos')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'request_id', 'created_at']);
        });

        // ===== Cost estimates and approval workflow =====
        Schema::create('asset_maintenance_cost_estimates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('request_id')->constrained('asset_maintenance_requests')->cascadeOnDelete();
            $table->string('estimate_number', 40);
            $table->decimal('labor_cost', 14, 2)->default(0);
            $table->decimal('parts_cost', 14, 2)->default(0);
            $table->decimal('transportation_cost', 14, 2)->default(0);
            $table->decimal('other_cost', 14, 2)->default(0);
            $table->decimal('estimated_total', 14, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('required_approval_level', 30)->default('maintenance_head');
            $table->boolean('is_emergency_post_approval')->default(false);
            $table->uuid('previous_estimate_id')->nullable();
            $table->boolean('is_reapproval')->default(false);
            $table->foreignUuid('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('submitted_at')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'estimate_number']);
            $table->index(['tenant_id', 'request_id', 'status']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'required_approval_level']);
        });

        Schema::create('asset_maintenance_cost_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('estimate_id')->constrained('asset_maintenance_cost_estimates')->cascadeOnDelete();
            $table->foreignUuid('request_id')->constrained('asset_maintenance_requests')->cascadeOnDelete();
            $table->string('approval_level', 30);
            $table->decimal('amount', 14, 2)->default(0);
            $table->string('status', 20)->default('pending');
            $table->boolean('is_reapproval')->default(false);
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->text('comments')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'estimate_id']);
            $table->index(['tenant_id', 'request_id']);
            $table->index(['tenant_id', 'status']);
        });

        // ===== Cost records, parts, accounting posting =====
        Schema::create('asset_maintenance_cost_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('request_id')->constrained('asset_maintenance_requests')->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->restrictOnDelete();
            $table->foreignUuid('estimate_id')->nullable()->constrained('asset_maintenance_cost_estimates')->nullOnDelete();
            $table->string('cost_number', 40);
            $table->string('labor_type', 20)->default('internal');
            $table->foreignUuid('internal_staff_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('internal_hours', 10, 2)->default(0);
            $table->decimal('internal_hourly_rate', 14, 2)->default(0);
            $table->decimal('labor_cost', 14, 2)->default(0);
            $table->foreignUuid('external_vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('vendor_name', 200)->nullable();
            $table->string('vendor_invoice_number', 120)->nullable();
            $table->decimal('vendor_invoice_amount', 14, 2)->default(0);
            $table->decimal('parts_cost', 14, 2)->default(0);
            $table->decimal('transportation_cost', 14, 2)->default(0);
            $table->decimal('other_cost', 14, 2)->default(0);
            $table->decimal('total_cost', 14, 2)->default(0);
            $table->string('invoice_file_path', 500)->nullable();
            $table->string('payment_method', 30)->nullable();
            $table->date('payment_date')->nullable();
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('cost_center', 150)->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignUuid('accounting_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
            $table->timestampTz('posted_at')->nullable();
            $table->foreignUuid('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'cost_number']);
            $table->unique(['request_id']);
            $table->index(['tenant_id', 'asset_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'payment_date']);
        });

        Schema::create('asset_maintenance_parts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('cost_record_id')->constrained('asset_maintenance_cost_records')->cascadeOnDelete();
            $table->foreignUuid('request_id')->constrained('asset_maintenance_requests')->cascadeOnDelete();
            $table->string('part_name', 200);
            $table->text('description')->nullable();
            $table->string('part_number', 120)->nullable();
            $table->decimal('quantity', 12, 2)->default(1);
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('total_price', 14, 2)->default(0);
            $table->string('supplier_name', 200)->nullable();
            $table->foreignUuid('supplier_vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'cost_record_id']);
            $table->index(['tenant_id', 'request_id']);
            $table->index(['tenant_id', 'part_number']);
        });

        // ===== Service, warranty and compliance certificates =====
        Schema::create('asset_maintenance_certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->restrictOnDelete();
            $table->foreignUuid('request_id')->nullable()->constrained('asset_maintenance_requests')->nullOnDelete();
            $table->foreignUuid('schedule_id')->nullable()->constrained('asset_maintenance_schedules')->nullOnDelete();
            $table->string('certificate_number', 60);
            $table->string('certificate_type', 40);
            $table->string('title', 200);
            $table->foreignUuid('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('vendor_name', 200)->nullable();
            $table->date('issued_date');
            $table->date('expiry_date')->nullable();
            $table->string('certificate_file_path', 500)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('active');
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'certificate_number']);
            $table->index(['tenant_id', 'asset_id', 'certificate_type']);
            $table->index(['tenant_id', 'expiry_date']);
        });

        // ===== Downtime records for uptime/MTBF/performance tracking =====
        Schema::create('asset_downtime_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->restrictOnDelete();
            $table->foreignUuid('request_id')->nullable()->constrained('asset_maintenance_requests')->nullOnDelete();
            $table->timestampTz('downtime_start');
            $table->timestampTz('downtime_end')->nullable();
            $table->decimal('downtime_hours', 12, 2)->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('open');
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'asset_id', 'status']);
            $table->index(['tenant_id', 'request_id']);
            $table->index(['tenant_id', 'downtime_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_downtime_records');
        Schema::dropIfExists('asset_maintenance_certificates');
        Schema::dropIfExists('asset_maintenance_parts');
        Schema::dropIfExists('asset_maintenance_cost_records');
        Schema::dropIfExists('asset_maintenance_cost_approvals');
        Schema::dropIfExists('asset_maintenance_cost_estimates');
        Schema::dropIfExists('asset_maintenance_updates');

        if (Schema::hasTable('asset_maintenance_requests')) {
            Schema::table('asset_maintenance_requests', function (Blueprint $table) {
                $table->dropColumn([
                    'schedule_id',
                    'request_type',
                    'requester_name',
                    'requested_at',
                    'priority',
                    'sla_hours',
                    'sla_due_at',
                    'sla_breached',
                    'sla_breached_at',
                    'sla_escalated_at',
                    'assignment_type',
                    'assigned_user_id',
                    'assigned_vendor_id',
                    'assigned_name',
                    'assigned_at',
                    'assigned_by',
                    'auto_assigned',
                    'assignment_rule_id',
                    'is_emergency_repair',
                    'is_warranty_work',
                    'warranty_reference',
                    'started_at',
                    'completed_at',
                    'verified_at',
                    'closed_at',
                    'verified_by',
                    'closed_by',
                    'completion_notes',
                    'verification_notes',
                ]);
            });
        }

        Schema::dropIfExists('asset_maintenance_assignment_rules');
        Schema::dropIfExists('asset_maintenance_schedules');
    }
};
