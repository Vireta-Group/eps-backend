<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\CctvRecording;
use App\Models\CctvRecordingSchedule;
use App\Models\CctvRecordingSetting;
use App\Models\CctvSetting;
use App\Models\User;
use App\Services\Security\CctvRecordingService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'CCTV recording management: storage capacity/retention settings, low storage and storage full alerts, per-camera recording schedules (continuous/school hours/night mode/custom/motion/event), per-camera quality/fps/compression/night vision, recording inventory with preserve tag, manual delete and storage overview.', weight: 116)]
class CctvRecordingController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected CctvRecordingService $recordings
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

    // ===== Recording & Storage Settings =====

    public function settingsShow(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view CCTV recording settings.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->recordings->settings($request->user()->tenant_id),
        ]);
    }

    public function settingsUpdate(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update CCTV recording settings.', 403);
        }

        $validated = $request->validate([
            'storage_total_gb' => ['sometimes', 'nullable', 'numeric', 'min:0.0001'],
            'storage_used_gb' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'retention_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'low_storage_threshold_percent' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'storage_full_action' => ['sometimes', 'required', Rule::in(CctvSetting::STORAGE_FULL_ACTIONS)],
            'cloud_enabled' => ['sometimes', 'boolean'],
            'cloud_storage_total_gb' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'cloud_storage_used_gb' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'heartbeat_timeout_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
            'auto_quality_detection' => ['sometimes', 'boolean'],
            'offline_alert_enabled' => ['sometimes', 'boolean'],
            'default_quality' => ['sometimes', 'required', Rule::in(array_keys(CctvRecordingSetting::QUALITIES))],
            'default_fps' => ['sometimes', 'nullable', 'integer', Rule::in(CctvSetting::FPS_OPTIONS)],
            'default_compression' => ['sometimes', 'required', Rule::in(CctvSetting::COMPRESSIONS)],
            'night_vision_auto' => ['sometimes', 'boolean'],
        ]);

        try {
            $data = $this->recordings->updateSettings($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'CCTV recording settings updated.',
        ]);
    }

    public function storageOverview(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view CCTV storage status.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->recordings->storageOverview($request->user()->tenant_id),
        ]);
    }

    // ===== Recording Schedules =====

    public function schedulesIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view recording schedules.', 403);
        }

        $validated = $request->validate([
            'camera_id' => ['nullable', 'uuid'],
            'recording_type' => ['nullable', Rule::in(array_keys(CctvRecordingSchedule::RECORDING_TYPES))],
            'schedule_mode' => ['nullable', Rule::in(array_keys(CctvRecordingSchedule::SCHEDULE_MODES))],
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 50);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->recordings->listSchedules($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function schedulesStore(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to create recording schedules.', 403);
        }

        $validated = $request->validate([
            'camera_id' => ['required', 'uuid'],
            'name' => ['nullable', 'string', 'max:150'],
            'recording_type' => ['nullable', Rule::in(array_keys(CctvRecordingSchedule::RECORDING_TYPES))],
            'schedule_mode' => ['nullable', Rule::in(array_keys(CctvRecordingSchedule::SCHEDULE_MODES))],
            'start_time' => ['nullable', 'string', 'regex:/^([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'end_time' => ['nullable', 'string', 'regex:/^([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'custom_days' => ['nullable', 'array'],
            'custom_days.*' => [Rule::in(CctvRecordingSchedule::DAYS)],
            'event_types' => ['nullable', 'array'],
            'event_types.*' => ['string', 'max:100'],
            'notes' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $data = $this->recordings->createSchedule($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Recording schedule created.',
        ], 201);
    }

    public function schedulesUpdate(Request $request, string $schedule): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update recording schedules.', 403);
        }

        $validated = $request->validate([
            'camera_id' => ['sometimes', 'required', 'uuid'],
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'recording_type' => ['sometimes', 'required', Rule::in(array_keys(CctvRecordingSchedule::RECORDING_TYPES))],
            'schedule_mode' => ['sometimes', 'nullable', Rule::in(array_keys(CctvRecordingSchedule::SCHEDULE_MODES))],
            'start_time' => ['sometimes', 'nullable', 'string', 'regex:/^([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'end_time' => ['sometimes', 'nullable', 'string', 'regex:/^([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'custom_days' => ['sometimes', 'nullable', 'array'],
            'custom_days.*' => [Rule::in(CctvRecordingSchedule::DAYS)],
            'event_types' => ['sometimes', 'nullable', 'array'],
            'event_types.*' => ['string', 'max:100'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $data = $this->recordings->updateSchedule($request->user()->tenant_id, $schedule, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Recording schedule updated.',
        ]);
    }

    public function schedulesDestroy(Request $request, string $schedule): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete recording schedules.', 403);
        }

        $this->recordings->deleteSchedule($request->user()->tenant_id, $schedule);

        return response()->json([
            'status' => 'success',
            'message' => 'Recording schedule deleted.',
        ]);
    }

    // ===== Recording Quality =====

    public function cameraQualityShow(Request $request, string $camera): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view camera recording quality.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->recordings->cameraQuality($request->user()->tenant_id, $camera),
        ]);
    }

    public function cameraQualityUpdate(Request $request, string $camera): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update camera recording quality.', 403);
        }

        $validated = $request->validate([
            'quality' => ['sometimes', 'required', Rule::in(array_keys(CctvRecordingSetting::QUALITIES))],
            'fps' => ['sometimes', 'nullable', 'integer', Rule::in(CctvRecordingSetting::FPS_OPTIONS)],
            'compression' => ['sometimes', 'required', Rule::in(CctvRecordingSetting::COMPRESSIONS)],
            'night_vision_auto' => ['sometimes', 'boolean'],
        ]);

        try {
            $data = $this->recordings->updateCameraQuality($request->user()->tenant_id, $camera, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Camera recording quality updated.',
        ]);
    }

    // ===== Recordings =====

    public function recordingsIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view CCTV recordings.', 403);
        }

        $validated = $request->validate([
            'camera_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(CctvRecording::STATUSES)],
            'storage_type' => ['nullable', Rule::in(CctvRecording::STORAGE_TYPES)],
            'is_preserved' => ['nullable', 'boolean'],
            'include_deleted' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->recordings->listRecordings($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function recordingsStore(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to register CCTV recordings.', 403);
        }

        $validated = $request->validate([
            'camera_id' => ['required', 'uuid'],
            'recording_schedule_id' => ['nullable', 'uuid'],
            'started_at' => ['required', 'date'],
            'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
            'duration_seconds' => ['nullable', 'integer', 'min:0'],
            'file_url' => ['nullable', 'string', 'max:500'],
            'file_size_mb' => ['nullable', 'numeric', 'min:0'],
            'storage_type' => ['nullable', Rule::in(CctvRecording::STORAGE_TYPES)],
            'quality' => ['nullable', Rule::in(array_keys(CctvRecordingSetting::QUALITIES))],
            'fps' => ['nullable', 'integer', Rule::in(CctvRecordingSetting::FPS_OPTIONS)],
            'compression' => ['nullable', Rule::in(CctvRecordingSetting::COMPRESSIONS)],
            'is_preserved' => ['nullable', 'boolean'],
            'preserve_label' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->recordings->createRecording($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Recording registered.',
        ], 201);
    }

    public function recordingsShow(Request $request, string $recording): JsonResponse
    {
        if (! $this->canAccessCctv($request->user())) {
            return $this->securityError('You are not allowed to view CCTV recordings.', 403);
        }

        $row = $this->recordings->findRecording($request->user()->tenant_id, $recording);

        return response()->json([
            'status' => 'success',
            'data' => $this->recordings->recordingPayload($row),
        ]);
    }

    public function recordingsPreserve(Request $request, string $recording): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to preserve CCTV recordings.', 403);
        }

        $validated = $request->validate([
            'preserve_label' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->recordings->preserveRecording($request->user()->tenant_id, $recording, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Recording preserved and tagged.',
        ]);
    }

    public function recordingsDestroy(Request $request, string $recording): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete CCTV recordings.', 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $data = $this->recordings->deleteRecording($request->user()->tenant_id, $recording, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Recording deleted.',
        ]);
    }
}
