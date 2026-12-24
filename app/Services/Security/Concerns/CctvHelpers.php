<?php

namespace App\Services\Security\Concerns;

use App\Models\CctvAccessLog;
use App\Models\CctvCamera;
use App\Models\CctvCameraPermission;
use App\Models\CctvHealthCheck;
use App\Models\CctvRecording;
use App\Models\CctvSetting;
use App\Models\ClassTeacherAssignment;
use App\Models\SchoolSection;
use App\Models\SecurityIncident;
use App\Models\SecurityIncidentEvidence;
use App\Models\Teacher;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;

trait CctvHelpers
{
    use SecurityGateHelpers;

    protected function cctvSettingsRow(string $tenantId): CctvSetting
    {
        $setting = CctvSetting::where('tenant_id', $tenantId)->first();
        if (! $setting) {
            $setting = CctvSetting::create(['tenant_id' => $tenantId] + CctvSetting::DEFAULTS);
        }

        return $setting;
    }

    protected function findCctvCamera(string $tenantId, string $id): CctvCamera
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $camera = CctvCamera::where('tenant_id', $tenantId)->find($id);
        if (! $camera) {
            abort(404);
        }

        return $camera;
    }

    protected function tenantName(string $tenantId): string
    {
        $tenant = Tenant::find($tenantId);

        return (string) ($tenant?->name_en ?: $tenant?->name_bn ?: '');
    }

    protected function cctvRoleSlugs(User $user): array
    {
        try {
            return $user->roles()->pluck('roles.slug')->filter()->values()->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    protected function cctvRecipients(string $tenantId): array
    {
        return $this->usersForRoles($tenantId, [
            'school_admin',
            'principal',
            'vice_principal',
            'security_manager',
            'security_officer',
            'security_staff',
            'security_guard',
            'gate_staff',
        ]);
    }

    protected function cameraHasCredentials(CctvCamera $camera): bool
    {
        return ! empty($camera->getRawOriginal('password'))
            || filled($camera->username)
            || filled($camera->rtsp_url)
            || filled($camera->ip_address);
    }

    protected function cameraPayload(CctvCamera $camera, bool $withCredentials = false): array
    {
        $camera->loadMissing(['floorMap', 'schoolClass', 'schoolSection']);
        $data = $camera->toArray();
        unset($data['password']);
        $data['has_credentials'] = $this->cameraHasCredentials($camera);
        if (! $withCredentials) {
            unset($data['rtsp_url'], $data['ip_address'], $data['username'], $data['dvr_nvr_info']);
        }
        $data['location_label'] = CctvCamera::LOCATION_TYPES[$camera->location_type] ?? $camera->location_type;
        $data['camera_type_label'] = CctvCamera::CAMERA_TYPES[$camera->camera_type] ?? $camera->camera_type;
        $data['resolution_label'] = CctvCamera::RESOLUTIONS[$camera->resolution] ?? $camera->resolution;
        $data['environment_label'] = CctvCamera::ENVIRONMENTS[$camera->environment] ?? $camera->environment;
        $data['status_label'] = ucfirst((string) $camera->status);
        $data['floor_map_name'] = $camera->floorMap?->name;
        $data['class_name'] = $camera->schoolClass?->class_name;
        $data['section_name'] = $camera->schoolSection?->section_name;
        $data['coverage'] = [
            'x' => $camera->map_x,
            'y' => $camera->map_y,
            'radius' => $camera->coverage_radius,
            'polygon' => $camera->coverage_polygon,
        ];

        return $data;
    }

    protected function healthCheckPayload(CctvHealthCheck $check, ?CctvCamera $camera = null): array
    {
        $camera = $camera ?? $check->camera;
        $data = $check->toArray();
        $data['camera_name'] = $camera?->name;
        $data['camera_code'] = $camera?->camera_code;
        $data['camera_status'] = $camera?->status;
        $data['status_label'] = ucfirst((string) $check->status);
        $data['quality_status_label'] = ucwords(str_replace('_', ' ', (string) $check->quality_status));
        $data['is_flagged'] = (bool) $check->is_flagged;
        $data['needs_attention'] = (bool) $check->is_flagged || (bool) $check->is_blurry || (bool) $check->is_black
            || ($check->battery_percent !== null && $check->battery_percent <= 20)
            || in_array((string) $check->storage_status, ['low', 'full'], true);

        return $data;
    }

    protected function evidencePayload(SecurityIncidentEvidence $evidence): array
    {
        $evidence->loadMissing(['incident', 'camera', 'uploader', 'sharer']);
        $data = $evidence->toArray();
        $data['evidence_type_label'] = SecurityIncidentEvidence::TYPES[$evidence->evidence_type] ?? $evidence->evidence_type;
        $data['incident_code'] = $evidence->incident?->incident_code;
        $data['camera_name'] = $evidence->camera?->name;
        $data['camera_code'] = $evidence->camera?->camera_code;
        $data['uploaded_by_name'] = $this->userDisplayName($evidence->uploader);
        $data['shared_by_name'] = $this->userDisplayName($evidence->sharer);
        $data['is_tamper_protected'] = filled($evidence->tamper_hash);
        $data['is_shared'] = filled($evidence->shared_with) || $evidence->shared_at !== null;

        return $data;
    }

    protected function incidentPayload(SecurityIncident $incident, bool $detail = false): array
    {
        $incident->loadMissing(['camera', 'reporter', 'investigator']);
        $data = $incident->toArray();
        $data['incident_type_label'] = $incident->incident_type === 'custom'
            ? ($incident->custom_type ?: 'Custom')
            : (SecurityIncident::TYPES[$incident->incident_type] ?? $incident->incident_type);
        $data['severity_label'] = ucfirst((string) $incident->severity);
        $data['status_label'] = ucwords(str_replace('_', ' ', (string) $incident->status));
        $data['camera_name'] = $incident->camera?->name;
        $data['camera_code'] = $incident->camera?->camera_code;
        $data['camera_location'] = $incident->camera
            ? ($incident->camera->location_details ?: (CctvCamera::LOCATION_TYPES[$incident->camera->location_type] ?? $incident->camera->location_type))
            : null;
        $data['reported_by_name'] = $this->userDisplayName($incident->reporter);
        $data['investigator_name'] = $this->userDisplayName($incident->investigator);
        $data['has_video_clip_window'] = $incident->video_clip_start_at !== null || $incident->video_clip_end_at !== null;

        if ($detail) {
            $incident->loadMissing(['evidence.uploader', 'evidence.sharer', 'evidence.camera', 'notes.author', 'followups.assignee']);
            $data['evidence'] = $incident->evidence
                ->sortByDesc('created_at')
                ->values()
                ->map(fn (SecurityIncidentEvidence $item) => $this->evidencePayload($item))
                ->all();
            $data['notes'] = $incident->notes
                ->sortByDesc('created_at')
                ->values()
                ->map(fn ($note) => [
                    'id' => $note->id,
                    'incident_id' => $note->incident_id,
                    'note' => $note->note,
                    'author_id' => $note->author_id,
                    'author_name' => $this->userDisplayName($note->author),
                    'created_at' => $note->created_at?->toIso8601String(),
                ])
                ->all();
            $data['followups'] = $incident->followups
                ->sortBy('due_date')
                ->values()
                ->map(fn ($followup) => $this->followupPayload($followup))
                ->all();
            $data['evidence_count'] = $incident->evidence->count();
            $data['notes_count'] = $incident->notes->count();
            $data['followups_count'] = $incident->followups->count();
            $data['pending_followups_count'] = $incident->followups->where('status', '!=', 'completed')->count();
        }

        return $data;
    }

    protected function followupPayload($followup): array
    {
        $data = $followup->toArray();
        $data['assignee_name'] = $this->userDisplayName($followup->assignee);
        $data['status_label'] = ucwords(str_replace('_', ' ', (string) $followup->status));

        return $data;
    }

    protected function userDisplayName(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        return $user->name_en ?: ($user->name_bn ?: $user->email);
    }

    /**
     * Resolve the effective CCTV scope category for a user.
     * parent/student are always denied regardless of any permission grant.
     */
    protected function cctvUserCategory(User $user): string
    {
        $roles = $this->cctvRoleSlugs($user);

        if (in_array($user->user_type, ['super_admin', 'tenant_admin', 'admin'], true)
            || array_intersect($roles, ['super_admin', 'tenant_admin', 'school_admin', 'admin'])) {
            return 'admin';
        }
        if (in_array($user->user_type, ['student', 'parent'], true)
            || array_intersect($roles, ['student', 'parent'])) {
            return 'privacy';
        }
        if (array_intersect($roles, ['security_manager', 'security_officer', 'security_staff', 'security_guard', 'gate_staff'])) {
            return 'security';
        }
        if (in_array($user->user_type, ['principal', 'vice_principal'], true)
            || array_intersect($roles, ['principal', 'vice_principal'])) {
            return 'principal';
        }
        if ($user->user_type === 'teacher' || array_intersect($roles, ['teacher', 'class_teacher'])) {
            return 'teacher';
        }

        return 'none';
    }

    /**
     * @return array{class_ids: array<int, string>, section_ids: array<int, string>}
     */
    protected function cctvTeacherScope(User $user): array
    {
        try {
            $teacher = Teacher::where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->first();
            if (! $teacher) {
                return ['class_ids' => [], 'section_ids' => []];
            }
            $assignedSectionIds = ClassTeacherAssignment::where('tenant_id', $user->tenant_id)
                ->where('teacher_id', $teacher->id)
                ->where('is_active', true)
                ->pluck('school_section_id')
                ->all();
            $sections = SchoolSection::where('tenant_id', $user->tenant_id)
                ->where(function ($query) use ($teacher, $assignedSectionIds) {
                    $query->where('class_teacher_id', $teacher->id);
                    if ($assignedSectionIds) {
                        $query->orWhereIn('id', $assignedSectionIds);
                    }
                })
                ->get(['id', 'school_class_id']);
            $sectionIds = $sections->pluck('id')->unique()->values()->all();
            $classIds = $sections->pluck('school_class_id')->filter()->unique()->values()->all();

            return ['class_ids' => $classIds, 'section_ids' => $sectionIds];
        } catch (\Throwable $e) {
            return ['class_ids' => [], 'section_ids' => []];
        }
    }

    protected function resolveCctvPermission(User $user, ?string $cameraId, ?array $roleSlugs = null): ?CctvCameraPermission
    {
        $roleSlugs = $roleSlugs ?? $this->cctvRoleSlugs($user);
        try {
            $rows = CctvCameraPermission::where('tenant_id', $user->tenant_id)
                ->where(function ($query) use ($cameraId) {
                    $query->whereNull('camera_id');
                    if ($cameraId) {
                        $query->orWhere('camera_id', $cameraId);
                    }
                })
                ->where(function ($query) use ($user, $roleSlugs) {
                    $query->where('user_id', $user->id);
                    if ($roleSlugs) {
                        $query->orWhere(function ($inner) use ($roleSlugs) {
                            $inner->whereNull('user_id')->whereIn('role_slug', $roleSlugs);
                        });
                    }
                })
                ->get();
        } catch (\Throwable $e) {
            return null;
        }
        if ($rows->isEmpty()) {
            return null;
        }

        return $rows->sort(function (CctvCameraPermission $a, CctvCameraPermission $b) use ($cameraId, $user) {
            $aCamera = ($cameraId && $a->camera_id === $cameraId) ? 1 : 0;
            $bCamera = ($cameraId && $b->camera_id === $cameraId) ? 1 : 0;
            if ($aCamera !== $bCamera) {
                return $bCamera <=> $aCamera;
            }
            $aUser = ($a->user_id === $user->id) ? 1 : 0;
            $bUser = ($b->user_id === $user->id) ? 1 : 0;
            if ($aUser !== $bUser) {
                return $bUser <=> $aUser;
            }

            return ($b->updated_at?->getTimestamp() ?? 0) <=> ($a->updated_at?->getTimestamp() ?? 0);
        })->first();
    }

    /**
     * Access matrix (doc 16 line 457-465):
     * Admin = all cameras; Security Staff = all cameras; Principal = all cameras;
     * Teacher = own class cameras only; Parent/Student = no access (privacy).
     * PTZ control defaults to admin + security staff. Export/share defaults to admin.
     * cctv_camera_permissions can restrict can_view or grant PTZ/export/share, but
     * can never expand a teacher's class scope or grant access to parent/student.
     *
     * @return array{allowed: bool, can_view: bool, can_control_ptz: bool, can_export_clip: bool, can_share_clip: bool, scope: string, reason: string}
     */
    protected function cctvAccessFor(User $user, ?CctvCamera $camera): array
    {
        $roles = $this->cctvRoleSlugs($user);
        $category = $this->cctvUserCategory($user);

        if ($category === 'admin') {
            return [
                'allowed' => true,
                'can_view' => true,
                'can_control_ptz' => true,
                'can_export_clip' => true,
                'can_share_clip' => true,
                'scope' => 'admin',
                'reason' => 'admin_access',
            ];
        }

        if ($category === 'privacy' || $category === 'none') {
            return [
                'allowed' => false,
                'can_view' => false,
                'can_control_ptz' => false,
                'can_export_clip' => false,
                'can_share_clip' => false,
                'scope' => 'none',
                'reason' => $category === 'privacy' ? 'privacy_restricted' : 'no_cctv_role',
            ];
        }

        $scope = $category === 'teacher' ? 'own_class' : 'all';
        $baseView = true;
        $reason = match ($category) {
            'security' => 'security_role',
            'principal' => 'principal_role',
            'teacher' => 'teacher_class_scope',
            default => 'no_cctv_role',
        };

        if ($camera && $scope === 'own_class') {
            $teacherScope = $this->cctvTeacherScope($user);
            $matchesClass = $camera->school_class_id && in_array($camera->school_class_id, $teacherScope['class_ids'], true);
            $matchesSection = $camera->school_section_id && in_array($camera->school_section_id, $teacherScope['section_ids'], true);
            if (! $matchesClass && ! $matchesSection) {
                $baseView = false;
                $reason = 'outside_class_scope';
            }
        }

        $canControl = $category === 'security' && $baseView;
        $canExport = false;
        $canShare = false;

        $permission = $this->resolveCctvPermission($user, $camera?->id, $roles);
        if ($permission) {
            if ($baseView && ! $permission->can_view) {
                $baseView = false;
                $reason = 'permission_denied';
            }
            if ($baseView) {
                $canControl = (bool) $permission->can_control_ptz;
                $canExport = (bool) $permission->can_export_clip;
                $canShare = (bool) $permission->can_share_clip;
                if ($permission->can_view && ($canControl || $canExport || $canShare)) {
                    $reason = 'permission_grant';
                }
            }
        } else {
            $canControl = $category === 'security' && $baseView;
        }

        return [
            'allowed' => $baseView,
            'can_view' => $baseView,
            'can_control_ptz' => $baseView && $canControl,
            'can_export_clip' => $baseView && $canExport,
            'can_share_clip' => $baseView && $canShare,
            'scope' => $scope,
            'reason' => $reason,
        ];
    }

    protected function sendUnauthorizedCctvAlert(User $user, ?CctvCamera $camera, string $action, ?string $reason): int
    {
        $recipients = $this->cctvRecipients($user->tenant_id);
        if (! $recipients) {
            return 0;
        }
        $now = now();
        $variables = [
            'user_name' => $this->userDisplayName($user) ?: 'User',
            'user_role' => $this->cctvRoleSlugs($user)[0] ?? (string) $user->user_type,
            'user_email' => $user->email,
            'camera_name' => $camera?->name ?? 'Camera',
            'camera_code' => $camera?->camera_code ?? '-',
            'camera_location' => $camera ? ($camera->location_details ?: (CctvCamera::LOCATION_TYPES[$camera->location_type] ?? $camera->location_type)) : '-',
            'action' => $action,
            'reason' => $reason ?? 'Unauthorized CCTV access attempt',
            'time' => $now->format('h:i A'),
            'date' => $now->format('d M Y'),
            'school_name' => $this->tenantName($user->tenant_id),
            'subject' => 'Unauthorized CCTV Access Alert',
            'message' => 'Unauthorized CCTV access attempt detected.',
        ];
        try {
            $result = $this->engine->trigger($user->tenant_id, 'security.cctv.unauthorized_access', $variables, ['user_ids' => $recipients]);

            return (int) ($result['queued'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    protected function logCctvAccess(
        User $user,
        ?CctvCamera $camera,
        string $action,
        bool $permitted,
        ?string $reason = null,
        ?string $incidentId = null
    ): void {
        try {
            $request = null;
            if (app()->bound('request') && ! app()->runningInConsole()) {
                $request = request();
            }
            $roles = $this->cctvRoleSlugs($user);
            CctvAccessLog::create([
                'tenant_id' => $user->tenant_id,
                'camera_id' => $camera?->id,
                'user_id' => $user->id,
                'user_name' => Str::limit((string) ($this->userDisplayName($user) ?: 'User'), 150, ''),
                'role_slug' => $roles[0] ?? (string) $user->user_type,
                'action' => Str::limit($action, 40, ''),
                'permitted' => $permitted,
                'reason' => $reason ? Str::limit($reason, 200, '') : null,
                'incident_id' => $incidentId,
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 1000, '') : null,
                'session_id' => ($request && $request->hasSession()) ? Str::limit((string) $request->session()->getId(), 100, '') : null,
                'accessed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Logging must never block CCTV operations.
        }

        if (! $permitted) {
            $this->sendUnauthorizedCctvAlert($user, $camera, $action, $reason);
        }
    }

    protected function storageStatus(string $tenantId): array
    {
        $setting = $this->cctvSettingsRow($tenantId);
        $total = (float) $setting->storage_total_gb;
        $used = (float) $setting->storage_used_gb;
        $threshold = (int) $setting->low_storage_threshold_percent;
        $percent = $total > 0 ? round(($used / $total) * 100, 2) : ($used > 0 ? 100.0 : 0.0);
        $isFull = $total > 0 && $used >= $total;
        $isLow = $percent >= $threshold;
        $remainingGb = round(max(0, $total - $used), 4);

        $oldestAt = CctvRecording::where('tenant_id', $tenantId)
            ->where('status', 'available')
            ->whereNotNull('started_at')
            ->orderBy('started_at')
            ->value('started_at');
        $remainingDays = (int) $setting->retention_days;
        $oldestIso = null;
        if ($oldestAt) {
            $oldest = Carbon::parse($oldestAt);
            $oldestIso = $oldest->toIso8601String();
            $expiry = $oldest->copy()->addDays((int) $setting->retention_days);
            $seconds = $expiry->getTimestamp() - now()->getTimestamp();
            $remainingDays = max(0, (int) ceil($seconds / 86400));
        }

        $cloudTotal = $setting->cloud_storage_total_gb !== null ? (float) $setting->cloud_storage_total_gb : null;
        $cloudUsed = $setting->cloud_storage_used_gb !== null ? (float) $setting->cloud_storage_used_gb : null;
        $cloudPercent = ($cloudTotal && $cloudTotal > 0 && $cloudUsed !== null) ? round(($cloudUsed / $cloudTotal) * 100, 2) : null;

        return [
            'storage_total_gb' => round($total, 4),
            'storage_used_gb' => round($used, 4),
            'storage_remaining_gb' => $remainingGb,
            'storage_percent_used' => $percent,
            'low_storage_threshold_percent' => $threshold,
            'retention_days' => (int) $setting->retention_days,
            'storage_full_action' => $setting->storage_full_action,
            'is_low' => $isLow,
            'is_full' => $isFull,
            'oldest_recording_at' => $oldestIso,
            'remaining_days' => $remainingDays,
            'cloud' => [
                'enabled' => (bool) $setting->cloud_enabled,
                'total_gb' => $cloudTotal,
                'used_gb' => $cloudUsed,
                'remaining_gb' => ($cloudTotal !== null && $cloudUsed !== null) ? round(max(0, $cloudTotal - $cloudUsed), 4) : null,
                'percent_used' => $cloudPercent,
            ],
            'low_storage_alerted_at' => $setting->low_storage_alerted_at?->toIso8601String(),
            'storage_full_alerted_at' => $setting->storage_full_alerted_at?->toIso8601String(),
        ];
    }

    protected function cctvStorageRecipients(string $tenantId): array
    {
        return $this->cctvRecipients($tenantId);
    }

    protected function evidenceHashFields(array $fields): string
    {
        ksort($fields);

        return hash('sha256', (string) json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
