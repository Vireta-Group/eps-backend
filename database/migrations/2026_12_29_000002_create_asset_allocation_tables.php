<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 20 Phase 2 - Asset Allocation & Return:
     * Immutable allocation history (location/person custodian), acknowledgement with
     * reminder tracking, return request with condition assessment/damage charge and
     * auto-created maintenance request for damaged/non-functional returns.
     */
    public function up(): void
    {
        // ===== Asset allocations (immutable history; active row holds current assignment) =====
        Schema::create('asset_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->restrictOnDelete();

            $table->string('allocation_type', 20);
            // Location based
            $table->string('location_type', 30)->nullable();
            $table->string('location_name', 255)->nullable();
            $table->string('location_floor', 100)->nullable();
            $table->decimal('map_position_x', 8, 2)->nullable();
            $table->decimal('map_position_y', 8, 2)->nullable();
            // Person based custodian
            $table->string('person_type', 30)->nullable();
            $table->uuid('person_id')->nullable();
            $table->string('person_name', 200)->nullable();
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->nullOnDelete();

            $table->foreignUuid('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recipient_name', 200)->nullable();

            $table->date('allocation_date');
            $table->date('expected_return_date')->nullable();
            $table->text('purpose');
            $table->string('condition_at_allocation', 20);
            $table->json('condition_photos')->nullable();
            $table->foreignUuid('allocated_by')->nullable()->constrained('users')->nullOnDelete();

            // Acknowledgement
            $table->boolean('acknowledgement_required')->default(true);
            $table->string('acknowledgement_status', 20)->default('pending');
            $table->timestampTz('acknowledged_at')->nullable();
            $table->foreignUuid('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('acknowledgement_method', 20)->nullable();
            $table->text('acknowledgement_signature')->nullable();
            $table->string('confirmed_condition', 20)->nullable();
            $table->text('acknowledgement_notes')->nullable();
            $table->unsignedInteger('acknowledgement_reminder_count')->default(0);
            $table->timestampTz('last_ack_reminder_at')->nullable();

            $table->string('status', 20)->default('active');
            $table->timestampTz('returned_at')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'asset_id', 'status']);
            $table->index(['tenant_id', 'allocation_type']);
            $table->index(['tenant_id', 'person_type', 'person_id']);
            $table->index(['tenant_id', 'location_type']);
            $table->index(['tenant_id', 'recipient_user_id']);
            $table->index(['tenant_id', 'acknowledgement_status']);
            $table->index(['tenant_id', 'allocation_date']);
            $table->index(['tenant_id', 'expected_return_date']);
        });

        // ===== Return requests with condition assessment, damage charge and deduction/fine =====
        Schema::create('asset_return_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('allocation_id')->constrained('asset_allocations')->restrictOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->restrictOnDelete();
            $table->string('return_number', 40);

            $table->date('return_date');
            $table->foreignUuid('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('returned_by_name', 200)->nullable();
            $table->foreignUuid('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('received_by_name', 200)->nullable();

            // Condition assessment
            $table->string('allocation_condition', 20);
            $table->string('condition_at_return', 30);
            $table->boolean('condition_degraded')->default(false);
            $table->string('damage_assessment', 30)->nullable();
            $table->text('damage_description')->nullable();
            $table->json('damage_photos')->nullable();
            $table->text('notes')->nullable();

            // Damage responsibility and charge
            $table->string('responsible_person_type', 20)->nullable();
            $table->uuid('responsible_person_id')->nullable();
            $table->string('responsible_person_name', 200)->nullable();
            $table->decimal('repair_cost_estimate', 14, 2)->default(0);
            $table->decimal('damage_charge', 14, 2)->default(0);
            $table->string('charge_process_type', 20)->default('none');
            $table->string('charge_process_status', 20)->default('not_applicable');
            $table->string('charge_reference', 200)->nullable();
            $table->text('charge_notes')->nullable();
            $table->timestampTz('charge_processed_at')->nullable();
            $table->foreignUuid('charge_processed_by')->nullable()->constrained('users')->nullOnDelete();

            // Post-return asset status and maintenance queue
            $table->string('post_return_status', 30);
            $table->boolean('maintenance_required')->default(false);

            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'return_number']);
            $table->index(['tenant_id', 'asset_id']);
            $table->index(['tenant_id', 'allocation_id']);
            $table->index(['tenant_id', 'return_date']);
            $table->index(['tenant_id', 'condition_at_return']);
            $table->index(['tenant_id', 'charge_process_status']);
        });

        // ===== Maintenance queue entries (auto-created for repair-needed returns; extended in Phase 3) =====
        Schema::create('asset_maintenance_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_id')->constrained('assets')->restrictOnDelete();
            $table->foreignUuid('return_request_id')->nullable()->constrained('asset_return_requests')->nullOnDelete();
            $table->string('request_number', 40);
            $table->string('source', 30)->default('manual');
            $table->string('issue_type', 30)->nullable();
            $table->text('issue_description')->nullable();
            $table->string('urgency_level', 20)->default('normal');
            $table->string('status', 30)->default('submitted');
            $table->date('request_date');
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('asset_location', 255)->nullable();
            $table->json('photos')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('auto_created')->default(false);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'request_number']);
            $table->index(['tenant_id', 'asset_id', 'status']);
            $table->index(['tenant_id', 'return_request_id']);
            $table->index(['tenant_id', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_maintenance_requests');
        Schema::dropIfExists('asset_return_requests');
        Schema::dropIfExists('asset_allocations');
    }
};
