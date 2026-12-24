<?php

namespace App\Services\Security;

use App\Models\CctvBlindSpot;
use App\Models\CctvCamera;
use App\Models\CctvCameraPermission;
use App\Models\CctvFloorMap;
use App\Models\CctvHealthCheck;
use App\Models\CctvLayout;
use App\Models\CctvMaintenanceRecord;
use App\Models\CctvPtzPatrol;
use App\Models\CctvPtzPreset;
use App\Models\CctvRecordingSchedule;
use App\Models\CctvRecordingSetting;
use App\Models\CctvSetting;
use App\Models\SchoolClass;
use App\Models\SchoolSection;
use App\Models\SecurityIncident;
use App\Models\SecurityIncidentEvidence;
use App\Models\SecurityIncidentFollowup;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\CctvHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CctvCameraService
{
    use CctvHelpers;

    public const PTZ_ACTIONS = [
        'pan_left',
        'pan_right',
        'pan_up',
        'pan_down',
        'zoom_in',
        'zoom_out',
        'stop',
        'go_preset',
        'start_patrol',
        'stop_patrol',
    ];

    public function __construct(
        protected NotificationEngine $engine
    ) {
    }

    public function meta(): array
    {
        return [
            'default_settings' => CctvSetting::DEFAULTS,
            'location_types' => $this->options(CctvCamera::LOCATION_TYPES),
            'camera_types' => $this->options(CctvCamera::CAMERA_TYPES),
            'resolutions' => $this->options(CctvCamera::RESOLUTIONS),
            'environments' => $this->options(CctvCamera::ENVIRONMENTS),
            'camera_statuses' => CctvCamera::STATUSES,
            'maintenance_types' => $this->options(CctvMaintenanceRecord::MAINTENANCE_TYPES),
            'blind_spot_statuses' => CctvBlindSpot::STATUSES,
            'ptz_actions' => self::PTZ_ACTIONS,
            'layout_types' => CctvLayout::LAYOUT_TYPES,
            'layout_grids' => CctvLayout::GRIDS,
            'recording_types' => $this->options(CctvRecordingSchedule::RECORDING_TYPES),
            'schedule_modes' => $this->options(CctvRecordingSchedule::SCHEDULE_MODES),
            'schedule_days' => CctvRecordingSchedule::DAYS,
            'default_school_start' => CctvRecordingSchedule::DEFAULT_SCHOOL_START,
            'default_school_end' => CctvRecordingSchedule::DEFAULT_SCHOOL_END,
            'recording_qualities' => $this->options(CctvRecordingSetting::QUALITIES),
            'recording_fps_options' => CctvRecordingSetting::FPS_OPTIONS,
            'recording_compressions' => CctvRecordingSetting::COMPRESSIONS,
            'incident_types' => $this->options(SecurityIncident::TYPES),
            'incident_severities' => SecurityIncident::SEVERITIES,
            'incident_statuses' => SecurityIncident::STATUSES,
            'evidence_types' => $this->options(SecurityIncidentEvidence::TYPES),
            'followup_statuses' => SecurityIncidentFollowup::STATUSES,
            'health_quality_statuses' => CctvHealthCheck::QUALITY_STATUSES,
        ];
    }

    protected function options(array $map): array
    {
        $out = [];
        foreach ($map as $value => $label) {
            $out[] = ['value' => $value, 'label' => $label];
        }

        return $out;
    }

    // ===== Camera List / Setup =====

    protected function applyViewerScope($query, User $viewer): void
    {
        $category = $this->cctvUserCategory($viewer);
        if ($category === 'teacher') {
            $scope = $this->cctvTeacherScope($viewer);
            if (! $scope['class_ids'] && ! $scope['section_ids']) {
                $query->whereRaw('1 = 0');

                return;
            }
            $query->where(function ($where) use ($scope) {
                if ($scope['class_ids']) {
                    $where->whereIn('school_class_id', $scope['class_ids']);
                }
                if ($scope['section_ids']) {
                    if ($scope['class_ids']) {
                        $where->orWhereIn('school_section_id', $scope['section_ids']);
                    } else {
                        $where->whereIn('school_section_id', $scope['section_ids']);
                    }
                }
            });
        } elseif (in_array($category, ['privacy', 'none'], true)) {
            $query->whereRaw('1 = 0');
        }
    }

    public function listCameras(string $tenantId, array $filters = [], int $perPage = 25, ?User $viewer = null): LengthAwarePaginator
    {
        $query = CctvCamera::where('tenant_id', $tenantId)
            ->with(['floorMap', 'schoolClass', 'schoolSection']);

        if ($viewer) {
            $this->applyViewerScope($query, $viewer);
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('camera_code', 'ilike', $like)
                    ->orWhere('name', 'ilike', $like)
                    ->orWhere('location_details', 'ilike', $like)
                    ->orWhere('coverage_area', 'ilike', $like)
                    ->orWhere('ip_address', 'ilike', $like);
            });
        }
        foreach (['status', 'location_type', 'camera_type', 'environment', 'floor_map_id', 'school_class_id', 'school_section_id'] as $field) {
            if (isset($filters[$field]) && $filters[$field] !== '' && $filters[$field] !== null) {
                $query->where($field, $filters[$field]);
            }
        }
        foreach (['is_active', 'is_wireless'] as $flag) {
            if (isset($filters[$flag]) && $filters[$flag] !== '' && $filters[$flag] !== null) {
                $query->where($flag, filter_var($filters[$flag], FILTER_VALIDATE_BOOLEAN));
            }
        }

        return $query->orderBy('name')->paginate($perPage)
            ->through(fn (CctvCamera $camera) => $this->cameraPayload($camera, false));
    }

    public function findCamera(string $tenantId, string $id, array $with = []): CctvCamera
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $camera = CctvCamera::where('tenant_id', $tenantId)->with($with)->find($id);
        if (! $camera) {
            abort(404);
        }

        return $camera;
    }

    protected function assertAllowed(string $field, $value, array $allowed, string $label): void
    {
        if ($value !== null && ! in_array($value, $allowed, true)) {
            $this->fail($field, 'Invalid '.$label.'.');
        }
    }

    protected function resolveFloorMapId(string $tenantId, $floorMapId): ?string
    {
        if ($floorMapId === null || $floorMapId === '') {
            return null;
        }
        if (! Str::isUuid($floorMapId) || ! CctvFloorMap::where('tenant_id', $tenantId)->whereKey($floorMapId)->exists()) {
            $this->fail('floor_map_id', 'Floor map not found.');
        }

        return $floorMapId;
    }

    protected function resolveClassSection(string $tenantId, $classId, $sectionId): array
    {
        $classId = ($classId === null || $classId === '') ? null : $classId;
        $sectionId = ($sectionId === null || $sectionId === '') ? null : $sectionId;
        $section = null;
        if ($sectionId !== null) {
            if (! Str::isUuid($sectionId)) {
                $this->fail('school_section_id', 'Section not found.');
            }
            $section = SchoolSection::where('tenant_id', $tenantId)->find($sectionId);
            if (! $section) {
                $this->fail('school_section_id', 'Section not found.');
            }
        }
        if ($classId !== null) {
            if (! Str::isUuid($classId) || ! SchoolClass::where('tenant_id', $tenantId)->whereKey($classId)->exists()) {
                $this->fail('school_class_id', 'Class not found.');
            }
            if ($section && $section->school_class_id && $section->school_class_id !== $classId) {
                $this->fail('school_class_id', 'Selected section does not belong to this class.');
            }
        } elseif ($section?->school_class_id) {
            $classId = $section->school_class_id;
        }

        return [$classId, $sectionId];
    }

    public function createCamera(string $tenantId, array $data, User $actor): array
    {
        $this->assertAllowed('location_type', $data['location_type'] ?? 'custom', array_keys(CctvCamera::LOCATION_TYPES), 'location type');
        $this->assertAllowed('camera_type', $data['camera_type'] ?? 'ip', array_keys(CctvCamera::CAMERA_TYPES), 'camera type');
        $this->assertAllowed('resolution', $data['resolution'] ?? '1080p', array_keys(CctvCamera::RESOLUTIONS), 'resolution');
        $this->assertAllowed('environment', $data['environment'] ?? 'indoor', array_keys(CctvCamera::ENVIRONMENTS), 'environment');
        $status = $data['status'] ?? 'online';
        $this->assertAllowed('status', $status, CctvCamera::STATUSES, 'status');

        $floorMapId = $this->resolveFloorMapId($tenantId, $data['floor_map_id'] ?? null);
        [$classId, $sectionId] = $this->resolveClassSection($tenantId, $data['school_class_id'] ?? null, $data['school_section_id'] ?? null);

        $code = trim((string) ($data['camera_code'] ?? ''));
        if ($code === '') {
            $code = $this->nextNumber(CctvCamera::class, $tenantId, 'camera_code', 'CAM-');
        } elseif (CctvCamera::where('tenant_id', $tenantId)->where('camera_code', $code)->exists()) {
            $this->fail('camera_code', 'Camera code already exists.');
        }

        $now = now();
        $camera = CctvCamera::create([
            'tenant_id' => $tenantId,
            'camera_code' => $code,
            'name' => $data['name'],
            'location_type' => $data['location_type'] ?? 'custom',
            'location_details' => $data['location_details'] ?? null,
            'coverage_area' => $data['coverage_area'] ?? null,
            'camera_type' => $data['camera_type'] ?? 'ip',
            'resolution' => $data['resolution'] ?? '1080p',
            'environment' => $data['environment'] ?? 'indoor',
            'ip_address' => $data['ip_address'] ?? null,
            'rtsp_url' => $data['rtsp_url'] ?? null,
            'username' => $data['username'] ?? null,
            'password' => filled($data['password'] ?? null) ? $data['password'] : null,
            'dvr_nvr_info' => $data['dvr_nvr_info'] ?? null,
            'installation_date' => filled($data['installation_date'] ?? null) ? $data['installation_date'] : null,
            'floor_map_id' => $floorMapId,
            'map_x' => $data['map_x'] ?? null,
            'map_y' => $data['map_y'] ?? null,
            'coverage_radius' => $data['coverage_radius'] ?? null,
            'coverage_polygon' => $data['coverage_polygon'] ?? null,
            'school_class_id' => $classId,
            'school_section_id' => $sectionId,
            'is_wireless' => (bool) ($data['is_wireless'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'status' => $status,
            'last_seen_at' => $status === 'online' ? $now : null,
            'status_updated_at' => $now,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->cameraPayload($camera->fresh(['floorMap', 'schoolClass', 'schoolSection']), true);
    }

    public function updateCamera(string $tenantId, string $id, array $data, User $actor): array
    {
        $camera = $this->findCamera($tenantId, $id);
        $payload = [];

        foreach ([
            'name', 'location_details', 'coverage_area', 'ip_address', 'rtsp_url', 'username', 'dvr_nvr_info',
            'installation_date', 'map_x', 'map_y', 'coverage_radius', 'coverage_polygon', 'notes',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = ($data[$field] === '' && in_array($field, ['installation_date'], true)) ? null : $data[$field];
            }
        }
        if (! empty($data['password'])) {
            $payload['password'] = $data['password'];
        }
        if (array_key_exists('location_type', $data)) {
            $this->assertAllowed('location_type', $data['location_type'], array_keys(CctvCamera::LOCATION_TYPES), 'location type');
            $payload['location_type'] = $data['location_type'];
        }
        if (array_key_exists('camera_type', $data)) {
            $this->assertAllowed('camera_type', $data['camera_type'], array_keys(CctvCamera::CAMERA_TYPES), 'camera type');
            $payload['camera_type'] = $data['camera_type'];
        }
        if (array_key_exists('resolution', $data)) {
            $this->assertAllowed('resolution', $data['resolution'], array_keys(CctvCamera::RESOLUTIONS), 'resolution');
            $payload['resolution'] = $data['resolution'];
        }
        if (array_key_exists('environment', $data)) {
            $this->assertAllowed('environment', $data['environment'], array_keys(CctvCamera::ENVIRONMENTS), 'environment');
            $payload['environment'] = $data['environment'];
        }
        if (array_key_exists('camera_code', $data)) {
            $code = trim((string) $data['camera_code']);
            if ($code === '') {
                $this->fail('camera_code', 'Camera code cannot be empty.');
            }
            if (CctvCamera::where('tenant_id', $tenantId)->where('camera_code', $code)->where('id', '!=', $camera->id)->exists()) {
                $this->fail('camera_code', 'Camera code already exists.');
            }
            $payload['camera_code'] = $code;
        }
        if (array_key_exists('floor_map_id', $data)) {
            $payload['floor_map_id'] = $this->resolveFloorMapId($tenantId, $data['floor_map_id']);
        }
        if (array_key_exists('school_class_id', $data) || array_key_exists('school_section_id', $data)) {
            [$classId, $sectionId] = $this->resolveClassSection(
                $tenantId,
                array_key_exists('school_class_id', $data) ? $data['school_class_id'] : $camera->school_class_id,
                array_key_exists('school_section_id', $data) ? $data['school_section_id'] : $camera->school_section_id
            );
            $payload['school_class_id'] = $classId;
            $payload['school_section_id'] = $sectionId;
        }
        foreach (['is_wireless', 'is_active'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $payload[$flag] = (bool) $data[$flag];
            }
        }
        if (array_key_exists('status', $data)) {
            $this->assertAllowed('status', $data['status'], CctvCamera::STATUSES, 'status');
            $payload['status'] = $data['status'];
            if ($data['status'] !== $camera->status) {
                $payload['status_updated_at'] = now();
                if ($data['status'] === 'online') {
                    $payload['last_seen_at'] = now();
                    $payload['offline_alerted_at'] = null;
                } elseif ($data['status'] === 'offline') {
                    $payload['offline_alerted_at'] = null;
                } else {
                    $payload['offline_alerted_at'] = null;
                }
            }
        }
        $payload['updated_by'] = $actor->id;
        $camera->update($payload);

        return $this->cameraPayload($camera->fresh(['floorMap', 'schoolClass', 'schoolSection']), true);
    }

    public function deleteCamera(string $tenantId, string $id): void
    {
        $camera = $this->findCamera($tenantId, $id);
        $camera->delete();
    }

    public function cameraDetail(string $tenantId, string $id): array
    {
        $camera = $this->findCamera($tenantId, $id, ['floorMap', 'schoolClass', 'schoolSection', 'recordingSetting']);
        $data = $this->cameraPayload($camera, true);
        $data['maintenance_records'] = CctvMaintenanceRecord::where('tenant_id', $tenantId)
            ->where('camera_id', $camera->id)
            ->orderByDesc('performed_at')
            ->limit(20)
            ->get()
            ->map(fn (CctvMaintenanceRecord $record) => $this->maintenancePayload($record, $camera))
            ->all();
        $latestHealth = CctvHealthCheck::where('tenant_id', $tenantId)
            ->where('camera_id', $camera->id)
            ->orderByDesc('checked_at')
            ->first();
        $data['latest_health'] = $latestHealth ? $this->healthCheckPayload($latestHealth, $camera) : null;
        $data['active_incidents_count'] = SecurityIncident::where('tenant_id', $tenantId)
            ->where('camera_id', $camera->id)
            ->whereIn('status', ['open', 'under_investigation'])
            ->count();
        $data['recording_setting'] = $camera->recordingSetting?->toArray();
        $data['ptz_presets_count'] = CctvPtzPreset::where('tenant_id', $tenantId)->where('camera_id', $camera->id)->count();
        $data['ptz_patrols_count'] = CctvPtzPatrol::where('tenant_id', $tenantId)->where('camera_id', $camera->id)->count();

        return $data;
    }

    // ===== Camera Health Monitoring =====

    public function recordHealthCheck(string $tenantId, string $cameraId, array $data, User $actor): array
    {
        $camera = $this->findCamera($tenantId, $cameraId);
        $status = $data['status'] ?? 'online';
        $this->assertAllowed('status', $status, ['online', 'offline'], 'camera health status');

        $qualityStatus = $data['quality_status'] ?? null;
        $isBlurry = array_key_exists('is_blurry', $data) ? (bool) $data['is_blurry'] : ($qualityStatus === 'blurry');
        $isBlack = array_key_exists('is_black', $data) ? (bool) $data['is_black'] : ($qualityStatus === 'black');
        if (! $qualityStatus) {
            $qualityStatus = $isBlurry ? 'blurry' : ($isBlack ? 'black' : 'ok');
        }
        $this->assertAllowed('quality_status', $qualityStatus, CctvHealthCheck::QUALITY_STATUSES, 'quality status');
        $isFlagged = array_key_exists('is_flagged', $data)
            ? (bool) $data['is_flagged']
            : in_array($qualityStatus, ['blurry', 'black', 'no_signal'], true);

        $battery = $data['battery_percent'] ?? null;
        if ($battery !== null && $battery !== '') {
            $battery = max(0, min(100, (int) $battery));
        } else {
            $battery = null;
        }
        $batteryStatus = $data['battery_status'] ?? ($battery === null ? null : ($battery <= 20 ? 'low' : ($battery <= 50 ? 'medium' : 'ok')));
        $source = $data['source'] ?? 'manual';
        $this->assertAllowed('source', $source, ['manual', 'auto', 'api'], 'health check source');
        $checkedAt = ! empty($data['checked_at']) ? Carbon::parse($data['checked_at']) : now();

        $check = CctvHealthCheck::create([
            'tenant_id' => $tenantId,
            'camera_id' => $camera->id,
            'status' => $status,
            'checked_at' => $checkedAt,
            'quality_status' => $qualityStatus,
            'is_flagged' => $isFlagged,
            'is_blurry' => $isBlurry,
            'is_black' => $isBlack,
            'battery_percent' => $battery,
            'battery_status' => $batteryStatus,
            'storage_status' => $data['storage_status'] ?? null,
            'storage_used_percent' => $data['storage_used_percent'] ?? null,
            'latency_ms' => $data['latency_ms'] ?? null,
            'source' => $source,
            'notes' => $data['notes'] ?? null,
            'raw_payload' => $data['raw_payload'] ?? null,
            'created_by' => $actor->id,
        ]);

        $previousStatus = $camera->status;
        $update = ['status' => $status, 'status_updated_at' => $checkedAt];
        if ($status === 'online') {
            $update['last_seen_at'] = $checkedAt;
            $update['offline_alerted_at'] = null;
        } elseif ($previousStatus !== 'offline') {
            $update['offline_alerted_at'] = null;
        }
        $camera->update($update);
        $camera = $camera->fresh();

        $alertQueued = 0;
        if ($status === 'offline' && $camera->offline_alerted_at === null) {
            $alertQueued = $this->triggerCameraOfflineAlert($camera, $data['notes'] ?? null);
        }

        return [
            'health_check' => $this->healthCheckPayload($check->fresh(), $camera),
            'camera' => $this->cameraPayload($camera, false),
            'offline_alert_queued' => $alertQueued,
        ];
    }

    protected function triggerCameraOfflineAlert(CctvCamera $camera, ?string $detail = null): int
    {
        $setting = $this->cctvSettingsRow($camera->tenant_id);
        $queued = 0;
        $recipients = $setting->offline_alert_enabled ? $this->cctvRecipients($camera->tenant_id) : [];
        if ($recipients) {
            $now = now();
            $variables = [
                'camera_name' => $camera->name,
                'camera_code' => $camera->camera_code,
                'location' => $camera->location_details ?: (CctvCamera::LOCATION_TYPES[$camera->location_type] ?? $camera->location_type),
                'status' => 'offline',
                'last_seen_at' => $camera->last_seen_at?->format('d M Y, h:i A') ?? '-',
                'detail' => $detail ?: 'Camera heartbeat timeout / offline status detected.',
                'time' => $now->format('h:i A'),
                'date' => $now->format('d M Y'),
                'school_name' => $this->tenantName($camera->tenant_id),
                'subject' => 'CCTV Camera Offline Alert - '.$camera->name,
                'message' => 'CCTV camera '.$camera->name.' ('.$camera->camera_code.') is offline.',
            ];
            try {
                $result = $this->engine->trigger($camera->tenant_id, 'security.cctv.camera_offline', $variables, ['user_ids' => $recipients]);
                $queued = (int) ($result['queued'] ?? 0);
            } catch (\Throwable $e) {
                $queued = 0;
            }
        }
        $camera->update(['offline_alerted_at' => now()]);

        return $queued;
    }

    public function healthChecksList(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CctvHealthCheck::where('tenant_id', $tenantId)->with('camera');
        foreach (['camera_id', 'status', 'quality_status', 'source'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['is_flagged']) && $filters['is_flagged'] !== '' && $filters['is_flagged'] !== null) {
            $query->where('is_flagged', filter_var($filters['is_flagged'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['from'])) {
            $query->where('checked_at', '>=', Carbon::parse($filters['from']));
        }
        if (! empty($filters['to'])) {
            $query->where('checked_at', '<=', Carbon::parse($filters['to']));
        }

        return $query->orderByDesc('checked_at')->paginate($perPage)
            ->through(fn (CctvHealthCheck $check) => $this->healthCheckPayload($check));
    }

    public function healthSummary(string $tenantId): array
    {
        $setting = $this->cctvSettingsRow($tenantId);
        $cameras = CctvCamera::where('tenant_id', $tenantId)->orderBy('name')->get();
        $counts = array_fill_keys(CctvCamera::STATUSES, 0);
        $offlineCameras = [];
        foreach ($cameras as $camera) {
            $counts[$camera->status] = ($counts[$camera->status] ?? 0) + 1;
            if ($camera->status === 'offline') {
                $offlineCameras[] = $this->cameraPayload($camera, false);
            }
        }

        $latestChecks = CctvHealthCheck::where('tenant_id', $tenantId)
            ->orderByDesc('checked_at')
            ->get()
            ->unique('camera_id')
            ->keyBy('camera_id');
        $cameraMap = $cameras->keyBy('id');
        $flagged = [];
        $blurryCount = 0;
        $blackCount = 0;
        $lowBatteryCount = 0;
        $storageIssueCount = 0;
        foreach ($latestChecks as $check) {
            $camera = $cameraMap->get($check->camera_id);
            if (! $camera) {
                continue;
            }
            $isLowBattery = $check->battery_percent !== null && $check->battery_percent <= 20;
            $isStorageIssue = in_array((string) $check->storage_status, ['low', 'full'], true);
            if ($check->is_blurry) {
                $blurryCount++;
            }
            if ($check->is_black) {
                $blackCount++;
            }
            if ($isLowBattery) {
                $lowBatteryCount++;
            }
            if ($isStorageIssue) {
                $storageIssueCount++;
            }
            if ($check->is_flagged || $check->is_blurry || $check->is_black || $isLowBattery || $isStorageIssue) {
                $row = $this->healthCheckPayload($check, $camera);
                $row['low_battery'] = $isLowBattery;
                $row['storage_issue'] = $isStorageIssue;
                $flagged[] = $row;
            }
        }

        return [
            'total_cameras' => $cameras->count(),
            'active_cameras' => $cameras->where('is_active', true)->count(),
            'online' => $counts['online'] ?? 0,
            'offline' => $counts['offline'] ?? 0,
            'maintenance' => $counts['maintenance'] ?? 0,
            'faulty' => $counts['faulty'] ?? 0,
            'status_counts' => $counts,
            'offline_alert_enabled' => (bool) $setting->offline_alert_enabled,
            'auto_quality_detection' => (bool) $setting->auto_quality_detection,
            'flagged_count' => count($flagged),
            'blurry_count' => $blurryCount,
            'black_count' => $blackCount,
            'low_battery_count' => $lowBatteryCount,
            'storage_issue_count' => $storageIssueCount,
            'offline_cameras' => $offlineCameras,
            'flagged_cameras' => $flagged,
            'storage' => $this->storageStatus($tenantId),
            'checked_at' => now()->toIso8601String(),
        ];
    }

    public function processOfflineAlerts(?string $tenantId = null): array
    {
        $counts = [
            'tenants_processed' => 0,
            'cameras_marked_offline' => 0,
            'offline_alerts' => 0,
        ];
        $tenantIds = $tenantId
            ? array_values(array_filter([$tenantId], fn ($id) => is_string($id) && Str::isUuid($id)))
            : Tenant::pluck('id')->all();
        foreach ($tenantIds as $tid) {
            $counts['tenants_processed']++;
            $setting = $this->cctvSettingsRow($tid);
            $now = now();
            $timeoutMinutes = max(1, (int) $setting->heartbeat_timeout_minutes);
            $cutoff = $now->copy()->subMinutes($timeoutMinutes);

            $onlineCameras = CctvCamera::where('tenant_id', $tid)
                ->where('is_active', true)
                ->where('status', 'online')
                ->get();
            foreach ($onlineCameras as $camera) {
                $lastSignal = $camera->last_seen_at ?? $camera->status_updated_at ?? $camera->updated_at ?? $camera->created_at;
                if (! $lastSignal || $lastSignal->lt($cutoff)) {
                    $camera->update([
                        'status' => 'offline',
                        'status_updated_at' => $now,
                        'offline_alerted_at' => null,
                    ]);
                    $counts['cameras_marked_offline']++;
                }
            }

            if ($setting->offline_alert_enabled) {
                $unalerted = CctvCamera::where('tenant_id', $tid)
                    ->where('status', 'offline')
                    ->whereNull('offline_alerted_at')
                    ->get();
                foreach ($unalerted as $camera) {
                    $queued = $this->triggerCameraOfflineAlert($camera, 'Camera heartbeat timeout after '.$timeoutMinutes.' minutes.');
                    if ($queued > 0) {
                        $counts['offline_alerts']++;
                    }
                }
            }
        }

        return $counts;
    }

    // ===== Maintenance Records =====

    public function maintenancePayload(CctvMaintenanceRecord $record, ?CctvCamera $camera = null): array
    {
        $camera = $camera ?? $record->camera;
        $data = $record->toArray();
        $data['maintenance_type_label'] = CctvMaintenanceRecord::MAINTENANCE_TYPES[$record->maintenance_type] ?? $record->maintenance_type;
        $data['camera_name'] = $camera?->name;
        $data['camera_code'] = $camera?->camera_code;
        $data['creator_name'] = $this->userDisplayName($record->creator);
        $data['is_overdue'] = $record->next_maintenance_at !== null && $record->next_maintenance_at->lt(today());
        $data['is_due_soon'] = $record->next_maintenance_at !== null
            && ! $data['is_overdue']
            && $record->next_maintenance_at->lte(today()->addDays(7));

        return $data;
    }

    public function listMaintenance(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CctvMaintenanceRecord::where('tenant_id', $tenantId)->with(['camera', 'creator']);
        if (! empty($filters['camera_id'])) {
            $query->where('camera_id', $filters['camera_id']);
        }
        if (! empty($filters['maintenance_type'])) {
            $query->where('maintenance_type', $filters['maintenance_type']);
        }
        if (! empty($filters['from'])) {
            $query->where('performed_at', '>=', Carbon::parse($filters['from'])->toDateString());
        }
        if (! empty($filters['to'])) {
            $query->where('performed_at', '<=', Carbon::parse($filters['to'])->toDateString());
        }
        if (isset($filters['due_only']) && filter_var($filters['due_only'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNotNull('next_maintenance_at')->where('next_maintenance_at', '<=', today()->addDays(7)->toDateString());
        }

        return $query->orderByDesc('performed_at')->orderByDesc('created_at')->paginate($perPage)
            ->through(fn (CctvMaintenanceRecord $record) => $this->maintenancePayload($record));
    }

    public function createMaintenance(string $tenantId, string $cameraId, array $data, User $actor): array
    {
        $camera = $this->findCamera($tenantId, $cameraId);
        $type = $data['maintenance_type'] ?? 'inspection';
        $this->assertAllowed('maintenance_type', $type, array_keys(CctvMaintenanceRecord::MAINTENANCE_TYPES), 'maintenance type');
        $record = CctvMaintenanceRecord::create([
            'tenant_id' => $tenantId,
            'camera_id' => $camera->id,
            'maintenance_type' => $type,
            'description' => $data['description'] ?? null,
            'performed_at' => $data['performed_at'],
            'performed_by' => $data['performed_by'] ?? null,
            'cost' => $data['cost'] ?? null,
            'next_maintenance_at' => $data['next_maintenance_at'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        return $this->maintenancePayload($record->fresh(['camera', 'creator']));
    }

    public function findMaintenance(string $tenantId, string $id): CctvMaintenanceRecord
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $record = CctvMaintenanceRecord::where('tenant_id', $tenantId)->with(['camera', 'creator'])->find($id);
        if (! $record) {
            abort(404);
        }

        return $record;
    }

    public function updateMaintenance(string $tenantId, string $id, array $data): array
    {
        $record = $this->findMaintenance($tenantId, $id);
        $payload = [];
        if (array_key_exists('maintenance_type', $data)) {
            $this->assertAllowed('maintenance_type', $data['maintenance_type'], array_keys(CctvMaintenanceRecord::MAINTENANCE_TYPES), 'maintenance type');
            $payload['maintenance_type'] = $data['maintenance_type'];
        }
        foreach (['description', 'performed_at', 'performed_by', 'cost', 'next_maintenance_at', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        if (! empty($payload['performed_at']) && ! empty($payload['next_maintenance_at'])) {
            if (Carbon::parse($payload['next_maintenance_at'])->lt(Carbon::parse($payload['performed_at']))) {
                $this->fail('next_maintenance_at', 'Next maintenance date cannot be before the performed date.');
            }
        }
        $record->update($payload);

        return $this->maintenancePayload($record->fresh(['camera', 'creator']));
    }

    public function deleteMaintenance(string $tenantId, string $id): void
    {
        $this->findMaintenance($tenantId, $id)->delete();
    }

    // ===== Floor Maps =====

    public function floorMapPayload(CctvFloorMap $map): array
    {
        $data = $map->toArray();
        $data['cameras_count'] = $map->cameras_count ?? $map->cameras()->count();
        $data['blind_spots_count'] = $map->blind_spots_count ?? $map->blindSpots()->count();
        $data['open_blind_spots_count'] = $map->open_blind_spots_count ?? $map->blindSpots()->where('status', 'open')->count();

        return $data;
    }

    public function listFloorMaps(string $tenantId, array $filters = []): array
    {
        $query = CctvFloorMap::where('tenant_id', $tenantId)
            ->withCount(['cameras', 'blindSpots', 'blindSpots as open_blind_spots_count' => fn ($q) => $q->where('status', 'open')]);
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('name', 'ilike', $like)
                    ->orWhere('building', 'ilike', $like)
                    ->orWhere('floor', 'ilike', $like);
            });
        }
        if (isset($filters['is_active']) && $filters['is_active'] !== '' && $filters['is_active'] !== null) {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        return $query->orderBy('name')->get()->map(fn (CctvFloorMap $map) => $this->floorMapPayload($map))->all();
    }

    public function findFloorMap(string $tenantId, string $id): CctvFloorMap
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $map = CctvFloorMap::where('tenant_id', $tenantId)->find($id);
        if (! $map) {
            abort(404);
        }

        return $map;
    }

    public function createFloorMap(string $tenantId, array $data, User $actor): array
    {
        $map = CctvFloorMap::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'building' => $data['building'] ?? null,
            'floor' => $data['floor'] ?? null,
            'image_url' => $data['image_url'] ?? null,
            'map_width' => $data['map_width'] ?? null,
            'map_height' => $data['map_height'] ?? null,
            'notes' => $data['notes'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->floorMapPayload($map->fresh());
    }

    public function updateFloorMap(string $tenantId, string $id, array $data, User $actor): array
    {
        $map = $this->findFloorMap($tenantId, $id);
        $payload = [];
        foreach (['name', 'building', 'floor', 'image_url', 'map_width', 'map_height', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        if (array_key_exists('is_active', $data)) {
            $payload['is_active'] = (bool) $data['is_active'];
        }
        $payload['updated_by'] = $actor->id;
        $map->update($payload);

        return $this->floorMapPayload($map->fresh());
    }

    public function deleteFloorMap(string $tenantId, string $id): void
    {
        $this->findFloorMap($tenantId, $id)->delete();
    }

    public function floorMapView(string $tenantId, string $id): array
    {
        $map = $this->findFloorMap($tenantId, $id)->loadCount(['cameras', 'blindSpots']);
        $cameras = CctvCamera::where('tenant_id', $tenantId)
            ->where('floor_map_id', $map->id)
            ->with(['floorMap', 'schoolClass', 'schoolSection'])
            ->orderBy('name')
            ->get()
            ->map(fn (CctvCamera $camera) => $this->cameraPayload($camera, false))
            ->all();
        $blindSpots = CctvBlindSpot::where('tenant_id', $tenantId)
            ->where('floor_map_id', $map->id)
            ->with(['camera', 'identifier', 'resolver'])
            ->orderBy('created_at')
            ->get()
            ->map(fn (CctvBlindSpot $spot) => $this->blindSpotPayload($spot))
            ->all();

        return [
            'floor_map' => $this->floorMapPayload($map),
            'cameras' => $cameras,
            'blind_spots' => $blindSpots,
        ];
    }

    // ===== Blind Spots =====

    public function blindSpotPayload(CctvBlindSpot $spot): array
    {
        $spot->loadMissing(['floorMap', 'camera', 'identifier', 'resolver']);
        $data = $spot->toArray();
        $data['floor_map_name'] = $spot->floorMap?->name;
        $data['camera_name'] = $spot->camera?->name;
        $data['camera_code'] = $spot->camera?->camera_code;
        $data['identified_by_name'] = $this->userDisplayName($spot->identifier);
        $data['resolved_by_name'] = $this->userDisplayName($spot->resolver);
        $data['status_label'] = ucfirst((string) $spot->status);

        return $data;
    }

    public function listBlindSpots(string $tenantId, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $query = CctvBlindSpot::where('tenant_id', $tenantId)->with(['floorMap', 'camera', 'identifier', 'resolver']);
        foreach (['floor_map_id', 'camera_id', 'status'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('label', 'ilike', $like)->orWhere('description', 'ilike', $like);
            });
        }

        return $query->orderByDesc('created_at')->paginate($perPage)
            ->through(fn (CctvBlindSpot $spot) => $this->blindSpotPayload($spot));
    }

    public function findBlindSpot(string $tenantId, string $id): CctvBlindSpot
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $spot = CctvBlindSpot::where('tenant_id', $tenantId)->find($id);
        if (! $spot) {
            abort(404);
        }

        return $spot;
    }

    protected function resolveBlindSpotRefs(string $tenantId, array $data, ?CctvBlindSpot $existing = null): array
    {
        $floorMapId = array_key_exists('floor_map_id', $data) ? $data['floor_map_id'] : $existing?->floor_map_id;
        $cameraId = array_key_exists('camera_id', $data) ? $data['camera_id'] : $existing?->camera_id;
        if ($floorMapId !== null && $floorMapId !== '') {
            $this->resolveFloorMapId($tenantId, $floorMapId);
        } else {
            $floorMapId = null;
        }
        if ($cameraId !== null && $cameraId !== '') {
            if (! Str::isUuid($cameraId) || ! CctvCamera::where('tenant_id', $tenantId)->whereKey($cameraId)->exists()) {
                $this->fail('camera_id', 'Camera not found.');
            }
        } else {
            $cameraId = null;
        }

        return [$floorMapId, $cameraId];
    }

    public function createBlindSpot(string $tenantId, array $data, User $actor): array
    {
        [$floorMapId, $cameraId] = $this->resolveBlindSpotRefs($tenantId, $data);
        $status = $data['status'] ?? 'open';
        $this->assertAllowed('status', $status, CctvBlindSpot::STATUSES, 'blind spot status');
        $spot = CctvBlindSpot::create([
            'tenant_id' => $tenantId,
            'floor_map_id' => $floorMapId,
            'camera_id' => $cameraId,
            'label' => $data['label'],
            'description' => $data['description'] ?? null,
            'map_x' => $data['map_x'] ?? null,
            'map_y' => $data['map_y'] ?? null,
            'area_radius' => $data['area_radius'] ?? null,
            'status' => $status,
            'identified_by' => $actor->id,
            'resolved_by' => $status === 'resolved' ? $actor->id : null,
            'resolved_at' => $status === 'resolved' ? now() : null,
            'notes' => $data['notes'] ?? null,
        ]);

        return $this->blindSpotPayload($spot->fresh());
    }

    public function updateBlindSpot(string $tenantId, string $id, array $data, User $actor): array
    {
        $spot = $this->findBlindSpot($tenantId, $id);
        $payload = [];
        [$floorMapId, $cameraId] = $this->resolveBlindSpotRefs($tenantId, $data, $spot);
        if (array_key_exists('floor_map_id', $data)) {
            $payload['floor_map_id'] = $floorMapId;
        }
        if (array_key_exists('camera_id', $data)) {
            $payload['camera_id'] = $cameraId;
        }
        foreach (['label', 'description', 'map_x', 'map_y', 'area_radius', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        if (array_key_exists('status', $data)) {
            $this->assertAllowed('status', $data['status'], CctvBlindSpot::STATUSES, 'blind spot status');
            $payload['status'] = $data['status'];
            if ($data['status'] === 'resolved') {
                $payload['resolved_by'] = $actor->id;
                $payload['resolved_at'] = $spot->resolved_at ?? now();
            } else {
                $payload['resolved_by'] = null;
                $payload['resolved_at'] = null;
            }
        }
        $spot->update($payload);

        return $this->blindSpotPayload($spot->fresh());
    }

    public function deleteBlindSpot(string $tenantId, string $id): void
    {
        $this->findBlindSpot($tenantId, $id)->delete();
    }

    // ===== Camera Permissions =====

    public function permissionPayload(CctvCameraPermission $permission): array
    {
        $permission->loadMissing(['camera', 'user']);
        $data = $permission->toArray();
        $data['camera_name'] = $permission->camera?->name;
        $data['camera_code'] = $permission->camera?->camera_code;
        $data['user_name'] = $this->userDisplayName($permission->user);
        $data['user_email'] = $permission->user?->email;
        $data['scope'] = $permission->camera_id ? 'camera' : 'global';
        $data['target_type'] = $permission->user_id ? 'user' : 'role';

        return $data;
    }

    public function listPermissions(string $tenantId, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $query = CctvCameraPermission::where('tenant_id', $tenantId)->with(['camera', 'user']);
        if (array_key_exists('camera_id', $filters) && $filters['camera_id'] === 'global') {
            $query->whereNull('camera_id');
        } elseif (! empty($filters['camera_id'])) {
            $query->where('camera_id', $filters['camera_id']);
        }
        if (! empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }
        if (! empty($filters['role_slug'])) {
            $query->where('role_slug', $filters['role_slug']);
        }

        return $query->orderByDesc('created_at')->paginate($perPage)
            ->through(fn (CctvCameraPermission $permission) => $this->permissionPayload($permission));
    }

    public function findPermission(string $tenantId, string $id): CctvCameraPermission
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $permission = CctvCameraPermission::where('tenant_id', $tenantId)->find($id);
        if (! $permission) {
            abort(404);
        }

        return $permission;
    }

    protected function resolvePermissionTarget(string $tenantId, array $data, ?CctvCameraPermission $existing = null): array
    {
        $cameraId = array_key_exists('camera_id', $data) ? $data['camera_id'] : $existing?->camera_id;
        $userId = array_key_exists('user_id', $data) ? $data['user_id'] : $existing?->user_id;
        $roleSlug = array_key_exists('role_slug', $data) ? $data['role_slug'] : $existing?->role_slug;

        if ($cameraId !== null && $cameraId !== '') {
            if (! Str::isUuid($cameraId) || ! CctvCamera::where('tenant_id', $tenantId)->whereKey($cameraId)->exists()) {
                $this->fail('camera_id', 'Camera not found.');
            }
        } else {
            $cameraId = null;
        }
        if ($userId !== null && $userId !== '') {
            if (! Str::isUuid($userId) || ! User::where('tenant_id', $tenantId)->whereKey($userId)->exists()) {
                $this->fail('user_id', 'User not found.');
            }
        } else {
            $userId = null;
        }
        $roleSlug = ($roleSlug !== null && trim((string) $roleSlug) !== '') ? trim((string) $roleSlug) : null;
        if (! $userId && ! $roleSlug) {
            $this->fail('user_id', 'Either user_id or role_slug is required.');
        }

        return [$cameraId, $userId, $roleSlug];
    }

    public function createPermission(string $tenantId, array $data, User $actor): array
    {
        [$cameraId, $userId, $roleSlug] = $this->resolvePermissionTarget($tenantId, $data);
        $duplicateQuery = CctvCameraPermission::where('tenant_id', $tenantId);
        $cameraId ? $duplicateQuery->where('camera_id', $cameraId) : $duplicateQuery->whereNull('camera_id');
        $userId ? $duplicateQuery->where('user_id', $userId) : $duplicateQuery->whereNull('user_id');
        $roleSlug !== null ? $duplicateQuery->where('role_slug', $roleSlug) : $duplicateQuery->whereNull('role_slug');
        if ($duplicateQuery->exists()) {
            $this->fail('permission', 'A matching permission already exists. Update the existing permission instead.');
        }

        $permission = CctvCameraPermission::create([
            'tenant_id' => $tenantId,
            'camera_id' => $cameraId,
            'role_slug' => $roleSlug,
            'user_id' => $userId,
            'can_view' => array_key_exists('can_view', $data) ? (bool) $data['can_view'] : true,
            'can_control_ptz' => (bool) ($data['can_control_ptz'] ?? false),
            'can_export_clip' => (bool) ($data['can_export_clip'] ?? false),
            'can_share_clip' => (bool) ($data['can_share_clip'] ?? false),
            'notes' => $data['notes'] ?? null,
            'granted_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->permissionPayload($permission->fresh());
    }

    public function updatePermission(string $tenantId, string $id, array $data, User $actor): array
    {
        $permission = $this->findPermission($tenantId, $id);
        $payload = [];
        foreach (['can_view', 'can_control_ptz', 'can_export_clip', 'can_share_clip'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $payload[$flag] = (bool) $data[$flag];
            }
        }
        if (array_key_exists('notes', $data)) {
            $payload['notes'] = $data['notes'];
        }
        $payload['updated_by'] = $actor->id;
        $permission->update($payload);

        return $this->permissionPayload($permission->fresh());
    }

    public function deletePermission(string $tenantId, string $id): void
    {
        $this->findPermission($tenantId, $id)->delete();
    }

    // ===== Access Logs (Session Logging) =====

    public function accessLogPayload($log): array
    {
        $data = $log->toArray();
        $data['camera_name'] = $log->camera?->name;
        $data['camera_code'] = $log->camera?->camera_code;
        $data['incident_code'] = $log->incident?->incident_code;
        $data['permitted_label'] = $log->permitted ? 'Permitted' : 'Denied';
        $data['action_label'] = ucwords(str_replace('_', ' ', (string) $log->action));

        return $data;
    }

    public function listAccessLogs(string $tenantId, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $query = CctvAccessLog::where('tenant_id', $tenantId)->with(['camera', 'user', 'incident']);
        foreach (['camera_id', 'user_id', 'action', 'incident_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['permitted']) && $filters['permitted'] !== '' && $filters['permitted'] !== null) {
            $query->where('permitted', filter_var($filters['permitted'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['from'])) {
            $query->where('accessed_at', '>=', Carbon::parse($filters['from']));
        }
        if (! empty($filters['to'])) {
            $query->where('accessed_at', '<=', Carbon::parse($filters['to']));
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('user_name', 'ilike', $like)
                    ->orWhere('role_slug', 'ilike', $like)
                    ->orWhere('action', 'ilike', $like);
            });
        }

        return $query->orderByDesc('accessed_at')->paginate($perPage)
            ->through(fn (CctvAccessLog $log) => $this->accessLogPayload($log));
    }

    // ===== Live Feed Dashboard =====

    public function liveDashboard(User $user): array
    {
        $query = CctvCamera::where('tenant_id', $user->tenant_id)
            ->where('is_active', true)
            ->with(['floorMap', 'schoolClass', 'schoolSection']);
        $this->applyViewerScope($query, $user);
        $cameras = $query->orderBy('name')->get();
        $category = $this->cctvUserCategory($user);

        $rows = [];
        $online = 0;
        $offline = 0;
        foreach ($cameras as $camera) {
            $access = $this->cctvAccessFor($user, $camera);
            $payload = $this->cameraPayload($camera, false);
            $payload['can_view'] = $access['can_view'];
            $payload['can_control_ptz'] = $access['can_control_ptz'];
            $payload['can_export_clip'] = $access['can_export_clip'];
            $payload['can_share_clip'] = $access['can_share_clip'];
            $payload['is_ptz'] = $camera->camera_type === 'ptz';
            $rows[] = $payload;
            if ($camera->status === 'online') {
                $online++;
            } elseif ($camera->status === 'offline') {
                $offline++;
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'scope' => $category,
            'total_cameras' => count($rows),
            'online' => $online,
            'offline' => $offline,
            'cameras' => $rows,
        ];
    }

    public function liveFeed(User $user, string $cameraId): array
    {
        $camera = $this->findCamera($user->tenant_id, $cameraId, ['floorMap', 'schoolClass', 'schoolSection']);
        $access = $this->cctvAccessFor($user, $camera);
        if (! $access['can_view']) {
            $this->logCctvAccess($user, $camera, 'live_feed', false, $access['reason']);
            $this->fail('camera', 'You do not have permission to view this camera live feed.');
        }
        $this->logCctvAccess($user, $camera, 'live_feed', true, $access['reason']);

        $streamUrl = $camera->rtsp_url ?: $camera->ip_address;
        $protocol = $camera->rtsp_url ? 'rtsp' : ($camera->ip_address ? 'ip' : null);

        return [
            'camera' => $this->cameraPayload($camera, true),
            'feed' => [
                'stream_url' => $streamUrl,
                'protocol' => $protocol,
                'camera_type' => $camera->camera_type,
                'resolution' => $camera->resolution,
                'environment' => $camera->environment,
                'is_ptz' => $camera->camera_type === 'ptz',
                'has_credentials' => $this->cameraHasCredentials($camera),
                'access' => [
                    'can_view' => $access['can_view'],
                    'can_control_ptz' => $access['can_control_ptz'],
                    'can_export_clip' => $access['can_export_clip'],
                    'can_share_clip' => $access['can_share_clip'],
                ],
            ],
            'access' => $access,
            'logged_at' => now()->toIso8601String(),
        ];
    }

    // ===== PTZ Control / Presets / Patrols =====

    protected function ensurePtzCamera(CctvCamera $camera): void
    {
        if ($camera->camera_type !== 'ptz') {
            $this->fail('camera', 'PTZ actions are only supported for PTZ cameras.');
        }
    }

    public function presetPayload(CctvPtzPreset $preset, ?CctvCamera $camera = null): array
    {
        $camera = $camera ?? $preset->camera;
        $data = $preset->toArray();
        $data['camera_name'] = $camera?->name;
        $data['camera_code'] = $camera?->camera_code;

        return $data;
    }

    public function listPresets(string $tenantId, string $cameraId): array
    {
        $camera = $this->findCamera($tenantId, $cameraId);
        $this->ensurePtzCamera($camera);

        return CctvPtzPreset::where('tenant_id', $tenantId)
            ->where('camera_id', $camera->id)
            ->orderBy('preset_number')
            ->orderBy('name')
            ->get()
            ->map(fn (CctvPtzPreset $preset) => $this->presetPayload($preset, $camera))
            ->all();
    }

    public function createPreset(string $tenantId, string $cameraId, array $data, User $actor): array
    {
        $camera = $this->findCamera($tenantId, $cameraId);
        $this->ensurePtzCamera($camera);
        $presetNumber = isset($data['preset_number']) && $data['preset_number'] !== '' ? (int) $data['preset_number'] : null;
        if ($presetNumber !== null && ($presetNumber < 1 || $presetNumber > 255)) {
            $this->fail('preset_number', 'Preset number must be between 1 and 255.');
        }
        if ($presetNumber !== null && CctvPtzPreset::where('tenant_id', $tenantId)->where('camera_id', $camera->id)->where('preset_number', $presetNumber)->exists()) {
            $this->fail('preset_number', 'This preset number is already used for this camera.');
        }
        $preset = CctvPtzPreset::create([
            'tenant_id' => $tenantId,
            'camera_id' => $camera->id,
            'name' => $data['name'],
            'preset_number' => $presetNumber,
            'pan' => $data['pan'] ?? null,
            'tilt' => $data['tilt'] ?? null,
            'zoom' => $data['zoom'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        return $this->presetPayload($preset->fresh(), $camera);
    }

    public function findPreset(string $tenantId, string $cameraId, string $presetId): CctvPtzPreset
    {
        if (! Str::isUuid($presetId)) {
            abort(404);
        }
        $preset = CctvPtzPreset::where('tenant_id', $tenantId)
            ->where('camera_id', $cameraId)
            ->find($presetId);
        if (! $preset) {
            abort(404);
        }

        return $preset;
    }

    public function updatePreset(string $tenantId, string $cameraId, string $presetId, array $data): array
    {
        $camera = $this->findCamera($tenantId, $cameraId);
        $preset = $this->findPreset($tenantId, $camera->id, $presetId);
        $payload = [];
        if (array_key_exists('name', $data)) {
            $payload['name'] = $data['name'];
        }
        if (array_key_exists('preset_number', $data)) {
            $presetNumber = ($data['preset_number'] !== null && $data['preset_number'] !== '') ? (int) $data['preset_number'] : null;
            if ($presetNumber !== null && ($presetNumber < 1 || $presetNumber > 255)) {
                $this->fail('preset_number', 'Preset number must be between 1 and 255.');
            }
            if ($presetNumber !== null && CctvPtzPreset::where('tenant_id', $tenantId)
                ->where('camera_id', $camera->id)
                ->where('preset_number', $presetNumber)
                ->where('id', '!=', $preset->id)
                ->exists()) {
                $this->fail('preset_number', 'This preset number is already used for this camera.');
            }
            $payload['preset_number'] = $presetNumber;
        }
        foreach (['pan', 'tilt', 'zoom', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        $preset->update($payload);

        return $this->presetPayload($preset->fresh(), $camera);
    }

    public function deletePreset(string $tenantId, string $cameraId, string $presetId): void
    {
        $camera = $this->findCamera($tenantId, $cameraId);
        $this->findPreset($tenantId, $camera->id, $presetId)->delete();
    }

    public function patrolPayload(CctvPtzPatrol $patrol, ?CctvCamera $camera = null): array
    {
        $camera = $camera ?? $patrol->camera;
        $data = $patrol->toArray();
        $data['camera_name'] = $camera?->name;
        $data['camera_code'] = $camera?->camera_code;
        $presets = CctvPtzPreset::where('tenant_id', $patrol->tenant_id)
            ->where('camera_id', $patrol->camera_id)
            ->get()
            ->keyBy('id');
        $steps = collect($patrol->steps ?? [])->map(function ($step) use ($presets) {
            $step = is_array($step) ? $step : [];
            $preset = ! empty($step['preset_id']) ? $presets->get($step['preset_id']) : null;
            $step['preset_name'] = $preset?->name;
            $step['preset_number'] = $preset?->preset_number;

            return $step;
        })->values()->all();
        $data['steps'] = $steps;

        return $data;
    }

    public function listPatrols(string $tenantId, string $cameraId): array
    {
        $camera = $this->findCamera($tenantId, $cameraId);
        $this->ensurePtzCamera($camera);

        return CctvPtzPatrol::where('tenant_id', $tenantId)
            ->where('camera_id', $camera->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (CctvPtzPatrol $patrol) => $this->patrolPayload($patrol, $camera))
            ->all();
    }

    protected function normalizePatrolSteps(string $tenantId, string $cameraId, $steps): array
    {
        if ($steps === null) {
            return [];
        }
        if (! is_array($steps)) {
            $this->fail('steps', 'Patrol steps must be a list.');
        }
        $out = [];
        foreach (array_values($steps) as $index => $step) {
            if (! is_array($step)) {
                $this->fail('steps.'.$index, 'Each patrol step must be an object.');
            }
            $presetId = $step['preset_id'] ?? null;
            if ($presetId !== null && $presetId !== '') {
                if (! Str::isUuid($presetId) || ! CctvPtzPreset::where('tenant_id', $tenantId)->where('camera_id', $cameraId)->whereKey($presetId)->exists()) {
                    $this->fail('steps.'.$index.'.preset_id', 'Preset not found for this camera.');
                }
            } else {
                $presetId = null;
            }
            $out[] = [
                'order' => (int) ($step['order'] ?? $index + 1),
                'preset_id' => $presetId,
                'pan' => $step['pan'] ?? null,
                'tilt' => $step['tilt'] ?? null,
                'zoom' => $step['zoom'] ?? null,
                'duration_seconds' => isset($step['duration_seconds']) ? max(1, (int) $step['duration_seconds']) : null,
            ];
        }

        return $out;
    }

    public function createPatrol(string $tenantId, string $cameraId, array $data, User $actor): array
    {
        $camera = $this->findCamera($tenantId, $cameraId);
        $this->ensurePtzCamera($camera);
        $steps = $this->normalizePatrolSteps($tenantId, $camera->id, $data['steps'] ?? []);
        $interval = (int) ($data['interval_seconds'] ?? 30);
        if ($interval < 5 || $interval > 3600) {
            $this->fail('interval_seconds', 'Interval must be between 5 and 3600 seconds.');
        }
        $patrol = CctvPtzPatrol::create([
            'tenant_id' => $tenantId,
            'camera_id' => $camera->id,
            'name' => $data['name'],
            'steps' => $steps,
            'interval_seconds' => $interval,
            'is_active' => (bool) ($data['is_active'] ?? false),
            'last_started_at' => ! empty($data['is_active']) ? now() : null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->patrolPayload($patrol->fresh(), $camera);
    }

    public function findPatrol(string $tenantId, string $cameraId, string $patrolId): CctvPtzPatrol
    {
        if (! Str::isUuid($patrolId)) {
            abort(404);
        }
        $patrol = CctvPtzPatrol::where('tenant_id', $tenantId)
            ->where('camera_id', $cameraId)
            ->find($patrolId);
        if (! $patrol) {
            abort(404);
        }

        return $patrol;
    }

    public function updatePatrol(string $tenantId, string $cameraId, string $patrolId, array $data, User $actor): array
    {
        $camera = $this->findCamera($tenantId, $cameraId);
        $patrol = $this->findPatrol($tenantId, $camera->id, $patrolId);
        $payload = ['updated_by' => $actor->id];
        if (array_key_exists('name', $data)) {
            $payload['name'] = $data['name'];
        }
        if (array_key_exists('steps', $data)) {
            $payload['steps'] = $this->normalizePatrolSteps($tenantId, $camera->id, $data['steps']);
        }
        if (array_key_exists('interval_seconds', $data)) {
            $interval = (int) $data['interval_seconds'];
            if ($interval < 5 || $interval > 3600) {
                $this->fail('interval_seconds', 'Interval must be between 5 and 3600 seconds.');
            }
            $payload['interval_seconds'] = $interval;
        }
        if (array_key_exists('is_active', $data)) {
            $payload['is_active'] = (bool) $data['is_active'];
            if ($data['is_active'] && ! $patrol->is_active) {
                $payload['last_started_at'] = now();
                CctvPtzPatrol::where('tenant_id', $tenantId)
                    ->where('camera_id', $camera->id)
                    ->where('id', '!=', $patrol->id)
                    ->where('is_active', true)
                    ->update(['is_active' => false, 'last_stopped_at' => now(), 'updated_by' => $actor->id]);
            } elseif (! $data['is_active'] && $patrol->is_active) {
                $payload['last_stopped_at'] = now();
            }
        }
        if (array_key_exists('notes', $data)) {
            $payload['notes'] = $data['notes'];
        }
        $patrol->update($payload);

        return $this->patrolPayload($patrol->fresh(), $camera);
    }

    public function deletePatrol(string $tenantId, string $cameraId, string $patrolId): void
    {
        $camera = $this->findCamera($tenantId, $cameraId);
        $this->findPatrol($tenantId, $camera->id, $patrolId)->delete();
    }

    public function ptzControl(User $actor, string $cameraId, array $data): array
    {
        $camera = $this->findCamera($actor->tenant_id, $cameraId);
        $access = $this->cctvAccessFor($actor, $camera);
        $action = $data['action'] ?? null;
        if (! $action || ! in_array($action, self::PTZ_ACTIONS, true)) {
            $this->fail('action', 'Invalid PTZ action.');
        }
        if (! $access['can_control_ptz']) {
            $this->logCctvAccess($actor, $camera, 'ptz_control', false, $access['reason']);
            $this->fail('camera', 'You do not have permission to control this camera.');
        }
        $this->ensurePtzCamera($camera);

        $command = [
            'camera_id' => $camera->id,
            'camera_code' => $camera->camera_code,
            'camera_name' => $camera->name,
            'action' => $action,
            'speed' => isset($data['speed']) ? max(1, min(100, (int) $data['speed'])) : 50,
            'pan' => $data['pan'] ?? null,
            'tilt' => $data['tilt'] ?? null,
            'zoom' => $data['zoom'] ?? null,
            'status' => 'accepted',
            'issued_at' => now()->toIso8601String(),
            'issued_by' => $actor->id,
        ];

        if ($action === 'go_preset') {
            $presetId = $data['preset_id'] ?? null;
            if (! $presetId || ! Str::isUuid($presetId)) {
                $this->fail('preset_id', 'A valid preset is required for go_preset.');
            }
            $preset = $this->findPreset($actor->tenant_id, $camera->id, $presetId);
            $command['preset'] = $this->presetPayload($preset, $camera);
        } elseif (in_array($action, ['start_patrol', 'stop_patrol'], true)) {
            $patrolId = $data['patrol_id'] ?? null;
            if (! $patrolId || ! Str::isUuid($patrolId)) {
                $this->fail('patrol_id', 'A valid patrol is required for '.$action.'.');
            }
            $patrol = $this->findPatrol($actor->tenant_id, $camera->id, $patrolId);
            if ($action === 'start_patrol') {
                CctvPtzPatrol::where('tenant_id', $actor->tenant_id)
                    ->where('camera_id', $camera->id)
                    ->where('id', '!=', $patrol->id)
                    ->where('is_active', true)
                    ->update(['is_active' => false, 'last_stopped_at' => now(), 'updated_by' => $actor->id]);
                $patrol->update(['is_active' => true, 'last_started_at' => now(), 'updated_by' => $actor->id]);
            } else {
                $patrol->update(['is_active' => false, 'last_stopped_at' => now(), 'updated_by' => $actor->id]);
            }
            $command['patrol'] = $this->patrolPayload($patrol->fresh(), $camera);
        }

        $this->logCctvAccess($actor, $camera, 'ptz_control', true, 'ptz_'.$action);

        return [
            'command' => $command,
            'access' => $access,
            'camera' => $this->cameraPayload($camera, false),
        ];
    }

    // ===== Live Feed Layouts =====

    public function layoutPayload(CctvLayout $layout): array
    {
        $cameraIds = collect($layout->camera_slots ?? [])
            ->map(fn ($slot) => is_array($slot) ? ($slot['camera_id'] ?? null) : null)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $cameras = $cameraIds
            ? CctvCamera::where('tenant_id', $layout->tenant_id)->whereIn('id', $cameraIds)->get()->keyBy('id')
            : collect();
        $slots = collect($layout->camera_slots ?? [])->map(function ($slot) use ($cameras) {
            $slot = is_array($slot) ? $slot : [];
            $camera = ! empty($slot['camera_id']) ? $cameras->get($slot['camera_id']) : null;

            return [
                'slot' => $slot['slot'] ?? null,
                'row' => $slot['row'] ?? null,
                'col' => $slot['col'] ?? null,
                'camera_id' => $slot['camera_id'] ?? null,
                'camera_name' => $camera?->name,
                'camera_code' => $camera?->camera_code,
                'camera_status' => $camera?->status,
                'location_type' => $camera?->location_type,
            ];
        })->values()->all();

        $data = $layout->toArray();
        $data['camera_slots'] = $slots;
        $data['user_name'] = $this->userDisplayName($layout->user);
        $data['layout_type_label'] = $layout->layout_type === 'custom'
            ? 'Custom Layout'
            : str_replace('x', '×', (string) $layout->layout_type);
        $data['grid_label'] = $layout->grid_rows.'×'.$layout->grid_cols;

        return $data;
    }

    public function listLayouts(User $user): array
    {
        return CctvLayout::where('tenant_id', $user->tenant_id)
            ->where(function ($query) use ($user) {
                $query->where('user_id', $user->id)->orWhere('is_shared', true);
            })
            ->with('user')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(fn (CctvLayout $layout) => $this->layoutPayload($layout))
            ->all();
    }

    public function findLayoutForWrite(User $user, string $id): CctvLayout
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $layout = CctvLayout::where('tenant_id', $user->tenant_id)->find($id);
        if (! $layout) {
            abort(404);
        }
        $isAdmin = $this->cctvUserCategory($user) === 'admin';
        if (! $isAdmin && $layout->user_id !== $user->id) {
            abort(403, 'You can only modify your own layouts.');
        }

        return $layout;
    }

    protected function resolveLayoutGrid(array $data, ?CctvLayout $existing = null): array
    {
        $type = $data['layout_type'] ?? $existing?->layout_type ?? '2x2';
        $this->assertAllowed('layout_type', $type, CctvLayout::LAYOUT_TYPES, 'layout type');
        if (isset(CctvLayout::GRIDS[$type])) {
            return [$type, CctvLayout::GRIDS[$type]['rows'], CctvLayout::GRIDS[$type]['cols']];
        }
        $rows = (int) ($data['grid_rows'] ?? $existing?->grid_rows ?? 2);
        $cols = (int) ($data['grid_cols'] ?? $existing?->grid_cols ?? 2);
        if ($rows < 1 || $rows > 6 || $cols < 1 || $cols > 6) {
            $this->fail('grid_rows', 'Custom layout grid rows and columns must be between 1 and 6.');
        }

        return ['custom', $rows, $cols];
    }

    protected function normalizeLayoutSlots(string $tenantId, array $slots, int $rows, int $cols): array
    {
        $out = [];
        foreach (array_values($slots) as $index => $slot) {
            if (! is_array($slot)) {
                $this->fail('camera_slots.'.$index, 'Each layout slot must be an object.');
            }
            $row = isset($slot['row']) && $slot['row'] !== '' ? (int) $slot['row'] : null;
            $col = isset($slot['col']) && $slot['col'] !== '' ? (int) $slot['col'] : null;
            if ($row !== null && ($row < 0 || $row > $rows)) {
                $this->fail('camera_slots.'.$index.'.row', 'Slot row is outside the layout grid.');
            }
            if ($col !== null && ($col < 0 || $col > $cols)) {
                $this->fail('camera_slots.'.$index.'.col', 'Slot column is outside the layout grid.');
            }
            $cameraId = $slot['camera_id'] ?? null;
            if ($cameraId !== null && $cameraId !== '') {
                if (! Str::isUuid($cameraId) || ! CctvCamera::where('tenant_id', $tenantId)->whereKey($cameraId)->exists()) {
                    $this->fail('camera_slots.'.$index.'.camera_id', 'Camera not found.');
                }
            } else {
                $cameraId = null;
            }
            $out[] = [
                'slot' => isset($slot['slot']) && $slot['slot'] !== '' ? (int) $slot['slot'] : $index + 1,
                'row' => $row,
                'col' => $col,
                'camera_id' => $cameraId,
            ];
        }

        return $out;
    }

    public function createLayout(User $actor, array $data): array
    {
        [$type, $rows, $cols] = $this->resolveLayoutGrid($data);
        $slots = array_key_exists('camera_slots', $data) && is_array($data['camera_slots'])
            ? $this->normalizeLayoutSlots($actor->tenant_id, $data['camera_slots'], $rows, $cols)
            : [];
        $rotation = (int) ($data['rotation_seconds'] ?? 10);
        if ($rotation < 5 || $rotation > 3600) {
            $this->fail('rotation_seconds', 'Rotation interval must be between 5 and 3600 seconds.');
        }
        $isDefault = (bool) ($data['is_default'] ?? false);
        if ($isDefault) {
            CctvLayout::where('tenant_id', $actor->tenant_id)->where('user_id', $actor->id)->update(['is_default' => false]);
        }
        $layout = CctvLayout::create([
            'tenant_id' => $actor->tenant_id,
            'user_id' => $actor->id,
            'name' => $data['name'],
            'layout_type' => $type,
            'grid_rows' => $rows,
            'grid_cols' => $cols,
            'camera_slots' => $slots,
            'auto_rotation' => (bool) ($data['auto_rotation'] ?? false),
            'rotation_seconds' => $rotation,
            'fullscreen_default' => (bool) ($data['fullscreen_default'] ?? false),
            'is_default' => $isDefault,
            'is_shared' => (bool) ($data['is_shared'] ?? false),
        ]);

        return $this->layoutPayload($layout->fresh('user'));
    }

    public function updateLayout(User $actor, string $id, array $data): array
    {
        $layout = $this->findLayoutForWrite($actor, $id);
        $payload = [];
        if (array_key_exists('name', $data)) {
            $payload['name'] = $data['name'];
        }
        if (array_key_exists('layout_type', $data) || array_key_exists('grid_rows', $data) || array_key_exists('grid_cols', $data)) {
            [$type, $rows, $cols] = $this->resolveLayoutGrid($data, $layout);
            $payload['layout_type'] = $type;
            $payload['grid_rows'] = $rows;
            $payload['grid_cols'] = $cols;
            if (array_key_exists('camera_slots', $data) && is_array($data['camera_slots'])) {
                $payload['camera_slots'] = $this->normalizeLayoutSlots($actor->tenant_id, $data['camera_slots'], $rows, $cols);
            }
        } elseif (array_key_exists('camera_slots', $data) && is_array($data['camera_slots'])) {
            $payload['camera_slots'] = $this->normalizeLayoutSlots($actor->tenant_id, $data['camera_slots'], (int) $layout->grid_rows, (int) $layout->grid_cols);
        }
        if (array_key_exists('auto_rotation', $data)) {
            $payload['auto_rotation'] = (bool) $data['auto_rotation'];
        }
        if (array_key_exists('rotation_seconds', $data)) {
            $rotation = (int) $data['rotation_seconds'];
            if ($rotation < 5 || $rotation > 3600) {
                $this->fail('rotation_seconds', 'Rotation interval must be between 5 and 3600 seconds.');
            }
            $payload['rotation_seconds'] = $rotation;
        }
        if (array_key_exists('fullscreen_default', $data)) {
            $payload['fullscreen_default'] = (bool) $data['fullscreen_default'];
        }
        if (array_key_exists('is_shared', $data)) {
            $payload['is_shared'] = (bool) $data['is_shared'];
        }
        if (array_key_exists('is_default', $data)) {
            $isDefault = (bool) $data['is_default'];
            $payload['is_default'] = $isDefault;
            if ($isDefault) {
                CctvLayout::where('tenant_id', $actor->tenant_id)
                    ->where('user_id', $layout->user_id)
                    ->where('id', '!=', $layout->id)
                    ->update(['is_default' => false]);
            }
        }
        $layout->update($payload);

        return $this->layoutPayload($layout->fresh('user'));
    }

    public function deleteLayout(User $actor, string $id): void
    {
        $this->findLayoutForWrite($actor, $id)->delete();
    }
}
