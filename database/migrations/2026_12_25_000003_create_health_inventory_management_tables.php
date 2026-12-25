<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_inventory_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('stock_entry_approval_threshold', 12, 2)->default(5000);
            $table->string('rotation_method', 10)->default('fefo');
            $table->json('expiry_alert_days')->nullable();
            $table->decimal('low_stock_yellow_percent', 5, 2)->default(30);
            $table->decimal('low_stock_red_percent', 5, 2)->default(50);
            $table->unsignedSmallInteger('dead_stock_days')->default(90);
            $table->decimal('high_consumption_multiplier', 4, 2)->default(2);
            $table->boolean('auto_flag_expired')->default(true);
            $table->json('notify_roles')->nullable();
            $table->string('weekly_summary_day', 10)->default('monday');
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();
        });

        Schema::create('health_medicine_suppliers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('supplier_code', 50);
            $table->string('name', 150);
            $table->string('contact_person', 120)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->text('address')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'supplier_code']);
            $table->index(['tenant_id', 'name']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('health_stock_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('entry_code', 50);
            $table->foreignUuid('medicine_id')->constrained('health_medicines')->cascadeOnDelete();
            $table->uuid('supplier_id')->nullable();
            $table->string('supplier_name', 150)->nullable();
            $table->date('purchase_date')->nullable();
            $table->decimal('received_quantity', 10, 2);
            $table->decimal('unit_price', 10, 2)->nullable();
            $table->decimal('total_cost', 12, 2)->nullable();
            $table->string('batch_number', 80);
            $table->date('manufacturing_date')->nullable();
            $table->date('expiry_date');
            $table->string('invoice_number', 80)->nullable();
            $table->text('invoice_url')->nullable();
            $table->foreignUuid('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('quality_check', 20)->default('ok');
            $table->text('notes')->nullable();
            $table->string('status', 30)->default('pending_approval');
            $table->foreignUuid('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->foreignUuid('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->uuid('batch_id')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'entry_code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'medicine_id']);
            $table->index(['tenant_id', 'expiry_date']);
        });

        Schema::create('health_stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('medicine_id')->constrained('health_medicines')->cascadeOnDelete();
            $table->uuid('batch_id')->nullable();
            $table->string('movement_type', 30);
            $table->decimal('quantity_in', 10, 2)->default(0);
            $table->decimal('quantity_out', 10, 2)->default(0);
            $table->decimal('balance_after', 10, 2)->default(0);
            $table->decimal('unit_cost', 10, 2)->nullable();
            $table->decimal('total_cost', 12, 2)->nullable();
            $table->string('reference_type', 40)->nullable();
            $table->uuid('reference_id')->nullable();
            $table->string('reference_code', 60)->nullable();
            $table->date('movement_date');
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'medicine_id', 'movement_date']);
            $table->index(['tenant_id', 'movement_type']);
            $table->index(['tenant_id', 'reference_type', 'reference_id']);
        });

        Schema::create('health_expiry_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('medicine_id')->constrained('health_medicines')->cascadeOnDelete();
            $table->foreignUuid('batch_id')->constrained('health_medicine_batches')->cascadeOnDelete();
            $table->string('alert_level', 20);
            $table->integer('days_until_expiry')->nullable();
            $table->date('expiry_date');
            $table->decimal('quantity', 10, 2)->default(0);
            $table->json('channels')->nullable();
            $table->json('recipients')->nullable();
            $table->json('notification_result')->nullable();
            $table->string('status', 20)->default('sent');
            $table->timestampTz('sent_at');
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'batch_id', 'alert_level']);
            $table->index(['tenant_id', 'alert_level']);
            $table->index(['tenant_id', 'expiry_date']);
        });

        Schema::create('health_low_stock_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('medicine_id')->constrained('health_medicines')->cascadeOnDelete();
            $table->string('alert_level', 20);
            $table->decimal('current_stock', 10, 2)->default(0);
            $table->decimal('min_stock_level', 10, 2)->default(0);
            $table->decimal('percent_remaining', 6, 2)->nullable();
            $table->string('status', 20)->default('active');
            $table->json('notification_result')->nullable();
            $table->timestampTz('notified_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'medicine_id', 'alert_level']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('health_disposals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('disposal_code', 50);
            $table->foreignUuid('medicine_id')->constrained('health_medicines')->cascadeOnDelete();
            $table->uuid('batch_id')->nullable();
            $table->string('batch_number', 80)->nullable();
            $table->date('expiry_date')->nullable();
            $table->date('disposal_date');
            $table->string('disposal_method', 20);
            $table->decimal('quantity_disposed', 10, 2);
            $table->decimal('unit_cost', 10, 2)->nullable();
            $table->decimal('total_value', 12, 2)->nullable();
            $table->text('reason')->nullable();
            $table->foreignUuid('disposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('witness_name', 150)->nullable();
            $table->string('authorization_by', 150)->nullable();
            $table->text('authorization_note')->nullable();
            $table->string('accounts_write_off_status', 20)->default('pending');
            $table->string('accounts_write_off_reference', 80)->nullable();
            $table->timestampTz('accounts_recorded_at')->nullable();
            $table->uuid('accounts_recorded_by')->nullable();
            $table->boolean('is_near_expiry_action')->default(false);
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'disposal_code']);
            $table->index(['tenant_id', 'disposal_date']);
            $table->index(['tenant_id', 'medicine_id']);
            $table->index(['tenant_id', 'disposal_method']);
        });

        Schema::create('health_purchase_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('request_code', 50);
            $table->date('request_date');
            $table->string('priority', 20)->default('normal');
            $table->string('status', 20)->default('pending_approval');
            $table->decimal('total_estimated_cost', 12, 2)->default(0);
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('procurement_reference', 80)->nullable();
            $table->timestampTz('sent_to_procurement_at')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'request_code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'request_date']);
        });

        Schema::create('health_purchase_request_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('purchase_request_id')->constrained('health_purchase_requests')->cascadeOnDelete();
            $table->foreignUuid('medicine_id')->nullable()->constrained('health_medicines')->nullOnDelete();
            $table->string('medicine_name', 150);
            $table->decimal('current_stock', 10, 2)->default(0);
            $table->decimal('min_stock_level', 10, 2)->default(0);
            $table->decimal('reorder_quantity', 10, 2);
            $table->uuid('preferred_supplier_id')->nullable();
            $table->string('preferred_supplier_name', 150)->nullable();
            $table->decimal('estimated_unit_cost', 10, 2)->nullable();
            $table->decimal('estimated_cost', 12, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'purchase_request_id']);
            $table->index(['tenant_id', 'medicine_id']);
        });

        Schema::table('health_medicines', function (Blueprint $table) {
            $table->uuid('preferred_supplier_id')->nullable();
            $table->boolean('is_critical')->default(false);
            $table->timestampTz('last_dispensed_at')->nullable();
            $table->timestampTz('last_stocked_at')->nullable();
        });

        Schema::table('health_medicine_batches', function (Blueprint $table) {
            $table->uuid('supplier_id')->nullable();
            $table->uuid('stock_entry_id')->nullable();
            $table->boolean('is_expired')->default(false);
            $table->timestampTz('flagged_expired_at')->nullable();
            $table->decimal('disposed_quantity', 10, 2)->default(0);
            $table->decimal('returned_quantity', 10, 2)->default(0);
            $table->boolean('priority_dispense')->default(false);
            $table->string('near_expiry_action', 30)->nullable();
            $table->timestampTz('near_expiry_action_at')->nullable();
            $table->uuid('near_expiry_action_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('health_medicine_batches', function (Blueprint $table) {
            $table->dropColumn([
                'supplier_id',
                'stock_entry_id',
                'is_expired',
                'flagged_expired_at',
                'disposed_quantity',
                'returned_quantity',
                'priority_dispense',
                'near_expiry_action',
                'near_expiry_action_at',
                'near_expiry_action_by',
            ]);
        });

        Schema::table('health_medicines', function (Blueprint $table) {
            $table->dropColumn([
                'preferred_supplier_id',
                'is_critical',
                'last_dispensed_at',
                'last_stocked_at',
            ]);
        });

        Schema::dropIfExists('health_purchase_request_items');
        Schema::dropIfExists('health_purchase_requests');
        Schema::dropIfExists('health_disposals');
        Schema::dropIfExists('health_low_stock_alerts');
        Schema::dropIfExists('health_expiry_alerts');
        Schema::dropIfExists('health_stock_movements');
        Schema::dropIfExists('health_stock_entries');
        Schema::dropIfExists('health_medicine_suppliers');
        Schema::dropIfExists('health_inventory_settings');
    }
};
