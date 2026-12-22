<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 15 (Event Management) - Phase 1: Event Planning
     * Event CRUD + approval workflow, committee, budget planning & revisions,
     * tasks & dependencies, milestones, event-day schedule, checklists & templates,
     * and volunteer role structure (used for duplication; expanded in Phase 3).
     */
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name_en', 200);
            $table->string('name_bn', 200)->nullable();
            $table->string('code', 40);
            $table->string('event_type', 60);
            $table->string('category', 30);
            $table->string('scale', 30)->default('internal');
            $table->text('description')->nullable();
            $table->text('objectives')->nullable();
            $table->text('expected_outcome')->nullable();
            $table->timestampTz('start_at');
            $table->timestampTz('end_at')->nullable();
            $table->boolean('is_multi_day')->default(false);
            $table->string('venue_type', 20)->default('school');
            $table->string('venue_room', 150)->nullable();
            $table->string('venue_name', 200)->nullable();
            $table->text('venue_address')->nullable();
            $table->string('online_platform', 100)->nullable();
            $table->string('online_link', 500)->nullable();
            $table->unsignedInteger('expected_attendees')->nullable();
            $table->unsignedInteger('max_capacity')->nullable();
            $table->foreignUuid('organizer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('organizer_name', 150)->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('approval_status', 30)->default('draft');
            $table->string('visibility', 10)->default('private');
            $table->string('cover_image', 500)->nullable();
            $table->string('banner_image', 500)->nullable();
            $table->jsonb('banner_design')->nullable();
            $table->foreignUuid('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('submitted_at')->nullable();
            $table->foreignUuid('department_head_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('department_head_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('department_head_reviewed_at')->nullable();
            $table->text('department_head_comments')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->text('approval_comments')->nullable();
            $table->foreignUuid('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->text('postponed_reason')->nullable();
            $table->timestampTz('postponed_to')->nullable();
            $table->uuid('duplicated_from_id')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'approval_status']);
            $table->index(['tenant_id', 'event_type']);
            $table->index(['tenant_id', 'start_at']);
        });

        Schema::create('event_approval_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('action', 40);
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 150)->nullable();
            $table->string('actor_role', 60)->nullable();
            $table->text('comments')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id']);
            $table->index(['tenant_id', 'action']);
        });

        Schema::create('event_committee_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 150);
            $table->string('role', 120)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->text('responsibilities')->nullable();
            $table->boolean('is_lead')->default(false);
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id']);
        });

        Schema::create('event_budgets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->unique()->constrained('events')->cascadeOnDelete();
            $table->string('title', 200)->nullable();
            $table->string('currency', 8)->default('BDT');
            $table->decimal('contingency_percent', 5, 2)->nullable();
            $table->decimal('total_estimated', 14, 2)->default(0);
            $table->decimal('total_approved', 14, 2)->default(0);
            $table->decimal('total_used', 14, 2)->default(0);
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('revision_count')->default(0);
            $table->foreignUuid('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('submitted_at')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->foreignUuid('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignUuid('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('locked_at')->nullable();
            $table->timestampTz('warning_notified_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('event_budget_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('budget_id')->constrained('event_budgets')->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('category', 40);
            $table->string('sub_item_name', 150);
            $table->text('description')->nullable();
            $table->decimal('estimated_amount', 14, 2)->default(0);
            $table->decimal('approved_amount', 14, 2)->nullable();
            $table->decimal('actual_amount', 14, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'budget_id']);
            $table->index(['tenant_id', 'event_id', 'category']);
        });

        Schema::create('event_budget_revisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('budget_id')->constrained('event_budgets')->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->unsignedInteger('revision_number');
            $table->text('reason');
            $table->text('change_summary')->nullable();
            $table->decimal('previous_total', 14, 2)->default(0);
            $table->decimal('new_total', 14, 2)->default(0);
            $table->decimal('difference', 14, 2)->default(0);
            $table->jsonb('previous_snapshot')->nullable();
            $table->jsonb('proposed_snapshot')->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('requested_at')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('review_comments')->nullable();
            $table->timestampsTz();

            $table->unique(['budget_id', 'revision_number']);
            $table->index(['tenant_id', 'event_id', 'status']);
        });

        Schema::create('event_tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('category', 20)->default('pre_event');
            $table->string('priority', 10)->default('medium');
            $table->string('assigned_to_type', 20)->nullable();
            $table->uuid('assigned_to_id')->nullable();
            $table->string('assigned_to_name', 150)->nullable();
            $table->timestampTz('due_at')->nullable();
            $table->decimal('estimated_hours', 6, 2)->nullable();
            $table->text('resources_needed')->nullable();
            $table->decimal('budget_allocation', 14, 2)->default(0);
            $table->string('status', 20)->default('not_started');
            $table->text('blocked_reason')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('evidence_path', 500)->nullable();
            $table->text('evidence_note')->nullable();
            $table->timestampTz('overdue_notified_at')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'status']);
            $table->index(['tenant_id', 'event_id', 'category']);
            $table->index(['tenant_id', 'event_id', 'priority']);
            $table->index(['tenant_id', 'assigned_to_id']);
            $table->index(['tenant_id', 'due_at']);
        });

        Schema::create('event_task_dependencies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('task_id')->constrained('event_tasks')->cascadeOnDelete();
            $table->foreignUuid('depends_on_task_id')->constrained('event_tasks')->cascadeOnDelete();
            $table->timestampsTz();

            $table->unique(['task_id', 'depends_on_task_id']);
            $table->index(['tenant_id', 'depends_on_task_id']);
        });

        Schema::create('event_milestones', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('milestone_type', 50)->default('custom');
            $table->text('description')->nullable();
            $table->timestampTz('target_date')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->string('status', 20)->default('pending');
            $table->boolean('is_critical_path')->default(false);
            $table->foreignUuid('depends_on_id')->nullable()->constrained('event_milestones')->nullOnDelete();
            $table->unsignedInteger('sequence')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'sequence']);
            $table->index(['tenant_id', 'milestone_type']);
        });

        Schema::create('event_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->date('schedule_date')->nullable();
            $table->string('start_time', 8);
            $table->string('end_time', 8)->nullable();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->text('mc_guide')->nullable();
            $table->string('location', 150)->nullable();
            $table->string('responsible_person', 150)->nullable();
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'schedule_date', 'sort_order']);
        });

        Schema::create('event_checklist_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 200);
            $table->string('checklist_type', 20)->default('custom');
            $table->text('description')->nullable();
            $table->jsonb('items')->nullable();
            $table->boolean('is_system')->default(false);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'checklist_type']);
        });

        Schema::create('event_checklists', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('template_id')->nullable()->constrained('event_checklist_templates')->nullOnDelete();
            $table->string('title', 200);
            $table->string('checklist_type', 20)->default('custom');
            $table->text('description')->nullable();
            $table->timestampTz('last_alert_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'checklist_type']);
        });

        Schema::create('event_checklist_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('checklist_id')->constrained('event_checklists')->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('section', 120)->nullable();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->foreignUuid('responsible_person_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('responsible_person_name', 150)->nullable();
            $table->timestampTz('due_date')->nullable();
            $table->boolean('is_completed')->default(false);
            $table->timestampTz('completed_at')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestampsTz();

            $table->index(['tenant_id', 'checklist_id', 'sort_order']);
            $table->index(['tenant_id', 'event_id', 'is_completed']);
        });

        Schema::create('event_volunteer_roles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('name', 150);
            $table->text('responsibilities')->nullable();
            $table->text('required_skills')->nullable();
            $table->unsignedInteger('number_needed')->default(0);
            $table->string('shift', 20)->nullable();
            $table->string('location', 150)->nullable();
            $table->foreignUuid('supervisor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('supervisor_name', 150)->nullable();
            $table->string('dress_code', 150)->nullable();
            $table->text('special_instructions')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_volunteer_roles');
        Schema::dropIfExists('event_checklist_items');
        Schema::dropIfExists('event_checklists');
        Schema::dropIfExists('event_checklist_templates');
        Schema::dropIfExists('event_schedules');
        Schema::dropIfExists('event_milestones');
        Schema::dropIfExists('event_task_dependencies');
        Schema::dropIfExists('event_tasks');
        Schema::dropIfExists('event_budget_revisions');
        Schema::dropIfExists('event_budget_items');
        Schema::dropIfExists('event_budgets');
        Schema::dropIfExists('event_committee_members');
        Schema::dropIfExists('event_approval_logs');
        Schema::dropIfExists('events');
    }
};
