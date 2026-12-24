<?php

namespace App\Services\Security;

use App\Models\CctvCamera;
use App\Models\CctvRecording;
use App\Models\CctvRecordingSchedule;
use App\Models\CctvRecordingSetting;
use App\Models\CctvSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\CctvHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class CctvRecordingService
{
    use CctvHelpers;

    public function __construct(
        protected NotificationEngine $engine
    ) {
    }

    protected function qualityOptions(): array
    {
        $out = [];
        foreach (CctvRecordingSetting::QUALITIES as $value => $label) {
            $out[] = [
                'value' => $value,
                'label' => $label,
                'resolution' => CctvRecordingSetting::QUALITY_RESOLUTIONS[$value] ?? null,
            ];
        }

        return $out;
    }

    // ===== Recording / Storage Settings =====

    public function settings(string $tenantId): array
    {
        $setting = $this->cctvSettingsRow($tenantId);
        $data = $setting->toArray();
        $data['storage'] = $this->storageStatus($tenantId);
        $data['default_quality_label'] = CctvRecordingSetting::QUALITIES[$setting->default_quality] ?? $setting->default_quality;
        $data['default_quality_resolution'] = CctvRecordingSetting::QUALITY_RESOLUTIONS[$setting->default_quality] ?? '1080p';
        $data['storage_full_action_label'] = $setting->storage_full_action === 'delete_oldest'
            ? 'Delete Oldest Recording'
            : 'Alert Only';
        $data['options'] = [
            'storage_full_actions' => CctvSetting::STORAGE_FULL_ACTIONS,
            'qualities' => $this->qualityOptions(),
            'fps_options' => CctvSetting::FPS_OPTIONS,
            'compressions' => CctvSetting::COMPRESSIONS,
            'retention_days_min' => 1,
            'retention_days_max' => 3650,
            'threshold_min' => 1,
            'threshold_max' => 100,
        ];

        return $data;
    }

    protected function assertAllowed(string $field, $value, array $allowed, string $label): void
    {
        if ($value !== null && ! in_array($value, $allowed, true)) {
            $this->fail($field, 'Invalid '.$label.'.');
        }
    }

    public function updateSettings(string $tenantId, array $data, User $actor): array
    {
        $setting = $this->cctvSettingsRow($tenantId);
        $payload = [];

        foreach (['storage_total_gb', 'storage_used_gb', 'cloud_storage_total_gb', 'cloud_storage_used_gb'] as $field) {
            if (array_key_exists($field, $data)) {
                if ($data[$field] === null || $data[$field] === '') {
                    if (in_array($field, ['cloud_storage_total_gb', 'cloud_storage_used_gb'], true)) {
                        $payload[$field] = null;
                    }
                    continue;
                }
                if (! is_numeric($data[$field]) || (float) $data[$field] < 0) {
                    $this->fail($field, 'Storage value must be a non-negative number.');
                }
                if ($field === 'storage_total_gb' && (float) $data[$field] <= 0) {
                    $this->fail($field, 'Total storage must be greater than zero.');
                }
                $payload[$field] = (float) $data[$field];
            }
        }
        if (array_key_exists('retention_days', $data)) {
            $days = (int) $data['retention_days'];
            if ($days < 1 || $days > 3650) {
                $this->fail('retention_days', 'Retention days must be between 1 and 3650.');
            }
            $payload['retention_days'] = $days;
        }
        if (array_key_exists('low_storage_threshold_percent', $data)) {
            $threshold = (int) $data['low_storage_threshold_percent'];
            if ($threshold < 1 || $threshold > 100) {
                $this->fail('low_storage_threshold_percent', 'Low storage threshold must be between 1 and 100 percent.');
            }
            $payload['low_storage_threshold_percent'] = $threshold;
        }
        if (array_key_exists('storage_full_action', $data)) {
            $this->assertAllowed('storage_full_action', $data['storage_full_action'], CctvSetting::STORAGE_FULL_ACTIONS, 'storage full action');
            $payload['storage_full_action'] = $data['storage_full_action'];
        }
        if (array_key_exists('heartbeat_timeout_minutes', $data)) {
            $minutes = (int) $data['heartbeat_timeout_minutes'];
            if ($minutes < 1 || $minutes > 1440) {
                $this->fail('heartbeat_timeout_minutes', 'Heartbeat timeout must be between 1 and 1440 minutes.');
            }
            $payload['heartbeat_timeout_minutes'] = $minutes;
        }
        if (array_key_exists('default_quality', $data)) {
            $this->assertAllowed('default_quality', $data['default_quality'], array_keys(CctvRecordingSetting::QUALITIES), 'default quality');
            $payload['default_quality'] = $data['default_quality'];
        }
        if (array_key_exists('default_fps', $data)) {
            $fps = (int) $data['default_fps'];
            $this->assertAllowed('default_fps', $fps, CctvSetting::FPS_OPTIONS, 'default FPS');
            $payload['default_fps'] = $fps;
        }
        if (array_key_exists('default_compression', $data)) {
            $this->assertAllowed('default_compression', $data['default_compression'], CctvSetting::COMPRESSIONS, 'default compression');
            $payload['default_compression'] = $data['default_compression'];
        }
        foreach (['cloud_enabled', 'auto_quality_detection', 'offline_alert_enabled', 'night_vision_auto'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $payload[$flag] = (bool) $data[$flag];
            }
        }
        $payload['updated_by'] = $actor->id;
        $setting->update($payload);
        $setting->refresh();

        $status = $this->storageStatus($tenantId);
        $reset = [];
        if (! $status['is_low'] && $setting->low_storage_alerted_at !== null) {
            $reset['low_storage_alerted_at'] = null;
        }
        if (! $status['is_full'] && $setting->storage_full_alerted_at !== null) {
            $reset['storage_full_alerted_at'] = null;
        }
        if ($reset) {
            $setting->update($reset);
        }

        return $this->settings($tenantId);
    }

    public function storageOverview(string $tenantId): array
    {
        $status = $this->storageStatus($tenantId);
        $availableQuery = CctvRecording::where('tenant_id', $tenantId)->where('status', 'available');

        return $status + [
            'recordings_count' => (clone $availableQuery)->count(),
            'preserved_recordings_count' => (clone $availableQuery)->where('is_preserved', true)->count(),
            'deleted_recordings_count' => CctvRecording::where('tenant_id', $tenantId)->where('status', 'deleted')->count(),
            'recordings_size_mb' => round((float) (clone $availableQuery)->sum('file_size_mb'), 2),
            'cloud_recordings_count' => (clone $availableQuery)->where('storage_type', 'cloud')->count(),
            'local_recordings_count' => (clone $availableQuery)->where('storage_type', '!=', 'cloud')->count(),
        ];
    }

    public function syncStorageUsage(string $tenantId): array
    {
        $setting = $this->cctvSettingsRow($tenantId);
        $localMb = (float) CctvRecording::where('tenant_id', $tenantId)
            ->where('status', 'available')
            ->where('storage_type', '!=', 'cloud')
            ->sum('file_size_mb');
        $cloudMb = (float) CctvRecording::where('tenant_id', $tenantId)
            ->where('status', 'available')
            ->where('storage_type', 'cloud')
            ->sum('file_size_mb');
        $payload = ['storage_used_gb' => round($localMb / 1024, 4)];
        if ($setting->cloud_enabled || $setting->cloud_storage_total_gb !== null) {
            $payload['cloud_storage_used_gb'] = round($cloudMb / 1024, 4);
        }
        $setting->update($payload);

        return $this->storageStatus($tenantId);
    }

    protected function adjustStorageUsage(string $tenantId, float $deltaMb, string $storageType = 'local'): void
    {
        $setting = $this->cctvSettingsRow($tenantId);
        $deltaGb = $deltaMb / 1024;
        if ($storageType === 'cloud') {
            if ($setting->cloud_enabled || $setting->cloud_storage_total_gb !== null) {
                $current = (float) ($setting->cloud_storage_used_gb ?? 0);
                $setting->update(['cloud_storage_used_gb' => round(max(0, $current + $deltaGb), 4)]);
            }

            return;
        }
        $current = (float) $setting->storage_used_gb;
        $setting->update(['storage_used_gb' => round(max(0, $current + $deltaGb), 4)]);
    }

    // ===== Recording Schedules =====

    protected function normalizeTimeValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $string = trim((string) $value);
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $string, $matches)) {
            $this->fail('time', 'Time must be in HH:MM format.');
        }
        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        if ($hour > 23 || $minute > 59) {
            $this->fail('time', 'Time value is out of range.');
        }

        return str_pad((string) $hour, 2, '0', STR_PAD_LEFT).':'.str_pad((string) $minute, 2, '0', STR_PAD_LEFT);
    }

    protected function normalizeDays($days): ?array
    {
        if ($days === null || $days === '') {
            return null;
        }
        if (! is_array($days)) {
            $this->fail('custom_days', 'Custom days must be a list.');
        }
        $out = [];
        foreach ($days as $day) {
            $day = strtolower(trim((string) $day));
            if (! in_array($day, CctvRecordingSchedule::DAYS, true)) {
                $this->fail('custom_days', 'Invalid day in custom days.');
            }
            $out[] = $day;
        }
        $out = array_values(array_unique($out));

        return $out ?: null;
    }

    protected function normalizeEventTypes($types): ?array
    {
        if ($types === null || $types === '') {
            return null;
        }
        if (! is_array($types)) {
            $this->fail('event_types', 'Event types must be a list.');
        }
        $out = [];
        foreach ($types as $type) {
            $type = trim((string) $type);
            if ($type !== '') {
                $out[] = $type;
            }
        }
        $out = array_values(array_unique($out));

        return $out ?: null;
    }

    public function schedulePayload(CctvRecordingSchedule $schedule): array
    {
        $schedule->loadMissing('camera');
        $data = $schedule->toArray();
        $data['camera_name'] = $schedule->camera?->name;
        $data['camera_code'] = $schedule->camera?->camera_code;
        $data['recording_type_label'] = CctvRecordingSchedule::RECORDING_TYPES[$schedule->recording_type] ?? $schedule->recording_type;
        $data['schedule_mode_label'] = $schedule->schedule_mode
            ? (CctvRecordingSchedule::SCHEDULE_MODES[$schedule->schedule_mode] ?? $schedule->schedule_mode)
            : null;
        $data['start_time'] = $this->formatTimeValue($schedule->start_time);
        $data['end_time'] = $this->formatTimeValue($schedule->end_time);
        $data['custom_days_labels'] = collect($schedule->custom_days ?? [])
            ->map(fn ($day) => ucfirst((string) $day))
            ->values()
            ->all();

        return $data;
    }

    public function listSchedules(string $tenantId, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $query = CctvRecordingSchedule::where('tenant_id', $tenantId)->with('camera');
        foreach (['camera_id', 'recording_type', 'schedule_mode'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['is_active']) && $filters['is_active'] !== '' && $filters['is_active'] !== null) {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('name', 'ilike', $like)->orWhere('notes', 'ilike', $like);
            });
        }

        return $query->orderByDesc('created_at')->paginate($perPage)
            ->through(fn (CctvRecordingSchedule $schedule) => $this->schedulePayload($schedule));
    }

    public function findSchedule(string $tenantId, string $id): CctvRecordingSchedule
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $schedule = CctvRecordingSchedule::where('tenant_id', $tenantId)->with('camera')->find($id);
        if (! $schedule) {
            abort(404);
        }

        return $schedule;
    }

    public function createSchedule(string $tenantId, array $data, User $actor): array
    {
        $camera = $this->findCctvCamera($tenantId, $data['camera_id'] ?? '');
        $type = $data['recording_type'] ?? 'continuous';
        $this->assertAllowed('recording_type', $type, array_keys(CctvRecordingSchedule::RECORDING_TYPES), 'recording type');
        $mode = $data['schedule_mode'] ?? null;
        if ($type === 'schedule') {
            if (! $mode) {
                $this->fail('schedule_mode', 'Schedule mode is required for schedule based recording.');
            }
            $this->assertAllowed('schedule_mode', $mode, array_keys(CctvRecordingSchedule::SCHEDULE_MODES), 'schedule mode');
        } elseif ($mode !== null) {
            $this->assertAllowed('schedule_mode', $mode, array_keys(CctvRecordingSchedule::SCHEDULE_MODES), 'schedule mode');
        }

        $start = $this->normalizeTimeValue($data['start_time'] ?? null);
        $end = $this->normalizeTimeValue($data['end_time'] ?? null);
        if ($type === 'schedule') {
            if ($mode === 'school_hours') {
                $start = $start ?: CctvRecordingSchedule::DEFAULT_SCHOOL_START;
                $end = $end ?: CctvRecordingSchedule::DEFAULT_SCHOOL_END;
            } elseif ($mode === 'night_mode') {
                $start = $start ?: '19:00';
                $end = $end ?: '07:00';
            } elseif ($mode === 'custom') {
                if (! $start || ! $end) {
                    $this->fail('start_time', 'Start time and end time are required for a custom schedule.');
                }
            }
        }
        if ($start && $end && $start === $end) {
            $this->fail('end_time', 'End time must differ from start time.');
        }

        $schedule = CctvRecordingSchedule::create([
            'tenant_id' => $tenantId,
            'camera_id' => $camera->id,
            'name' => filled($data['name'] ?? null) ? $data['name'] : null,
            'recording_type' => $type,
            'schedule_mode' => $mode,
            'start_time' => $start,
            'end_time' => $end,
            'custom_days' => $this->normalizeDays($data['custom_days'] ?? null),
            'event_types' => $this->normalizeEventTypes($data['event_types'] ?? null),
            'notes' => $data['notes'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->schedulePayload($schedule->fresh(['camera']));
    }

    public function updateSchedule(string $tenantId, string $id, array $data, User $actor): array
    {
        $schedule = $this->findSchedule($tenantId, $id);
        $type = $data['recording_type'] ?? $schedule->recording_type;
        $this->assertAllowed('recording_type', $type, array_keys(CctvRecordingSchedule::RECORDING_TYPES), 'recording type');
        $mode = array_key_exists('schedule_mode', $data) ? $data['schedule_mode'] : $schedule->schedule_mode;
        if ($type === 'schedule') {
            if (! $mode) {
                $this->fail('schedule_mode', 'Schedule mode is required for schedule based recording.');
            }
            $this->assertAllowed('schedule_mode', $mode, array_keys(CctvRecordingSchedule::SCHEDULE_MODES), 'schedule mode');
        } elseif ($mode !== null) {
            $this->assertAllowed('schedule_mode', $mode, array_keys(CctvRecordingSchedule::SCHEDULE_MODES), 'schedule mode');
        }
        $start = array_key_exists('start_time', $data) ? $this->normalizeTimeValue($data['start_time']) : $this->formatTimeValue($schedule->start_time);
        $end = array_key_exists('end_time', $data) ? $this->normalizeTimeValue($data['end_time']) : $this->formatTimeValue($schedule->end_time);
        if ($type === 'schedule') {
            if ($mode === 'school_hours') {
                $start = $start ?: CctvRecordingSchedule::DEFAULT_SCHOOL_START;
                $end = $end ?: CctvRecordingSchedule::DEFAULT_SCHOOL_END;
            } elseif ($mode === 'night_mode') {
                $start = $start ?: '19:00';
                $end = $end ?: '07:00';
            } elseif ($mode === 'custom') {
                if (! $start || ! $end) {
                    $this->fail('start_time', 'Start time and end time are required for a custom schedule.');
                }
            }
        }
        if ($start && $end && $start === $end) {
            $this->fail('end_time', 'End time must differ from start time.');
        }

        $payload = [
            'recording_type' => $type,
            'schedule_mode' => $mode,
            'start_time' => $start,
            'end_time' => $end,
            'updated_by' => $actor->id,
        ];
        if (array_key_exists('name', $data)) {
            $payload['name'] = filled($data['name']) ? $data['name'] : null;
        }
        if (array_key_exists('camera_id', $data)) {
            $payload['camera_id'] = $this->findCctvCamera($tenantId, $data['camera_id'])->id;
        }
        if (array_key_exists('custom_days', $data)) {
            $payload['custom_days'] = $this->normalizeDays($data['custom_days']);
        }
        if (array_key_exists('event_types', $data)) {
            $payload['event_types'] = $this->normalizeEventTypes($data['event_types']);
        }
        if (array_key_exists('notes', $data)) {
            $payload['notes'] = $data['notes'];
        }
        if (array_key_exists('is_active', $data)) {
            $payload['is_active'] = (bool) $data['is_active'];
        }
        $schedule->update($payload);

        return $this->schedulePayload($schedule->fresh(['camera']));
    }

    public function deleteSchedule(string $tenantId, string $id): void
    {
        $this->findSchedule($tenantId, $id)->delete();
    }

    // ===== Per-Camera Recording Quality =====

    public function cameraQuality(string $tenantId, string $cameraId): array
    {
        $camera = $this->findCctvCamera($tenantId, $cameraId);
        $setting = $this->cctvSettingsRow($tenantId);
        $row = CctvRecordingSetting::where('tenant_id', $tenantId)->where('camera_id', $camera->id)->first();
        $defaults = [
            'quality' => $setting->default_quality,
            'fps' => (int) $setting->default_fps,
            'compression' => $setting->default_compression,
            'night_vision_auto' => (bool) $setting->night_vision_auto,
        ];
        $quality = $row?->quality ?? $defaults['quality'];
        $fps = $row ? (int) $row->fps : $defaults['fps'];
        $compression = $row?->compression ?? $defaults['compression'];
        $night = $row ? (bool) $row->night_vision_auto : $defaults['night_vision_auto'];

        return [
            'camera_id' => $camera->id,
            'camera_name' => $camera->name,
            'camera_code' => $camera->camera_code,
            'quality' => $quality,
            'quality_label' => CctvRecordingSetting::QUALITIES[$quality] ?? $quality,
            'resolution' => CctvRecordingSetting::QUALITY_RESOLUTIONS[$quality] ?? null,
            'fps' => $fps,
            'compression' => $compression,
            'night_vision_auto' => $night,
            'is_custom' => $row !== null,
            'settings_id' => $row?->id,
            'defaults' => $defaults,
            'options' => [
                'qualities' => $this->qualityOptions(),
                'fps_options' => CctvRecordingSetting::FPS_OPTIONS,
                'compressions' => CctvRecordingSetting::COMPRESSIONS,
            ],
        ];
    }

    public function updateCameraQuality(string $tenantId, string $cameraId, array $data, User $actor): array
    {
        $camera = $this->findCctvCamera($tenantId, $cameraId);
        $setting = $this->cctvSettingsRow($tenantId);
        $row = CctvRecordingSetting::where('tenant_id', $tenantId)->where('camera_id', $camera->id)->first();
        $current = [
            'quality' => $row?->quality ?? $setting->default_quality,
            'fps' => $row ? (int) $row->fps : (int) $setting->default_fps,
            'compression' => $row?->compression ?? $setting->default_compression,
            'night_vision_auto' => $row ? (bool) $row->night_vision_auto : (bool) $setting->night_vision_auto,
        ];
        $quality = array_key_exists('quality', $data) ? $data['quality'] : $current['quality'];
        $this->assertAllowed('quality', $quality, array_keys(CctvRecordingSetting::QUALITIES), 'recording quality');
        $fps = array_key_exists('fps', $data) ? (int) $data['fps'] : $current['fps'];
        $this->assertAllowed('fps', $fps, CctvRecordingSetting::FPS_OPTIONS, 'frame rate');
        $compression = array_key_exists('compression', $data) ? $data['compression'] : $current['compression'];
        $this->assertAllowed('compression', $compression, CctvRecordingSetting::COMPRESSIONS, 'compression format');
        $night = array_key_exists('night_vision_auto', $data) ? (bool) $data['night_vision_auto'] : $current['night_vision_auto'];

        if ($row) {
            $row->update([
                'quality' => $quality,
                'fps' => $fps,
                'compression' => $compression,
                'night_vision_auto' => $night,
                'updated_by' => $actor->id,
            ]);
        } else {
            CctvRecordingSetting::create([
                'tenant_id' => $tenantId,
                'camera_id' => $camera->id,
                'quality' => $quality,
                'fps' => $fps,
                'compression' => $compression,
                'night_vision_auto' => $night,
                'updated_by' => $actor->id,
            ]);
        }

        return $this->cameraQuality($tenantId, $camera->id);
    }

    // ===== Recordings =====

    public function recordingPayload(CctvRecording $recording): array
    {
        $recording->loadMissing(['camera', 'schedule', 'preserver']);
        $data = $recording->toArray();
        $data['camera_name'] = $recording->camera?->name;
        $data['camera_code'] = $recording->camera?->camera_code;
        $data['schedule_name'] = $recording->schedule?->name;
        $data['preserved_by_name'] = $this->userDisplayName($recording->preserver);
        $data['status_label'] = ucfirst((string) $recording->status);
        $data['storage_type_label'] = ucfirst((string) $recording->storage_type);
        $data['quality_label'] = $recording->quality
            ? (CctvRecordingSetting::QUALITIES[$recording->quality] ?? $recording->quality)
            : null;
        $data['size_mb'] = (float) $recording->file_size_mb;
        $data['is_deleted'] = $recording->status === 'deleted';

        return $data;
    }

    public function listRecordings(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CctvRecording::where('tenant_id', $tenantId)->with(['camera', 'schedule', 'preserver']);
        if (! empty($filters['camera_id'])) {
            $query->where('camera_id', $filters['camera_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        } elseif (empty($filters['include_deleted']) || ! filter_var($filters['include_deleted'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('status', '!=', 'deleted');
        }
        if (! empty($filters['storage_type'])) {
            $query->where('storage_type', $filters['storage_type']);
        }
        if (isset($filters['is_preserved']) && $filters['is_preserved'] !== '' && $filters['is_preserved'] !== null) {
            $query->where('is_preserved', filter_var($filters['is_preserved'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['from'])) {
            $query->where('started_at', '>=', Carbon::parse($filters['from']));
        }
        if (! empty($filters['to'])) {
            $query->where('started_at', '<=', Carbon::parse($filters['to']));
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('preserve_label', 'ilike', $like)
                    ->orWhere('file_url', 'ilike', $like)
                    ->orWhere('deletion_reason', 'ilike', $like);
            });
        }

        return $query->orderByDesc('started_at')->paginate($perPage)
            ->through(fn (CctvRecording $recording) => $this->recordingPayload($recording));
    }

    public function findRecording(string $tenantId, string $id): CctvRecording
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $recording = CctvRecording::where('tenant_id', $tenantId)->with(['camera', 'schedule', 'preserver'])->find($id);
        if (! $recording) {
            abort(404);
        }

        return $recording;
    }

    public function createRecording(string $tenantId, array $data, User $actor): array
    {
        $camera = $this->findCctvCamera($tenantId, $data['camera_id'] ?? '');
        $setting = $this->cctvSettingsRow($tenantId);
        $row = CctvRecordingSetting::where('tenant_id', $tenantId)->where('camera_id', $camera->id)->first();

        $startedAt = Carbon::parse($data['started_at']);
        $endedAt = ! empty($data['ended_at']) ? Carbon::parse($data['ended_at']) : null;
        if ($endedAt && $endedAt->lt($startedAt)) {
            $this->fail('ended_at', 'End time must be after start time.');
        }
        $duration = isset($data['duration_seconds']) && $data['duration_seconds'] !== null
            ? max(0, (int) $data['duration_seconds'])
            : ($endedAt ? max(0, $endedAt->getTimestamp() - $startedAt->getTimestamp()) : null);

        $storageType = $data['storage_type'] ?? 'local';
        $this->assertAllowed('storage_type', $storageType, CctvRecording::STORAGE_TYPES, 'storage type');

        $scheduleId = $data['recording_schedule_id'] ?? null;
        if ($scheduleId !== null && $scheduleId !== '') {
            if (! Str::isUuid($scheduleId) || ! CctvRecordingSchedule::where('tenant_id', $tenantId)
                ->where('camera_id', $camera->id)
                ->whereKey($scheduleId)
                ->exists()) {
                $this->fail('recording_schedule_id', 'Recording schedule not found for this camera.');
            }
        } else {
            $scheduleId = null;
        }

        $quality = $data['quality'] ?? $row?->quality ?? $setting->default_quality;
        $this->assertAllowed('quality', $quality, array_keys(CctvRecordingSetting::QUALITIES), 'recording quality');
        $fps = isset($data['fps']) && $data['fps'] !== null
            ? (int) $data['fps']
            : (int) ($row?->fps ?? $setting->default_fps);
        $this->assertAllowed('fps', $fps, CctvRecordingSetting::FPS_OPTIONS, 'frame rate');
        $compression = $data['compression'] ?? $row?->compression ?? $setting->default_compression;
        $this->assertAllowed('compression', $compression, CctvRecordingSetting::COMPRESSIONS, 'compression format');

        $sizeMb = isset($data['file_size_mb']) && $data['file_size_mb'] !== null ? max(0, (float) $data['file_size_mb']) : 0.0;
        $preserved = (bool) ($data['is_preserved'] ?? false);

        $recording = CctvRecording::create([
            'tenant_id' => $tenantId,
            'camera_id' => $camera->id,
            'recording_schedule_id' => $scheduleId,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'duration_seconds' => $duration,
            'file_url' => $data['file_url'] ?? null,
            'file_size_mb' => round($sizeMb, 2),
            'storage_type' => $storageType,
            'quality' => $quality,
            'fps' => $fps,
            'compression' => $compression,
            'is_preserved' => $preserved,
            'preserved_at' => $preserved ? now() : null,
            'preserved_by' => $preserved ? $actor->id : null,
            'preserve_label' => $preserved ? ($data['preserve_label'] ?? 'Preserved') : null,
            'status' => 'available',
            'created_by' => $actor->id,
        ]);

        $this->adjustStorageUsage($tenantId, $sizeMb, $storageType);
        $this->evaluateStorageAlerts($tenantId);

        return $this->recordingPayload($recording->fresh(['camera', 'schedule', 'preserver']));
    }

    public function preserveRecording(string $tenantId, string $id, array $data, User $actor): array
    {
        $recording = $this->findRecording($tenantId, $id);
        if ($recording->status === 'deleted') {
            $this->fail('recording', 'Deleted recordings cannot be preserved.');
        }
        $recording->update([
            'is_preserved' => true,
            'preserved_at' => $recording->preserved_at ?? now(),
            'preserved_by' => $actor->id,
            'preserve_label' => filled($data['preserve_label'] ?? null) ? $data['preserve_label'] : ($recording->preserve_label ?: 'Preserved'),
        ]);

        return $this->recordingPayload($recording->fresh(['camera', 'schedule', 'preserver']));
    }

    public function deleteRecording(string $tenantId, string $id, array $data, User $actor): array
    {
        $recording = $this->findRecording($tenantId, $id);
        if ($recording->is_preserved) {
            $this->fail('recording', 'Preserved recordings cannot be deleted.');
        }
        if ($recording->status === 'deleted') {
            $this->fail('recording', 'Recording is already deleted.');
        }
        $recording->update([
            'status' => 'deleted',
            'deleted_at' => now(),
            'deletion_reason' => Str::limit((string) ($data['reason'] ?? 'manual_delete'), 100, ''),
        ]);
        $this->adjustStorageUsage($tenantId, -1 * (float) $recording->file_size_mb, $recording->storage_type);

        return $this->recordingPayload($recording->fresh(['camera', 'schedule', 'preserver']));
    }

    // ===== Storage Alert Evaluation / Scheduled Processing =====

    public function evaluateStorageAlerts(string $tenantId): array
    {
        $counts = [
            'storage_low_alerts' => 0,
            'storage_full_alerts' => 0,
            'storage_low_reset' => 0,
            'storage_full_reset' => 0,
        ];
        $setting = $this->cctvSettingsRow($tenantId);
        $status = $this->storageStatus($tenantId);
        $now = now();
        $percent = $status['storage_percent_used'];

        if ($status['is_low'] && $setting->low_storage_alerted_at === null) {
            $recipients = $this->cctvRecipients($tenantId);
            if ($recipients) {
                $variables = [
                    'storage_total_gb' => $status['storage_total_gb'],
                    'storage_used_gb' => $status['storage_used_gb'],
                    'storage_remaining_gb' => $status['storage_remaining_gb'],
                    'storage_percent' => $percent,
                    'threshold_percent' => $status['low_storage_threshold_percent'],
                    'retention_days' => $status['retention_days'],
                    'remaining_days' => $status['remaining_days'],
                    'action' => $status['storage_full_action'],
                    'time' => $now->format('h:i A'),
                    'date' => $now->format('d M Y'),
                    'school_name' => $this->tenantName($tenantId),
                    'subject' => 'CCTV Storage Low Warning ('.$percent.'%)',
                    'message' => 'CCTV storage usage reached '.$percent.'% (threshold '.$status['low_storage_threshold_percent'].'%).',
                ];
                try {
                    $result = $this->engine->trigger($tenantId, 'security.cctv.storage_low', $variables, ['user_ids' => $recipients]);
                    if ((int) ($result['queued'] ?? 0) > 0) {
                        $counts['storage_low_alerts']++;
                    }
                } catch (\Throwable $e) {
                    // Keep scheduled processing running even if notification fails.
                }
            }
            $setting->low_storage_alerted_at = $now;
            $setting->save();
        } elseif (! $status['is_low'] && $setting->low_storage_alerted_at !== null) {
            $setting->low_storage_alerted_at = null;
            $setting->save();
            $counts['storage_low_reset']++;
        }

        if ($status['is_full'] && $setting->storage_full_alerted_at === null) {
            $recipients = $this->cctvRecipients($tenantId);
            $variables = [
                'storage_total_gb' => $status['storage_total_gb'],
                'storage_used_gb' => $status['storage_used_gb'],
                'storage_remaining_gb' => $status['storage_remaining_gb'],
                'storage_percent' => $percent,
                'retention_days' => $status['retention_days'],
                'remaining_days' => $status['remaining_days'],
                'action' => $status['storage_full_action'],
                'time' => $now->format('h:i A'),
                'date' => $now->format('d M Y'),
                'school_name' => $this->tenantName($tenantId),
                'subject' => 'CCTV Storage Full Alert',
                'message' => 'CCTV storage is full ('.$status['storage_used_gb'].' GB / '.$status['storage_total_gb'].' GB).',
            ];
            if ($recipients) {
                try {
                    $result = $this->engine->trigger($tenantId, 'security.cctv.storage_full', $variables, ['user_ids' => $recipients]);
                    if ((int) ($result['queued'] ?? 0) > 0) {
                        $counts['storage_full_alerts']++;
                    }
                } catch (\Throwable $e) {
                    // Keep scheduled processing running even if notification fails.
                }
            }
            $setting->storage_full_alerted_at = $now;
            $setting->save();
        } elseif (! $status['is_full'] && $setting->storage_full_alerted_at !== null) {
            $setting->storage_full_alerted_at = null;
            $setting->save();
            $counts['storage_full_reset']++;
        }

        return $counts;
    }

    public function processAlerts(?string $tenantId = null): array
    {
        $counts = [
            'tenants_processed' => 0,
            'recordings_purged' => 0,
            'storage_auto_deleted' => 0,
            'storage_low_alerts' => 0,
            'storage_full_alerts' => 0,
            'storage_low_reset' => 0,
            'storage_full_reset' => 0,
        ];
        $tenantIds = $tenantId
            ? array_values(array_filter([$tenantId], fn ($id) => is_string($id) && Str::isUuid($id)))
            : Tenant::pluck('id')->all();

        foreach ($tenantIds as $tid) {
            $counts['tenants_processed']++;
            $setting = $this->cctvSettingsRow($tid);
            $now = now();

            // Retention policy: auto-delete non-preserved recordings older than retention days.
            $cutoff = $now->copy()->subDays(max(1, (int) $setting->retention_days));
            $expired = CctvRecording::where('tenant_id', $tid)
                ->where('status', 'available')
                ->where('is_preserved', false)
                ->where('started_at', '<', $cutoff)
                ->get();
            foreach ($expired as $recording) {
                $recording->update([
                    'status' => 'deleted',
                    'deleted_at' => $now,
                    'deletion_reason' => 'retention_policy',
                ]);
                $counts['recordings_purged']++;
            }

            $this->syncStorageUsage($tid);
            $setting = $this->cctvSettingsRow($tid);

            // Storage full policy: optionally delete oldest non-preserved recordings until below capacity.
            $status = $this->storageStatus($tid);
            if ($status['is_full'] && $setting->storage_full_action === 'delete_oldest') {
                $total = (float) $setting->storage_total_gb;
                $used = (float) $setting->storage_used_gb;
                $candidates = CctvRecording::where('tenant_id', $tid)
                    ->where('status', 'available')
                    ->where('is_preserved', false)
                    ->orderBy('started_at')
                    ->get();
                foreach ($candidates as $recording) {
                    if ($used < $total) {
                        break;
                    }
                    $sizeGb = ((float) $recording->file_size_mb) / 1024;
                    $recording->update([
                        'status' => 'deleted',
                        'deleted_at' => $now,
                        'deletion_reason' => 'storage_full_auto_delete',
                    ]);
                    $used = max(0, $used - $sizeGb);
                    $counts['storage_auto_deleted']++;
                }
                if ($counts['storage_auto_deleted'] > 0) {
                    $this->syncStorageUsage($tid);
                }
            }

            $alerts = $this->evaluateStorageAlerts($tid);
            foreach ($alerts as $key => $value) {
                $counts[$key] += $value;
            }
        }

        return $counts;
    }
}
