<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\AssetMaintenanceSchedule;
use App\Services\Asset\AssetMaintenanceScheduleService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 3: Preventive Maintenance Schedules - category templates (Computers, Vehicles, AC/Cooler, Generator, Lift) and custom schedules, frequency configuration, checklists/tools/priority, due automation, usage-based intervals, upcoming dashboard with today/week/month/overdue buckets and overdue escalation.', weight: 176)]
class AssetMaintenanceScheduleController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetMaintenanceScheduleService $schedules
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->schedules->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'frequency' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceSchedule::FREQUENCIES))],
            'priority' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceSchedule::PRIORITIES))],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceSchedule::STATUSES))],
            'assignment_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceSchedule::ASSIGNMENT_TYPES))],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'due_filter' => ['sometimes', 'nullable', Rule::in(['today', 'week', 'month', 'overdue'])],
        ]);

        return $this->attempt(fn () => $this->schedules->index(
            $request->user()->tenant_id,
            $request->only(['search', 'frequency', 'priority', 'status', 'assignment_type', 'asset_id', 'category_id', 'due_filter']),
            $this->perPage($request)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'asset_id' => ['required', 'uuid'],
            'task_name' => ['required', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'frequency' => ['required', Rule::in(array_keys(AssetMaintenanceSchedule::FREQUENCIES))],
            'day_of_week' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:6'],
            'day_of_month' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:31'],
            'custom_interval_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'usage_metric' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceSchedule::USAGE_METRICS))],
            'usage_interval' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'estimated_duration_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000'],
            'assignment_type' => ['required', Rule::in(array_keys(AssetMaintenanceSchedule::ASSIGNMENT_TYPES))],
            'assigned_user_id' => ['sometimes', 'nullable', 'uuid'],
            'assigned_vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'assigned_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'estimated_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'checklist' => ['sometimes', 'nullable', 'array'],
            'tools_required' => ['sometimes', 'nullable', 'array'],
            'priority' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceSchedule::PRIORITIES))],
            'service_interruption' => ['sometimes', 'boolean'],
            'interruption_details' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'next_due_date' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceSchedule::STATUSES))],
        ]);

        return $this->attempt(fn () => $this->schedules->create(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Preventive maintenance schedule created successfully.', 201);
    }

    public function show(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->schedules->show($request->user()->tenant_id, $schedule));
    }

    public function update(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'task_name' => ['sometimes', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'frequency' => ['sometimes', Rule::in(array_keys(AssetMaintenanceSchedule::FREQUENCIES))],
            'day_of_week' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:6'],
            'day_of_month' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:31'],
            'custom_interval_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'usage_metric' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceSchedule::USAGE_METRICS))],
            'usage_interval' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'estimated_duration_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000'],
            'assignment_type' => ['sometimes', Rule::in(array_keys(AssetMaintenanceSchedule::ASSIGNMENT_TYPES))],
            'assigned_user_id' => ['sometimes', 'nullable', 'uuid'],
            'assigned_vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'assigned_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'estimated_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'checklist' => ['sometimes', 'nullable', 'array'],
            'tools_required' => ['sometimes', 'nullable', 'array'],
            'priority' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceSchedule::PRIORITIES))],
            'service_interruption' => ['sometimes', 'boolean'],
            'interruption_details' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'next_due_date' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceSchedule::STATUSES))],
        ]);

        return $this->attempt(fn () => $this->schedules->update(
            $request->user()->tenant_id,
            $schedule,
            $validated,
            $request->user()
        ), 'Preventive maintenance schedule updated successfully.');
    }

    public function applyDefaults(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'template_category' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceScheduleService::DEFAULT_TEMPLATES))],
        ]);

        return $this->attempt(fn () => $this->schedules->applyDefaults(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Default preventive maintenance schedules applied successfully.', 201);
    }

    public function upcoming(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->schedules->upcoming($request->user()->tenant_id));
    }

    public function recordUsage(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'reading' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'increment' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(fn () => $this->schedules->recordUsage(
            $request->user()->tenant_id,
            $schedule,
            $validated,
            $request->user()
        ), 'Usage reading recorded successfully.');
    }

    public function processDue(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date' => ['sometimes', 'nullable', 'date'],
        ]);
        $tenantId = $request->user()->tenant_id;
        $date = $validated['date'] ?? null;

        return $this->attempt(function () use ($tenantId, $date) {
            $generated = $this->schedules->processDueWorkOrders($tenantId, $date);
            $escalated = $this->schedules->processOverdueEscalations($tenantId, $date);

            return [
                'process_date' => $date ?? now()->toDateString(),
                'work_orders_generated' => $generated['generated_count'],
                'work_orders_skipped' => $generated['skipped_count'],
                'overdue_escalated' => $escalated['escalated_count'],
                'generated_items' => $generated['items'],
                'escalation_items' => $escalated['items'],
            ];
        }, 'Due preventive maintenance processing completed.');
    }
}
