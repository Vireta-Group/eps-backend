<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\AssetMaintenanceRequest;
use App\Services\Asset\AssetMaintenanceRequestService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 3: Maintenance Requests & Work Orders - repair request with mandatory issue photo, issue types, urgency/SLA (Normal 7 days, Urgent 48h, Critical 24h, Emergency immediate), auto-assignment by category rule, internal staff or external vendor assignment, status flow (Submitted > Assigned > In Progress > Pending Parts > Completed > Verified > Closed), comments, progress photos and requester tracking.', weight: 177)]
class AssetMaintenanceRequestController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetMaintenanceRequestService $maintenanceRequests
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->maintenanceRequests->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::STATUSES))],
            'urgency_level' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::URGENCIES))],
            'priority' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::PRIORITIES))],
            'request_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::REQUEST_TYPES))],
            'source' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::SOURCES))],
            'assignment_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::ASSIGNMENT_TYPES))],
            'issue_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetMaintenanceRequest::ISSUE_TYPES))],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'assigned_user_id' => ['sometimes', 'nullable', 'uuid'],
            'assigned_vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'schedule_id' => ['sometimes', 'nullable', 'uuid'],
            'sla_breached' => ['sometimes', 'nullable', 'boolean'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->maintenanceRequests->index(
            $request->user()->tenant_id,
            $request->only([
                'search', 'status', 'urgency_level', 'priority', 'request_type', 'source',
                'assignment_type', 'issue_type', 'asset_id', 'assigned_user_id', 'assigned_vendor_id',
                'schedule_id', 'sla_breached', 'date_from', 'date_to',
            ]),
            $this->perPage($request)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $repairIssueTypes = array_values(array_diff(array_keys(AssetMaintenanceRequest::ISSUE_TYPES), [AssetMaintenanceRequest::ISSUE_PREVENTIVE]));
        $validated = $request->validate([
            'asset_id' => ['required', 'uuid'],
            'issue_type' => ['required', Rule::in($repairIssueTypes)],
            'issue_description' => ['required', 'string', 'max:5000'],
            'photos' => ['required', 'array', 'min:1', 'max:20'],
            'urgency_level' => ['required', Rule::in(array_keys(AssetMaintenanceRequest::URGENCIES))],
            'request_date' => ['sometimes', 'nullable', 'date'],
            'requester_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'asset_location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sla_hours' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:8760'],
            'is_emergency_repair' => ['sometimes', 'boolean'],
            'is_warranty_work' => ['sometimes', 'boolean'],
            'warranty_reference' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        return $this->attempt(fn () => $this->maintenanceRequests->create(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Maintenance request submitted successfully.', 201);
    }

    public function show(Request $request, string $maintenanceRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->maintenanceRequests->show($request->user()->tenant_id, $maintenanceRequest));
    }

    public function assign(Request $request, string $maintenanceRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'assignment_type' => ['required', Rule::in(array_keys(AssetMaintenanceRequest::ASSIGNMENT_TYPES))],
            'assigned_user_id' => ['sometimes', 'nullable', 'uuid'],
            'assigned_vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(fn () => $this->maintenanceRequests->assign(
            $request->user()->tenant_id,
            $maintenanceRequest,
            $validated,
            $request->user()
        ), 'Maintenance request assigned successfully.');
    }

    public function updateStatus(Request $request, string $maintenanceRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(AssetMaintenanceRequest::STATUSES))],
            'comment' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'photos' => ['sometimes', 'nullable', 'array', 'max:20'],
            'completion_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'verification_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->attempt(fn () => $this->maintenanceRequests->updateStatus(
            $request->user()->tenant_id,
            $maintenanceRequest,
            $validated,
            $request->user()
        ), 'Maintenance request status updated successfully.');
    }

    public function addComment(Request $request, string $maintenanceRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'comment' => ['required', 'string', 'max:5000'],
            'photos' => ['sometimes', 'nullable', 'array', 'max:20'],
        ]);

        return $this->attempt(fn () => $this->maintenanceRequests->addComment(
            $request->user()->tenant_id,
            $maintenanceRequest,
            $validated,
            $request->user()
        ), 'Maintenance request comment added successfully.', 201);
    }

    public function addProgressPhotos(Request $request, string $maintenanceRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'photos' => ['required', 'array', 'min:1', 'max:20'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(fn () => $this->maintenanceRequests->addProgressPhotos(
            $request->user()->tenant_id,
            $maintenanceRequest,
            $validated,
            $request->user()
        ), 'Progress photos added successfully.', 201);
    }

    public function track(Request $request, string $requestNumber): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->maintenanceRequests->track(
            $request->user()->tenant_id,
            $requestNumber
        ));
    }
}
