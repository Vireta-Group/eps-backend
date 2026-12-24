<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\CctvBlindSpot;
use App\Models\CctvCamera;
use App\Models\CctvHealthCheck;
use App\Models\CctvLayout;
use App\Models\CctvMaintenanceRecord;
use App\Models\User;
use App\Services\Security\CctvCameraService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'CCTV integration: camera setup/list with credentials protection, floor maps and coverage area, blind spots, health monitoring/offline alerts, live feed dashboard and per-camera feed, PTZ control/presets/patrols, camera permissions, session access logs and multi-camera layouts.', weight: 116)]
class CctvCameraController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected CctvCameraService $cameras
    ) {
    }

    protected function canAccessCctv(User $user): bool
    {
        if ($this->isSecurityAdmin($user)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'security_manager',
            'security_officer',
            'security_staff',
            'security_guard',
            'gate_staff',
        ]);
    }

    protected function validationFailure(ValidationException $e): JsonResponse
    {
        $status = str_contains(strtolower($e->getMessage()), 'permission') ? 403 : 422;

        return $this->securityError($e->getMessage(), $status, ['errors' => $e->errors()]);
    }

    public function meta(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to access CCTV settings.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->meta(),
        ]);
    }

    // ===== Camera List / Setup =====

    public function camerasIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view CCTV cameras.', 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::in(CctvCamera::STATUSES)],
            'location_type' => ['nullable', Rule::in(array_keys(CctvCamera::LOCATION_TYPES))],
            'camera_type' => ['nullable', Rule::in(array_keys(CctvCamera::CAMERA_TYPES))],
            'environment' => ['nullable', Rule::in(array_keys(CctvCamera::ENVIRONMENTS))],
            'floor_map_id' => ['nullable', 'uuid'],
            'school_class_id' => ['nullable', 'uuid'],
            'school_section_id' => ['nullable', 'uuid'],
            'is_active' => ['nullable', 'boolean'],
            'is_wireless' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->listCameras($request->user()->tenant_id, $validated, $perPage, $request->user()),
        ]);
    }

    public function camerasStore(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to register CCTV cameras.', 403);
        }

        $validated = $request->validate([
            'camera_code' => ['nullable', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:150'],
            'location_type' => ['nullable', Rule::in(array_keys(CctvCamera::LOCATION_TYPES))],
            'location_details' => ['nullable', 'string', 'max:255'],
            'coverage_area' => ['nullable', 'string'],
            'camera_type' => ['nullable', Rule::in(array_keys(CctvCamera::CAMERA_TYPES))],
            'resolution' => ['nullable', Rule::in(array_keys(CctvCamera::RESOLUTIONS))],
            'environment' => ['nullable', Rule::in(array_keys(CctvCamera::ENVIRONMENTS))],
            'ip_address' => ['nullable', 'string', 'max:100'],
            'rtsp_url' => ['nullable', 'string', 'max:500'],
            'username' => ['nullable', 'string', 'max:150'],
            'password' => ['nullable', 'string', 'max:255'],
            'dvr_nvr_info' => ['nullable', 'string', 'max:500'],
            'installation_date' => ['nullable', 'date'],
            'floor_map_id' => ['nullable', 'uuid'],
            'map_x' => ['nullable', 'numeric'],
            'map_y' => ['nullable', 'numeric'],
            'coverage_radius' => ['nullable', 'numeric', 'min:0'],
            'coverage_polygon' => ['nullable', 'array'],
            'school_class_id' => ['nullable', 'uuid'],
            'school_section_id' => ['nullable', 'uuid'],
            'is_wireless' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in(CctvCamera::STATUSES)],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->createCamera($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'CCTV camera registered.',
        ], 201);
    }

    public function camerasShow(Request $request, string $camera): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to view CCTV camera credentials.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->cameraDetail($request->user()->tenant_id, $camera),
        ]);
    }

    public function camerasUpdate(Request $request, string $camera): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update CCTV cameras.', 403);
        }

        $validated = $request->validate([
            'camera_code' => ['sometimes', 'required', 'string', 'max:50'],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'location_type' => ['sometimes', 'required', Rule::in(array_keys(CctvCamera::LOCATION_TYPES))],
            'location_details' => ['sometimes', 'nullable', 'string', 'max:255'],
            'coverage_area' => ['sometimes', 'nullable', 'string'],
            'camera_type' => ['sometimes', 'required', Rule::in(array_keys(CctvCamera::CAMERA_TYPES))],
            'resolution' => ['sometimes', 'required', Rule::in(array_keys(CctvCamera::RESOLUTIONS))],
            'environment' => ['sometimes', 'required', Rule::in(array_keys(CctvCamera::ENVIRONMENTS))],
            'ip_address' => ['sometimes', 'nullable', 'string', 'max:100'],
            'rtsp_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'username' => ['sometimes', 'nullable', 'string', 'max:150'],
            'password' => ['sometimes', 'nullable', 'string', 'max:255'],
            'dvr_nvr_info' => ['sometimes', 'nullable', 'string', 'max:500'],
            'installation_date' => ['sometimes', 'nullable', 'date'],
            'floor_map_id' => ['sometimes', 'nullable', 'uuid'],
            'map_x' => ['sometimes', 'nullable', 'numeric'],
            'map_y' => ['sometimes', 'nullable', 'numeric'],
            'coverage_radius' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'coverage_polygon' => ['sometimes', 'nullable', 'array'],
            'school_class_id' => ['sometimes', 'nullable', 'uuid'],
            'school_section_id' => ['sometimes', 'nullable', 'uuid'],
            'is_wireless' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'required', Rule::in(CctvCamera::STATUSES)],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->updateCamera($request->user()->tenant_id, $camera, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'CCTV camera updated.',
        ]);
    }

    public function camerasDestroy(Request $request, string $camera): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete CCTV cameras.', 403);
        }

        $this->cameras->deleteCamera($request->user()->tenant_id, $camera);

        return response()->json([
            'status' => 'success',
            'message' => 'CCTV camera deleted.',
        ]);
    }

    // ===== Camera Health Monitoring =====

    public function cameraHealthStore(Request $request, string $camera): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to record camera health checks.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['online', 'offline'])],
            'checked_at' => ['nullable', 'date'],
            'quality_status' => ['nullable', Rule::in(CctvHealthCheck::QUALITY_STATUSES)],
            'is_flagged' => ['nullable', 'boolean'],
            'is_blurry' => ['nullable', 'boolean'],
            'is_black' => ['nullable', 'boolean'],
            'battery_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'battery_status' => ['nullable', 'string', 'max:30'],
            'storage_status' => ['nullable', 'string', 'max:30'],
            'storage_used_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'latency_ms' => ['nullable', 'integer', 'min:0'],
            'source' => ['nullable', Rule::in(['manual', 'auto', 'api'])],
            'notes' => ['nullable', 'string'],
            'raw_payload' => ['nullable', 'array'],
        ]);

        try {
            $data = $this->cameras->recordHealthCheck($request->user()->tenant_id, $camera, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Camera health check recorded.',
        ], 201);
    }

    public function cameraHealthChecks(Request $request, string $camera): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view camera health checks.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['online', 'offline'])],
            'quality_status' => ['nullable', Rule::in(CctvHealthCheck::QUALITY_STATUSES)],
            'source' => ['nullable', Rule::in(['manual', 'auto', 'api'])],
            'is_flagged' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        $this->cameras->findCamera($request->user()->tenant_id, $camera);
        $validated['camera_id'] = $camera;

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->healthChecksList($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function healthChecksIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view camera health checks.', 403);
        }

        $validated = $request->validate([
            'camera_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(['online', 'offline'])],
            'quality_status' => ['nullable', Rule::in(CctvHealthCheck::QUALITY_STATUSES)],
            'source' => ['nullable', Rule::in(['manual', 'auto', 'api'])],
            'is_flagged' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->healthChecksList($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function healthSummary(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view camera health summary.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->healthSummary($request->user()->tenant_id),
        ]);
    }

    // ===== Live Feed Dashboard =====

    public function liveDashboard(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->liveDashboard($request->user()),
        ]);
    }

    public function liveFeed(Request $request, string $camera): JsonResponse
    {
        try {
            $data = $this->cameras->liveFeed($request->user(), $camera);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    // ===== Maintenance Records =====

    public function maintenanceIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view camera maintenance records.', 403);
        }

        $validated = $request->validate([
            'camera_id' => ['nullable', 'uuid'],
            'maintenance_type' => ['nullable', Rule::in(array_keys(CctvMaintenanceRecord::MAINTENANCE_TYPES))],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'due_only' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->listMaintenance($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function cameraMaintenanceIndex(Request $request, string $camera): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view camera maintenance records.', 403);
        }

        $validated = $request->validate([
            'maintenance_type' => ['nullable', Rule::in(array_keys(CctvMaintenanceRecord::MAINTENANCE_TYPES))],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'due_only' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);
        $validated['camera_id'] = $this->cameras->findCamera($request->user()->tenant_id, $camera)->id;

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->listMaintenance($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function cameraMaintenanceStore(Request $request, string $camera): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to add camera maintenance records.', 403);
        }

        $validated = $request->validate([
            'maintenance_type' => ['nullable', Rule::in(array_keys(CctvMaintenanceRecord::MAINTENANCE_TYPES))],
            'description' => ['nullable', 'string'],
            'performed_at' => ['required', 'date'],
            'performed_by' => ['nullable', 'string', 'max:150'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'next_maintenance_at' => ['nullable', 'date', 'after_or_equal:performed_at'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->createMaintenance($request->user()->tenant_id, $camera, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Maintenance record created.',
        ], 201);
    }

    public function maintenanceShow(Request $request, string $record): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view camera maintenance records.', 403);
        }

        $row = $this->cameras->findMaintenance($request->user()->tenant_id, $record);

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->maintenancePayload($row),
        ]);
    }

    public function maintenanceUpdate(Request $request, string $record): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update camera maintenance records.', 403);
        }

        $validated = $request->validate([
            'maintenance_type' => ['sometimes', 'required', Rule::in(array_keys(CctvMaintenanceRecord::MAINTENANCE_TYPES))],
            'description' => ['sometimes', 'nullable', 'string'],
            'performed_at' => ['sometimes', 'required', 'date'],
            'performed_by' => ['sometimes', 'nullable', 'string', 'max:150'],
            'cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'next_maintenance_at' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->updateMaintenance($request->user()->tenant_id, $record, $validated);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Maintenance record updated.',
        ]);
    }

    public function maintenanceDestroy(Request $request, string $record): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete camera maintenance records.', 403);
        }

        $this->cameras->deleteMaintenance($request->user()->tenant_id, $record);

        return response()->json([
            'status' => 'success',
            'message' => 'Maintenance record deleted.',
        ]);
    }

    // ===== Floor Maps =====

    public function floorMapsIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view CCTV floor maps.', 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->listFloorMaps($request->user()->tenant_id, $validated),
        ]);
    }

    public function floorMapsStore(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to create CCTV floor maps.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'building' => ['nullable', 'string', 'max:150'],
            'floor' => ['nullable', 'string', 'max:50'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'map_width' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'map_height' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'notes' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->createFloorMap($request->user()->tenant_id, $validated, $request->user()),
            'message' => 'Floor map created.',
        ], 201);
    }

    public function floorMapsShow(Request $request, string $floorMap): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view CCTV floor maps.', 403);
        }

        $map = $this->cameras->findFloorMap($request->user()->tenant_id, $floorMap);

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->floorMapPayload($map),
        ]);
    }

    public function floorMapsView(Request $request, string $floorMap): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view CCTV floor maps.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->floorMapView($request->user()->tenant_id, $floorMap),
        ]);
    }

    public function floorMapsUpdate(Request $request, string $floorMap): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update CCTV floor maps.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'building' => ['sometimes', 'nullable', 'string', 'max:150'],
            'floor' => ['sometimes', 'nullable', 'string', 'max:50'],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'map_width' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20000'],
            'map_height' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20000'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $data = $this->cameras->updateFloorMap($request->user()->tenant_id, $floorMap, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Floor map updated.',
        ]);
    }

    public function floorMapsDestroy(Request $request, string $floorMap): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete CCTV floor maps.', 403);
        }

        $this->cameras->deleteFloorMap($request->user()->tenant_id, $floorMap);

        return response()->json([
            'status' => 'success',
            'message' => 'Floor map deleted.',
        ]);
    }

    // ===== Blind Spots =====

    public function blindSpotsIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view CCTV blind spots.', 403);
        }

        $validated = $request->validate([
            'floor_map_id' => ['nullable', 'uuid'],
            'camera_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(CctvBlindSpot::STATUSES)],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 50);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->listBlindSpots($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function blindSpotsStore(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to mark CCTV blind spots.', 403);
        }

        $validated = $request->validate([
            'floor_map_id' => ['nullable', 'uuid'],
            'camera_id' => ['nullable', 'uuid'],
            'label' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'map_x' => ['nullable', 'numeric'],
            'map_y' => ['nullable', 'numeric'],
            'area_radius' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in(CctvBlindSpot::STATUSES)],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->createBlindSpot($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Blind spot marked.',
        ], 201);
    }

    public function blindSpotsUpdate(Request $request, string $blindSpot): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update CCTV blind spots.', 403);
        }

        $validated = $request->validate([
            'floor_map_id' => ['sometimes', 'nullable', 'uuid'],
            'camera_id' => ['sometimes', 'nullable', 'uuid'],
            'label' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string'],
            'map_x' => ['sometimes', 'nullable', 'numeric'],
            'map_y' => ['sometimes', 'nullable', 'numeric'],
            'area_radius' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', 'required', Rule::in(CctvBlindSpot::STATUSES)],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->updateBlindSpot($request->user()->tenant_id, $blindSpot, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Blind spot updated.',
        ]);
    }

    public function blindSpotsDestroy(Request $request, string $blindSpot): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete CCTV blind spots.', 403);
        }

        $this->cameras->deleteBlindSpot($request->user()->tenant_id, $blindSpot);

        return response()->json([
            'status' => 'success',
            'message' => 'Blind spot deleted.',
        ]);
    }

    // ===== Access Control / Camera Permissions =====

    public function permissionsIndex(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to view CCTV camera permissions.', 403);
        }

        $validated = $request->validate([
            'camera_id' => ['nullable', 'string', 'max:64'],
            'user_id' => ['nullable', 'uuid'],
            'role_slug' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 50);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->listPermissions($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function permissionsStore(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to configure CCTV camera permissions.', 403);
        }

        $validated = $request->validate([
            'camera_id' => ['nullable', 'uuid'],
            'user_id' => ['nullable', 'uuid'],
            'role_slug' => ['nullable', 'string', 'max:100'],
            'can_view' => ['nullable', 'boolean'],
            'can_control_ptz' => ['nullable', 'boolean'],
            'can_export_clip' => ['nullable', 'boolean'],
            'can_share_clip' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->createPermission($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Camera permission created.',
        ], 201);
    }

    public function permissionsUpdate(Request $request, string $permission): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update CCTV camera permissions.', 403);
        }

        $validated = $request->validate([
            'can_view' => ['sometimes', 'boolean'],
            'can_control_ptz' => ['sometimes', 'boolean'],
            'can_export_clip' => ['sometimes', 'boolean'],
            'can_share_clip' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->updatePermission($request->user()->tenant_id, $permission, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Camera permission updated.',
        ]);
    }

    public function permissionsDestroy(Request $request, string $permission): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete CCTV camera permissions.', 403);
        }

        $this->cameras->deletePermission($request->user()->tenant_id, $permission);

        return response()->json([
            'status' => 'success',
            'message' => 'Camera permission deleted.',
        ]);
    }

    // ===== Session Logging =====

    public function accessLogsIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view CCTV access logs.', 403);
        }

        $validated = $request->validate([
            'camera_id' => ['nullable', 'uuid'],
            'user_id' => ['nullable', 'uuid'],
            'action' => ['nullable', 'string', 'max:40'],
            'incident_id' => ['nullable', 'uuid'],
            'permitted' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 50);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->listAccessLogs($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    // ===== PTZ Presets =====

    public function ptzPresetsIndex(Request $request, string $camera): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view PTZ presets.', 403);
        }

        try {
            $data = $this->cameras->listPresets($request->user()->tenant_id, $camera);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function ptzPresetsStore(Request $request, string $camera): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to create PTZ presets.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'preset_number' => ['nullable', 'integer', 'min:1', 'max:255'],
            'pan' => ['nullable', 'numeric'],
            'tilt' => ['nullable', 'numeric'],
            'zoom' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->createPreset($request->user()->tenant_id, $camera, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'PTZ preset created.',
        ], 201);
    }

    public function ptzPresetsUpdate(Request $request, string $camera, string $preset): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update PTZ presets.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'preset_number' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:255'],
            'pan' => ['sometimes', 'nullable', 'numeric'],
            'tilt' => ['sometimes', 'nullable', 'numeric'],
            'zoom' => ['sometimes', 'nullable', 'numeric'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->updatePreset($request->user()->tenant_id, $camera, $preset, $validated);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'PTZ preset updated.',
        ]);
    }

    public function ptzPresetsDestroy(Request $request, string $camera, string $preset): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete PTZ presets.', 403);
        }

        $this->cameras->deletePreset($request->user()->tenant_id, $camera, $preset);

        return response()->json([
            'status' => 'success',
            'message' => 'PTZ preset deleted.',
        ]);
    }

    // ===== PTZ Patrols =====

    public function ptzPatrolsIndex(Request $request, string $camera): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view PTZ patrols.', 403);
        }

        try {
            $data = $this->cameras->listPatrols($request->user()->tenant_id, $camera);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function ptzPatrolsStore(Request $request, string $camera): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to create PTZ patrols.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'steps' => ['nullable', 'array'],
            'steps.*.order' => ['nullable', 'integer', 'min:1'],
            'steps.*.preset_id' => ['nullable', 'uuid'],
            'steps.*.pan' => ['nullable', 'numeric'],
            'steps.*.tilt' => ['nullable', 'numeric'],
            'steps.*.zoom' => ['nullable', 'numeric'],
            'steps.*.duration_seconds' => ['nullable', 'integer', 'min:1'],
            'interval_seconds' => ['nullable', 'integer', 'min:5', 'max:3600'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->createPatrol($request->user()->tenant_id, $camera, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'PTZ patrol created.',
        ], 201);
    }

    public function ptzPatrolsUpdate(Request $request, string $camera, string $patrol): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update PTZ patrols.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'steps' => ['sometimes', 'nullable', 'array'],
            'steps.*.order' => ['nullable', 'integer', 'min:1'],
            'steps.*.preset_id' => ['nullable', 'uuid'],
            'steps.*.pan' => ['nullable', 'numeric'],
            'steps.*.tilt' => ['nullable', 'numeric'],
            'steps.*.zoom' => ['nullable', 'numeric'],
            'steps.*.duration_seconds' => ['nullable', 'integer', 'min:1'],
            'interval_seconds' => ['sometimes', 'integer', 'min:5', 'max:3600'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        try {
            $data = $this->cameras->updatePatrol($request->user()->tenant_id, $camera, $patrol, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'PTZ patrol updated.',
        ]);
    }

    public function ptzPatrolsDestroy(Request $request, string $camera, string $patrol): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete PTZ patrols.', 403);
        }

        $this->cameras->deletePatrol($request->user()->tenant_id, $camera, $patrol);

        return response()->json([
            'status' => 'success',
            'message' => 'PTZ patrol deleted.',
        ]);
    }

    // ===== PTZ Control =====

    public function ptzControl(Request $request, string $camera): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(CctvCameraService::PTZ_ACTIONS)],
            'speed' => ['nullable', 'integer', 'min:1', 'max:100'],
            'pan' => ['nullable', 'numeric'],
            'tilt' => ['nullable', 'numeric'],
            'zoom' => ['nullable', 'numeric'],
            'preset_id' => ['nullable', 'uuid'],
            'patrol_id' => ['nullable', 'uuid'],
        ]);

        try {
            $data = $this->cameras->ptzControl($request->user(), $camera, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'PTZ command accepted.',
        ]);
    }

    // ===== Live Feed Layouts =====

    protected function canUseLayouts(User $user): bool
    {
        return $this->canAccessCctv($user) || $this->canManageSecurity($user);
    }

    public function layoutsIndex(Request $request): JsonResponse
    {
        if (! $this->canUseLayouts($request->user())) {
            return $this->securityError('You are not allowed to view live feed layouts.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->cameras->listLayouts($request->user()),
        ]);
    }

    public function layoutsStore(Request $request): JsonResponse
    {
        if (! $this->canUseLayouts($request->user())) {
            return $this->securityError('You are not allowed to create live feed layouts.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'layout_type' => ['nullable', Rule::in(CctvLayout::LAYOUT_TYPES)],
            'grid_rows' => ['nullable', 'integer', 'min:1', 'max:6'],
            'grid_cols' => ['nullable', 'integer', 'min:1', 'max:6'],
            'camera_slots' => ['nullable', 'array'],
            'camera_slots.*.slot' => ['nullable', 'integer', 'min:1'],
            'camera_slots.*.row' => ['nullable', 'integer', 'min:0', 'max:6'],
            'camera_slots.*.col' => ['nullable', 'integer', 'min:0', 'max:6'],
            'camera_slots.*.camera_id' => ['nullable', 'uuid'],
            'auto_rotation' => ['nullable', 'boolean'],
            'rotation_seconds' => ['nullable', 'integer', 'min:5', 'max:3600'],
            'fullscreen_default' => ['nullable', 'boolean'],
            'is_default' => ['nullable', 'boolean'],
            'is_shared' => ['nullable', 'boolean'],
        ]);

        try {
            $data = $this->cameras->createLayout($request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Layout created.',
        ], 201);
    }

    public function layoutsUpdate(Request $request, string $layout): JsonResponse
    {
        if (! $this->canUseLayouts($request->user())) {
            return $this->securityError('You are not allowed to update live feed layouts.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'layout_type' => ['sometimes', 'required', Rule::in(CctvLayout::LAYOUT_TYPES)],
            'grid_rows' => ['sometimes', 'integer', 'min:1', 'max:6'],
            'grid_cols' => ['sometimes', 'integer', 'min:1', 'max:6'],
            'camera_slots' => ['sometimes', 'nullable', 'array'],
            'camera_slots.*.slot' => ['nullable', 'integer', 'min:1'],
            'camera_slots.*.row' => ['nullable', 'integer', 'min:0', 'max:6'],
            'camera_slots.*.col' => ['nullable', 'integer', 'min:0', 'max:6'],
            'camera_slots.*.camera_id' => ['nullable', 'uuid'],
            'auto_rotation' => ['sometimes', 'boolean'],
            'rotation_seconds' => ['sometimes', 'integer', 'min:5', 'max:3600'],
            'fullscreen_default' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
            'is_shared' => ['sometimes', 'boolean'],
        ]);

        try {
            $data = $this->cameras->updateLayout($request->user(), $layout, $validated);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Layout updated.',
        ]);
    }

    public function layoutsDestroy(Request $request, string $layout): JsonResponse
    {
        if (! $this->canUseLayouts($request->user())) {
            return $this->securityError('You are not allowed to delete live feed layouts.', 403);
        }

        $this->cameras->deleteLayout($request->user(), $layout);

        return response()->json([
            'status' => 'success',
            'message' => 'Layout deleted.',
        ]);
    }
}
