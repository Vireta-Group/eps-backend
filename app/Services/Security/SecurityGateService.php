<?php

namespace App\Services\Security;

use App\Models\Employee;
use App\Models\SecurityGate;
use App\Models\SecurityGateLog;
use App\Models\SecurityGatePass;
use App\Models\SecurityGateSetting;
use App\Models\SecurityLateSlip;
use App\Models\SecurityStaffLocationAssignment;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\SecurityGateHelpers;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SecurityGateService
{
    use SecurityGateHelpers;

    public function __construct(
        protected NotificationDispatchService $dispatcher,
        protected NotificationEngine $engine
    ) {
    }

    // ===== Settings =====

    public function settings(string $tenantId): array
    {
        $setting = $this->settingRow($tenantId);
        $data = $setting->toArray();
        foreach (['school_start_time', 'school_end_time', 'staff_start_time', 'staff_end_time'] as $field) {
            $data[$field] = $this->formatTimeValue($setting->{$field});
        }
        $data['notification_channels'] = $setting->notification_channels ?? ['sms', 'push'];

        return $data;
    }

    public function updateSettings(string $tenantId, array $data, User $actor): array
    {
        $setting = $this->settingRow($tenantId);
        $allowed = [
            'school_start_time', 'school_end_time', 'staff_start_time', 'staff_end_time',
            'late_grace_minutes', 'very_late_minutes', 'extremely_late_minutes',
            'staff_late_grace_minutes', 'staff_overtime_after_minutes', 'early_departure_grace_minutes',
            'working_hours_standard', 'auto_mark_attendance', 'parent_entry_notification',
            'late_slip_required', 'late_parent_meeting_threshold', 'unauthorized_exit_alert',
            'offline_sync_enabled', 'notification_channels', 'notes',
        ];
        $payload = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        $payload['updated_by'] = $actor->id;
        $setting->update($payload);

        return $this->settings($tenantId);
    }

    public function meta(): array
    {
        return [
            'gate_types' => collect(SecurityGate::TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'location_types' => collect(SecurityGate::LOCATION_TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'gate_statuses' => SecurityGate::STATUSES,
            'log_methods' => SecurityGateLog::METHODS,
            'late_levels' => SecurityGateLog::LATE_LEVELS,
            'log_statuses' => ['normal', 'late', 'reentry', 'early_departure', 'unauthorized_exit', 'after_hours_exit'],
            'exit_types' => ['normal', 'early_departure', 'unauthorized'],
            'staff_types' => ['teacher', 'employee'],
            'pass_holder_types' => SecurityGatePass::HOLDER_TYPES,
            'pass_types' => SecurityGatePass::TYPES,
            'pass_statuses' => SecurityGatePass::STATUSES,
            'late_slip_statuses' => SecurityLateSlip::STATUSES,
            'default_settings' => SecurityGateSetting::DEFAULTS,
        ];
    }

    // ===== Gates =====

    public function listGates(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = SecurityGate::where('tenant_id', $tenantId);
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('name', 'ilike', $like)
                    ->orWhere('code', 'ilike', $like)
                    ->orWhere('building_name', 'ilike', $like)
                    ->orWhere('campus_name', 'ilike', $like);
            });
        }
        if (! empty($filters['gate_type'])) {
            $query->where('gate_type', $filters['gate_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (array_key_exists('is_default', $filters) && $filters['is_default'] !== null && $filters['is_default'] !== '') {
            $query->where('is_default', filter_var($filters['is_default'], FILTER_VALIDATE_BOOLEAN));
        }

        return $query->orderByDesc('is_default')->orderBy('name')
            ->paginate($perPage)
            ->through(fn (SecurityGate $gate) => $this->gatePayload($gate));
    }

    public function findGate(string $tenantId, string $id): SecurityGate
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $gate = SecurityGate::where('tenant_id', $tenantId)->find($id);
        if (! $gate) {
            abort(404);
        }

        return $gate;
    }

    public function gateData(SecurityGate $gate): array
    {
        return $this->gatePayload($gate);
    }

    public function createGate(string $tenantId, array $data, User $actor): SecurityGate
    {
        if (SecurityGate::where('tenant_id', $tenantId)->where('code', $data['code'])->exists()) {
            $this->fail('code', 'Gate code already exists.');
        }
        $fields = (new SecurityGate)->getFillable();
        $payload = [];
        foreach ($fields as $field) {
            if ($field === 'tenant_id' || $field === 'created_by') {
                continue;
            }
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        $payload['tenant_id'] = $tenantId;
        $payload['created_by'] = $actor->id;
        $isDefault = ! empty($data['is_default']) || SecurityGate::where('tenant_id', $tenantId)->count() === 0;
        $payload['is_default'] = $isDefault;

        $gate = DB::transaction(function () use ($tenantId, $payload, $isDefault) {
            if ($isDefault) {
                SecurityGate::where('tenant_id', $tenantId)->update(['is_default' => false]);
            }

            return SecurityGate::create($payload);
        });

        return $gate->fresh();
    }

    public function updateGate(string $tenantId, SecurityGate $gate, array $data): SecurityGate
    {
        if (isset($data['code']) && $data['code'] !== $gate->code) {
            if (SecurityGate::where('tenant_id', $tenantId)->where('code', $data['code'])->where('id', '!=', $gate->id)->exists()) {
                $this->fail('code', 'Gate code already exists.');
            }
        }
        $fields = (new SecurityGate)->getFillable();
        $payload = [];
        foreach ($fields as $field) {
            if (in_array($field, ['tenant_id', 'created_by'], true)) {
                continue;
            }
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        $makeDefault = ! empty($data['is_default']);
        DB::transaction(function () use ($tenantId, $gate, $payload, $makeDefault) {
            if ($makeDefault) {
                SecurityGate::where('tenant_id', $tenantId)->where('id', '!=', $gate->id)->update(['is_default' => false]);
            }
            $gate->update($payload);
        });

        return $gate->fresh();
    }

    public function deleteGate(string $tenantId, SecurityGate $gate): void
    {
        DB::transaction(function () use ($tenantId, $gate) {
            $wasDefault = (bool) $gate->is_default;
            $gate->delete();
            if ($wasDefault) {
                $next = SecurityGate::where('tenant_id', $tenantId)->orderBy('name')->first();
                if ($next) {
                    $next->update(['is_default' => true]);
                }
            }
        });
    }

    public function setDefaultGate(string $tenantId, SecurityGate $gate): SecurityGate
    {
        DB::transaction(function () use ($tenantId, $gate) {
            SecurityGate::where('tenant_id', $tenantId)->where('id', '!=', $gate->id)->update(['is_default' => false]);
            $gate->update(['is_default' => true]);
        });

        return $gate->fresh();
    }

    // ===== Staff Location Assignments =====

    public function listStaffLocations(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = SecurityStaffLocationAssignment::with('primaryGate')->where('tenant_id', $tenantId);
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('staff_name', 'ilike', $like)
                    ->orWhere('staff_code', 'ilike', $like)
                    ->orWhere('work_location', 'ilike', $like)
                    ->orWhere('department', 'ilike', $like);
            });
        }
        if (! empty($filters['staff_type'])) {
            $query->where('staff_type', $filters['staff_type']);
        }
        if (! empty($filters['primary_gate_id'])) {
            $query->where('primary_gate_id', $filters['primary_gate_id']);
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        return $query->orderBy('staff_name')
            ->paginate($perPage)
            ->through(fn (SecurityStaffLocationAssignment $assignment) => $this->assignmentPayload($assignment));
    }

    public function findStaffLocation(string $tenantId, string $id): SecurityStaffLocationAssignment
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $assignment = SecurityStaffLocationAssignment::with('primaryGate')->where('tenant_id', $tenantId)->find($id);
        if (! $assignment) {
            abort(404);
        }

        return $assignment;
    }

    public function createStaffLocation(string $tenantId, array $data, User $actor): SecurityStaffLocationAssignment
    {
        $staff = $this->resolveStaff($tenantId, [
            'staff_type' => $data['staff_type'] ?? null,
            'staff_id' => $data['staff_id'] ?? null,
            'staff_code' => $data['staff_code'] ?? $data['code'] ?? null,
            'user_id' => $data['user_id'] ?? null,
        ]);
        $gate = null;
        if (! empty($data['primary_gate_id'])) {
            $gate = $this->findGate($tenantId, $data['primary_gate_id']);
        }

        return SecurityStaffLocationAssignment::create([
            'tenant_id' => $tenantId,
            'user_id' => $staff['user_id'],
            'staff_type' => $staff['staff_type'],
            'staff_id' => $staff['staff_id'],
            'staff_code' => $staff['staff_code'],
            'staff_name' => $staff['staff_name'],
            'department' => $staff['department'],
            'primary_gate_id' => $gate?->id,
            'work_location' => $data['work_location'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'effective_from' => $data['effective_from'] ?? null,
            'effective_to' => $data['effective_to'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ])->fresh()->load('primaryGate');
    }

    public function updateStaffLocation(string $tenantId, SecurityStaffLocationAssignment $assignment, array $data): SecurityStaffLocationAssignment
    {
        $payload = [];
        foreach (['work_location', 'is_active', 'effective_from', 'effective_to', 'notes', 'primary_gate_id'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        if (! empty($payload['primary_gate_id'])) {
            $payload['primary_gate_id'] = $this->findGate($tenantId, $payload['primary_gate_id'])->id;
        }
        if (array_key_exists('staff_id', $data) || array_key_exists('staff_code', $data) || array_key_exists('code', $data) || array_key_exists('user_id', $data) || array_key_exists('staff_type', $data)) {
            $staff = $this->resolveStaff($tenantId, [
                'staff_type' => $data['staff_type'] ?? $assignment->staff_type,
                'staff_id' => $data['staff_id'] ?? $assignment->staff_id,
                'staff_code' => $data['staff_code'] ?? $data['code'] ?? null,
                'user_id' => $data['user_id'] ?? $assignment->user_id,
            ]);
            $payload = array_merge($payload, [
                'user_id' => $staff['user_id'],
                'staff_type' => $staff['staff_type'],
                'staff_id' => $staff['staff_id'],
                'staff_code' => $staff['staff_code'],
                'staff_name' => $staff['staff_name'],
                'department' => $staff['department'],
            ]);
        }
        $assignment->update($payload);

        return $assignment->fresh()->load('primaryGate');
    }

    public function deleteStaffLocation(SecurityStaffLocationAssignment $assignment): void
    {
        $assignment->delete();
    }

    protected function assignmentPayload(SecurityStaffLocationAssignment $assignment): array
    {
        $data = $assignment->toArray();
        $data['primary_gate_name'] = $assignment->primaryGate?->name;
        $data['primary_gate_code'] = $assignment->primaryGate?->code;

        return $data;
    }

    public function assignmentData(SecurityStaffLocationAssignment $assignment): array
    {
        $assignment->loadMissing('primaryGate');

        return $this->assignmentPayload($assignment);
    }

    // ===== Person Lookup =====

    public function lookup(string $tenantId, array $filters): array
    {
        $personType = $filters['person_type'] ?? 'student';
        if ($personType === 'staff') {
            if (! empty($filters['code'])) {
                $staff = $this->resolveStaff($tenantId, [
                    'staff_type' => $filters['staff_type'] ?? null,
                    'code' => $filters['code'],
                    'staff_code' => $filters['code'],
                ]);

                return ['person' => $this->staffPayload($staff), 'matches' => []];
            }
            $query = trim((string) ($filters['q'] ?? ''));
            if ($query === '') {
                return ['person' => null, 'matches' => []];
            }
            $like = '%'.$query.'%';
            $matches = [];
            foreach ([Teacher::class, Employee::class] as $modelClass) {
                $isTeacher = $modelClass === Teacher::class;
                $rows = $modelClass::where('tenant_id', $tenantId)
                    ->where(function ($where) use ($like, $isTeacher) {
                        $where->where('employee_id', 'ilike', $like)
                            ->orWhereHas('user', function ($userQuery) use ($like, $isTeacher) {
                                $userQuery->where('name_en', 'ilike', $like)
                                    ->orWhere('name_bn', 'ilike', $like)
                                    ->orWhere('email', 'ilike', $like)
                                    ->orWhere('username', 'ilike', $like)
                                    ->orWhere('phone', 'ilike', $like);
                            });
                    })
                    ->limit(20)
                    ->get();
                foreach ($rows as $row) {
                    $staff = $this->resolveStaff($tenantId, [
                        'staff_type' => $isTeacher ? 'teacher' : 'employee',
                        'staff_id' => $row->id,
                    ]);
                    $matches[] = $this->staffPayload($staff);
                }
            }

            return ['person' => null, 'matches' => array_slice($matches, 0, 20)];
        }

        if (! empty($filters['code'])) {
            $student = $this->resolveStudent($tenantId, $filters['code']);

            return ['person' => $this->studentPayload($student), 'matches' => []];
        }
        $query = trim((string) ($filters['q'] ?? ''));
        if ($query === '') {
            return ['person' => null, 'matches' => []];
        }
        $like = '%'.$query.'%';
        $students = Student::where('tenant_id', $tenantId)
            ->where(function ($where) use ($like) {
                $where->where('student_id', 'ilike', $like)
                    ->orWhere('name_en', 'ilike', $like)
                    ->orWhere('name_bn', 'ilike', $like)
                    ->orWhere('mobile', 'ilike', $like)
                    ->orWhere('email', 'ilike', $like);
            })
            ->limit(20)
            ->get();

        return [
            'person' => null,
            'matches' => $students->map(fn (Student $student) => $this->studentPayload($student, false))->values()->all(),
        ];
    }

    // ===== Gate Logs =====

    public function listLogs(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = SecurityGateLog::with('gate')->where('tenant_id', $tenantId);
        foreach (['person_type', 'person_id', 'gate_id', 'log_type', 'status', 'method', 'late_level', 'exit_type'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['student_id'])) {
            $query->where('person_type', 'student')->where('person_id', $filters['student_id']);
        }
        if (! empty($filters['date'])) {
            $query->where('log_date', $filters['date']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('log_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('log_date', '<=', $filters['to']);
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('person_name', 'ilike', $like)
                    ->orWhere('person_code', 'ilike', $like)
                    ->orWhere('class_name', 'ilike', $like)
                    ->orWhere('section_name', 'ilike', $like);
            });
        }

        return $query->orderByDesc('occurred_at')->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (SecurityGateLog $log) => $this->logPayload($log));
    }

    public function findLog(string $tenantId, string $id): SecurityGateLog
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $log = SecurityGateLog::with('gate')->where('tenant_id', $tenantId)->find($id);
        if (! $log) {
            abort(404);
        }

        return $log;
    }

    public function logData(SecurityGateLog $log): array
    {
        return $this->logPayload($log);
    }

    // ===== Gate Resolution =====

    protected function resolveGate(string $tenantId, ?string $gateId, string $audience, bool $strictType = true): ?SecurityGate
    {
        if ($gateId) {
            if (! Str::isUuid($gateId)) {
                $this->fail('gate_id', 'Gate not found.');
            }
            $gate = SecurityGate::where('tenant_id', $tenantId)->find($gateId);
            if (! $gate) {
                $this->fail('gate_id', 'Gate not found.');
            }
            if ($gate->status !== 'active') {
                $this->fail('gate_id', 'Gate is not active (status: '.$gate->status.').');
            }
            if ($strictType && ! in_array($gate->gate_type, [$audience, 'both'], true)) {
                $this->fail('gate_id', 'This gate does not support '.$audience.' entry/exit.');
            }

            return $gate;
        }

        $compatible = SecurityGate::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->whereIn('gate_type', [$audience, 'both'])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->first();
        if ($compatible) {
            return $compatible;
        }
        if (SecurityGate::where('tenant_id', $tenantId)->exists()) {
            return SecurityGate::where('tenant_id', $tenantId)->where('status', 'active')->orderByDesc('is_default')->orderBy('name')->first()
                ?? $this->fail('gate_id', 'No active gate available.');
        }

        return null;
    }

    protected function checkOfflineDuplicate(string $tenantId, ?string $offlineUuid): ?SecurityGateLog
    {
        if (! $offlineUuid) {
            return null;
        }

        return SecurityGateLog::where('tenant_id', $tenantId)->where('offline_uuid', $offlineUuid)->first();
    }

    // ===== Student Entry / Exit =====

    public function recordStudentEntry(string $tenantId, array $data, User $actor): array
    {
        $identifier = $data['student_id'] ?? $data['student_code'] ?? $data['code'] ?? null;
        $student = $this->resolveStudent($tenantId, $identifier);
        $offlineUuid = $data['offline_uuid'] ?? null;
        if ($existing = $this->checkOfflineDuplicate($tenantId, $offlineUuid)) {
            return [
                'duplicate' => true,
                'beep' => 'success',
                'log_id' => $existing->id,
                'log' => $this->logPayload($existing),
                'message' => 'Offline event already synced.',
            ];
        }

        $occurred = $this->parseOccurredAt($data['occurred_at'] ?? null);
        $method = $data['method'] ?? 'manual';
        $gate = $this->resolveGate($tenantId, $data['gate_id'] ?? null, 'student');
        $setting = $this->settingRow($tenantId);
        $logDate = $occurred->toDateString();

        $pass = null;
        if (! empty($data['gate_pass_id'])) {
            if (! Str::isUuid($data['gate_pass_id'])) {
                $this->fail('gate_pass_id', 'Gate pass not found.');
            }
            $pass = SecurityGatePass::where('tenant_id', $tenantId)->find($data['gate_pass_id']);
            if (! $pass) {
                $this->fail('gate_pass_id', 'Gate pass not found.');
            }
            if (! $pass->is_reentry) {
                $this->fail('gate_pass_id', 'Only a re-entry gate pass can be used for entry.');
            }
            $this->validatePassForHolder($pass, 'student', $student->id, ['issued', 'approved']);
        }

        $lastLogToday = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('person_type', 'student')
            ->where('person_id', $student->id)
            ->where('log_date', $logDate)
            ->orderByDesc('occurred_at')
            ->orderByDesc('created_at')
            ->first();
        $isReentry = $pass !== null || ! empty($data['is_reentry']) || ($lastLogToday && $lastLogToday->log_type === 'exit');

        $status = 'normal';
        $lateLevel = null;
        if ($isReentry) {
            $status = 'reentry';
        } else {
            $startMinutes = $this->timeToMinutes($setting->school_start_time);
            [$isLate, $lateLevel] = $this->lateLevelFor(
                $occurred,
                $startMinutes,
                (int) $setting->late_grace_minutes,
                (int) $setting->very_late_minutes,
                (int) $setting->extremely_late_minutes
            );
            $status = $isLate ? 'late' : 'normal';
        }

        $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        $academic = $student->currentAcademic;
        $attendance = $this->syncStudentAttendance(
            $tenantId,
            $student,
            $academic,
            $isReentry ? 'reentry' : 'entry',
            $occurred,
            $method,
            $actor,
            (bool) $setting->auto_mark_attendance
        );

        $studentName = $student->name_en ?: $student->name_bn ?: $student->student_id;
        $meta = array_filter([
            'gate_code' => $gate?->code,
            'gate_name' => $gate?->name,
            'is_reentry' => $isReentry ? true : null,
            'late_minutes' => $status === 'late' ? max(0, ($occurred->hour * 60 + $occurred->minute) - $this->timeToMinutes($setting->school_start_time)) : null,
        ], fn ($value) => $value !== null);

        $log = SecurityGateLog::create([
            'tenant_id' => $tenantId,
            'person_type' => 'student',
            'person_id' => $student->id,
            'person_code' => $student->student_id,
            'person_name' => $studentName,
            'photo_url' => $student->photo_url,
            'school_class_id' => $academic?->school_class_id,
            'school_section_id' => $academic?->school_section_id,
            'class_name' => $academic?->schoolClass?->class_name,
            'section_name' => $academic?->schoolSection?->section_name,
            'roll_number' => $academic?->roll_number,
            'gate_id' => $gate?->id,
            'log_type' => 'entry',
            'method' => $method,
            'occurred_at' => $occurred,
            'log_date' => $logDate,
            'status' => $status,
            'late_level' => $lateLevel,
            'gate_pass_id' => $pass?->id,
            'attendance_synced' => (bool) ($attendance['synced'] ?? false),
            'attendance_id' => $attendance['id'] ?? null,
            'attendance_type' => $attendance['type'] ?? null,
            'is_primary_location' => true,
            'is_cross_location' => false,
            'offline_uuid' => $offlineUuid,
            'reason' => $data['reason'] ?? null,
            'notes' => $data['notes'] ?? null,
            'meta' => $meta ?: null,
            'created_by' => $actor->id,
        ]);

        if ($pass) {
            $this->markReentryPassUsed($pass, $log, $actor->id);
        }

        $slip = null;
        $monthlyCount = 0;
        $threshold = max(1, (int) $setting->late_parent_meeting_threshold);
        if ($status === 'late' && $setting->late_slip_required) {
            $slipData = $this->createSlipForLog($student, $log, $gate, $occurred, (string) $lateLevel, $data['reason'] ?? null, $actor, $setting);
            $slip = $slipData['slip'];
            $monthlyCount = $slipData['monthly_count'];
            $threshold = $slipData['threshold'];
        }

        $notified = 0;
        $parentIds = $this->studentParentUserIds($student);
        $guardian = $this->primaryGuardian($student);
        if ($status === 'late') {
            $variables = $this->parentVariables($student, $occurred, [
                'late_level' => $lateLevel,
                'late_level_label' => ucwords(str_replace('_', ' ', (string) $lateLevel)),
                'message' => sprintf('Your child %s arrived late at school at %s.', $studentName, $occurred->format('h:i A')),
            ]);
            if ($parentIds) {
                $result = $this->engine->trigger($tenantId, 'security.student.late_entry', $variables, ['user_ids' => $parentIds]);
                $notified += (int) ($result['queued'] ?? 0);
            }
            if ($notified === 0 && $guardian) {
                $notified += $this->queueGuardianDirect($tenantId, 'security.student.late_entry', $variables, $guardian);
            }
            if ($slip && $slip->parent_meeting_required) {
                $meetingVariables = array_merge($variables, [
                    'late_count' => $monthlyCount,
                    'threshold' => $threshold,
                    'month' => $occurred->format('F Y'),
                    'message' => sprintf('%s has been late %d times this month. A parent meeting is required.', $studentName, $monthlyCount),
                ]);
                $meetingRecipients = array_values(array_unique(array_merge($parentIds, $this->classTeacherUserIds($student))));
                if ($meetingRecipients) {
                    $this->engine->trigger($tenantId, 'security.student.late_threshold', $meetingVariables, ['user_ids' => $meetingRecipients]);
                }
                if (! $parentIds && $guardian) {
                    $this->queueGuardianDirect($tenantId, 'security.student.late_threshold', $meetingVariables, $guardian);
                }
            }
        } elseif ($setting->parent_entry_notification) {
            $variables = $this->parentVariables($student, $occurred, [
                'message' => sprintf('Your child %s entered school at %s.', $studentName, $occurred->format('h:i A')),
            ]);
            if ($parentIds) {
                $result = $this->engine->trigger($tenantId, 'security.student.entry', $variables, ['user_ids' => $parentIds]);
                $notified += (int) ($result['queued'] ?? 0);
            }
            if ($notified === 0 && $guardian) {
                $notified += $this->queueGuardianDirect($tenantId, 'security.student.entry', $variables, $guardian);
            }
        }

        if ($notified > 0) {
            $log->update(['parent_notified_at' => now()]);
            $log->refresh();
        }

        return [
            'duplicate' => false,
            'beep' => 'success',
            'display' => [
                'student_name' => $studentName,
                'student_code' => $student->student_id,
                'photo_url' => $student->photo_url,
                'class_name' => $academic?->schoolClass?->class_name,
                'section_name' => $academic?->schoolSection?->section_name,
                'roll_number' => $academic?->roll_number,
                'gate_name' => $gate?->name,
                'status' => $status,
                'late_level' => $lateLevel,
                'occurred_at' => $occurred->toIso8601String(),
            ],
            'log_id' => $log->id,
            'log' => $this->logPayload($log),
            'student' => $this->studentPayload($student),
            'gate' => $gate ? $this->gatePayload($gate) : null,
            'attendance' => $attendance,
            'late_slip' => $slip ? $this->lateSlipPayload($slip) : null,
            'gate_pass_number' => $pass?->pass_number,
            'parent_notified' => $notified > 0,
            'notifications_queued' => $notified,
            'message' => $status === 'late' ? 'Late entry recorded.' : ($isReentry ? 'Re-entry recorded.' : 'Entry recorded.'),
        ];
    }

    public function recordStudentExit(string $tenantId, array $data, User $actor): array
    {
        $identifier = $data['student_id'] ?? $data['student_code'] ?? $data['code'] ?? null;
        $student = $this->resolveStudent($tenantId, $identifier);
        $offlineUuid = $data['offline_uuid'] ?? null;
        if ($existing = $this->checkOfflineDuplicate($tenantId, $offlineUuid)) {
            return [
                'duplicate' => true,
                'beep' => 'success',
                'log_id' => $existing->id,
                'log' => $this->logPayload($existing),
                'message' => 'Offline event already synced.',
            ];
        }

        $occurred = $this->parseOccurredAt($data['occurred_at'] ?? null);
        $method = $data['method'] ?? 'manual';
        $gate = $this->resolveGate($tenantId, $data['gate_id'] ?? null, 'student');
        $setting = $this->settingRow($tenantId);
        $logDate = $occurred->toDateString();

        $pass = null;
        if (! empty($data['gate_pass_id'])) {
            if (! Str::isUuid($data['gate_pass_id'])) {
                $this->fail('gate_pass_id', 'Gate pass not found.');
            }
            $pass = SecurityGatePass::where('tenant_id', $tenantId)->find($data['gate_pass_id']);
            if (! $pass) {
                $this->fail('gate_pass_id', 'Gate pass not found.');
            }
            $this->validatePassForHolder($pass, 'student', $student->id, ['issued', 'approved']);
        }

        $endMinutes = $this->timeToMinutes($setting->school_end_time);
        $earlyBoundary = $endMinutes - max(0, (int) $setting->early_departure_grace_minutes);
        $exitMinutes = $occurred->hour * 60 + $occurred->minute;
        $status = 'normal';
        $exitType = 'normal';
        if ($pass) {
            $status = 'early_departure';
            $exitType = 'early_departure';
        } elseif ($exitMinutes < $earlyBoundary) {
            $status = 'unauthorized_exit';
            $exitType = 'unauthorized';
        }

        $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        $academic = $student->currentAcademic;
        $attendance = $this->syncStudentAttendance(
            $tenantId,
            $student,
            $academic,
            'exit',
            $occurred,
            $method,
            $actor,
            (bool) $setting->auto_mark_attendance
        );

        $studentName = $student->name_en ?: $student->name_bn ?: $student->student_id;
        $log = SecurityGateLog::create([
            'tenant_id' => $tenantId,
            'person_type' => 'student',
            'person_id' => $student->id,
            'person_code' => $student->student_id,
            'person_name' => $studentName,
            'photo_url' => $student->photo_url,
            'school_class_id' => $academic?->school_class_id,
            'school_section_id' => $academic?->school_section_id,
            'class_name' => $academic?->schoolClass?->class_name,
            'section_name' => $academic?->schoolSection?->section_name,
            'roll_number' => $academic?->roll_number,
            'gate_id' => $gate?->id,
            'log_type' => 'exit',
            'method' => $method,
            'occurred_at' => $occurred,
            'log_date' => $logDate,
            'status' => $status,
            'exit_type' => $exitType,
            'gate_pass_id' => $pass?->id,
            'attendance_synced' => (bool) ($attendance['synced'] ?? false),
            'attendance_id' => $attendance['id'] ?? null,
            'attendance_type' => $attendance['type'] ?? null,
            'is_primary_location' => true,
            'is_cross_location' => false,
            'left_by_bus' => $data['left_by_bus'] ?? null,
            'picked_by_parent' => $data['picked_by_parent'] ?? null,
            'offline_uuid' => $offlineUuid,
            'reason' => $data['reason'] ?? null,
            'notes' => $data['notes'] ?? null,
            'meta' => array_filter([
                'gate_code' => $gate?->code,
                'gate_name' => $gate?->name,
                'pass_type' => $pass?->pass_type,
            ], fn ($value) => $value !== null) ?: null,
            'created_by' => $actor->id,
        ]);

        if ($pass) {
            $this->markPassUsedOnExit($pass, $log, $actor->id);
        }

        $alerts = ['unauthorized_alert' => false, 'parent_notified' => false, 'notifications_queued' => 0];
        if ($status === 'unauthorized_exit' && $setting->unauthorized_exit_alert) {
            $variables = $this->parentVariables($student, $occurred, [
                'exit_time' => $occurred->format('h:i A'),
                'message' => sprintf('%s exited school without permission at %s.', $studentName, $occurred->format('h:i A')),
            ]);
            $recipients = array_values(array_unique(array_merge(
                $this->usersForRoles($tenantId, [
                    'school_admin', 'principal', 'vice_principal', 'security_manager',
                    'security_officer', 'security_guard', 'gate_staff', 'security_staff', 'class_teacher',
                ]),
                $this->classTeacherUserIds($student),
                $this->studentParentUserIds($student)
            )));
            $queued = 0;
            if ($recipients) {
                $result = $this->engine->trigger($tenantId, 'security.student.unauthorized_exit', $variables, ['user_ids' => $recipients]);
                $queued += (int) ($result['queued'] ?? 0);
            }
            if ($queued === 0 && ($guardian = $this->primaryGuardian($student))) {
                $queued += $this->queueGuardianDirect($tenantId, 'security.student.unauthorized_exit', $variables, $guardian);
            }
            $log->update([
                'alert_sent_at' => now(),
                'parent_notified_at' => $queued > 0 ? now() : null,
            ]);
            $log->refresh();
            $alerts = [
                'unauthorized_alert' => true,
                'parent_notified' => $queued > 0,
                'notifications_queued' => $queued,
            ];
        }

        return [
            'duplicate' => false,
            'beep' => 'success',
            'status' => $status,
            'exit_type' => $exitType,
            'exit_type_label' => ucwords(str_replace('_', ' ', $exitType)),
            'display' => [
                'student_name' => $studentName,
                'student_code' => $student->student_id,
                'photo_url' => $student->photo_url,
                'class_name' => $academic?->schoolClass?->class_name,
                'section_name' => $academic?->schoolSection?->section_name,
                'gate_name' => $gate?->name,
                'occurred_at' => $occurred->toIso8601String(),
            ],
            'log_id' => $log->id,
            'log' => $this->logPayload($log),
            'student' => $this->studentPayload($student),
            'gate' => $gate ? $this->gatePayload($gate) : null,
            'attendance' => $attendance,
            'alerts' => $alerts,
            'gate_pass_number' => $pass?->pass_number,
            'message' => $status === 'unauthorized_exit'
                ? 'Unauthorized exit recorded and alerts sent.'
                : ($status === 'early_departure' ? 'Early departure recorded with gate pass.' : 'Exit recorded.'),
        ];
    }

    protected function createSlipForLog(
        Student $student,
        SecurityGateLog $log,
        ?SecurityGate $gate,
        Carbon $occurred,
        string $lateLevel,
        ?string $reason,
        User $actor,
        SecurityGateSetting $setting
    ): array {
        $prefix = 'LS-'.$occurred->format('Ymd').'-';
        $slipNumber = $this->nextNumber(SecurityLateSlip::class, $student->tenant_id, 'slip_number', $prefix);
        $threshold = max(1, (int) $setting->late_parent_meeting_threshold);
        $monthStart = $occurred->copy()->startOfMonth()->toDateString();
        $monthEnd = $occurred->copy()->endOfMonth()->toDateString();
        $existingCount = SecurityLateSlip::where('tenant_id', $student->tenant_id)
            ->where('student_id', $student->id)
            ->whereBetween('slip_date', [$monthStart, $monthEnd])
            ->count();
        $monthlyCount = $existingCount + 1;
        $signature = $actor->name_en ?: $actor->name_bn ?: $actor->email;

        $slip = SecurityLateSlip::create([
            'tenant_id' => $student->tenant_id,
            'student_id' => $student->id,
            'gate_log_id' => $log->id,
            'gate_id' => $gate?->id,
            'slip_number' => $slipNumber,
            'slip_date' => $occurred->toDateString(),
            'arrival_time' => $occurred,
            'late_level' => $lateLevel,
            'reason' => $reason,
            'gate_staff_signature' => $signature,
            'issued_by' => $actor->id,
            'status' => SecurityLateSlip::STATUS_ISSUED,
            'parent_meeting_required' => $monthlyCount >= $threshold,
            'created_by' => $actor->id,
        ]);

        return ['slip' => $slip, 'monthly_count' => $monthlyCount, 'threshold' => $threshold];
    }

    // ===== Staff Entry / Exit =====

    public function recordStaffEntry(string $tenantId, array $data, User $actor): array
    {
        $staff = $this->resolveStaff($tenantId, $data);
        $offlineUuid = $data['offline_uuid'] ?? null;
        if ($existing = $this->checkOfflineDuplicate($tenantId, $offlineUuid)) {
            return [
                'duplicate' => true,
                'beep' => 'success',
                'log_id' => $existing->id,
                'log' => $this->logPayload($existing),
                'message' => 'Offline event already synced.',
            ];
        }

        $occurred = $this->parseOccurredAt($data['occurred_at'] ?? null);
        $method = $data['method'] ?? 'manual';
        $gate = $this->resolveGate($tenantId, $data['gate_id'] ?? null, 'staff');
        $setting = $this->settingRow($tenantId);
        $logDate = $occurred->toDateString();

        $startMinutes = $this->timeToMinutes($setting->staff_start_time);
        [$isLate, $lateLevel] = $this->lateLevelFor(
            $occurred,
            $startMinutes,
            (int) $setting->staff_late_grace_minutes,
            (int) $setting->very_late_minutes,
            (int) $setting->extremely_late_minutes
        );
        $status = $isLate ? 'late' : 'normal';
        $attendance = $this->syncTeacherAttendance($staff, 'entry', $occurred, $method, $actor, [
            'late' => $isLate,
            'academic_year_id' => $data['academic_year_id'] ?? null,
        ]);
        [$isPrimary, $isCross] = $this->locationFlags($tenantId, $staff, $gate);

        $log = SecurityGateLog::create([
            'tenant_id' => $tenantId,
            'person_type' => 'staff',
            'person_id' => $staff['staff_id'],
            'person_code' => $staff['staff_code'],
            'person_name' => $staff['staff_name'],
            'photo_url' => $staff['photo_url'] ?? null,
            'user_id' => $staff['user_id'],
            'teacher_id' => $staff['staff_type'] === 'teacher' ? $staff['staff_id'] : null,
            'employee_id' => $staff['staff_type'] === 'employee' ? $staff['staff_id'] : null,
            'department' => $staff['department'],
            'designation' => $staff['designation'],
            'gate_id' => $gate?->id,
            'log_type' => 'entry',
            'method' => $method,
            'occurred_at' => $occurred,
            'log_date' => $logDate,
            'status' => $status,
            'late_level' => $lateLevel,
            'attendance_synced' => (bool) ($attendance['synced'] ?? false),
            'attendance_id' => $attendance['id'] ?? null,
            'attendance_type' => $attendance['type'] ?? null,
            'is_primary_location' => $isPrimary,
            'is_cross_location' => $isCross,
            'offline_uuid' => $offlineUuid,
            'reason' => $data['reason'] ?? null,
            'notes' => $data['notes'] ?? null,
            'meta' => array_filter([
                'staff_type' => $staff['staff_type'],
                'gate_code' => $gate?->code,
                'late_minutes' => $isLate ? max(0, ($occurred->hour * 60 + $occurred->minute) - $startMinutes) : null,
            ], fn ($value) => $value !== null) ?: null,
            'created_by' => $actor->id,
        ]);

        $notified = 0;
        if ($isLate) {
            $recipients = array_values(array_unique(array_merge(
                $this->usersForRoles($tenantId, ['hr_manager', 'department_head', 'school_admin', 'principal']),
                $this->staffManagerUserIds($staff)
            )));
            if ($recipients) {
                $tenant = Tenant::find($tenantId);
                $result = $this->engine->trigger($tenantId, 'security.staff.late_entry', [
                    'staff_name' => $staff['staff_name'],
                    'employee_id' => $staff['staff_code'],
                    'department' => $staff['department'] ?? '',
                    'time' => $occurred->format('h:i A'),
                    'date' => $occurred->format('d M Y'),
                    'late_level' => $lateLevel,
                    'late_level_label' => ucwords(str_replace('_', ' ', (string) $lateLevel)),
                    'school_name' => $tenant?->name_en ?? '',
                    'message' => sprintf('%s reported late at %s.', $staff['staff_name'], $occurred->format('h:i A')),
                ], ['user_ids' => $recipients]);
                $notified = (int) ($result['queued'] ?? 0);
                $log->update(['alert_sent_at' => now()]);
                $log->refresh();
            }
        }

        return [
            'duplicate' => false,
            'beep' => 'success',
            'status' => $status,
            'late_level' => $lateLevel,
            'display' => [
                'staff_name' => $staff['staff_name'],
                'staff_code' => $staff['staff_code'],
                'staff_type' => $staff['staff_type'],
                'photo_url' => $staff['photo_url'] ?? null,
                'department' => $staff['department'],
                'designation' => $staff['designation'],
                'gate_name' => $gate?->name,
                'status' => $status,
                'late_level' => $lateLevel,
                'occurred_at' => $occurred->toIso8601String(),
            ],
            'log_id' => $log->id,
            'log' => $this->logPayload($log),
            'staff' => $this->staffPayload($staff),
            'gate' => $gate ? $this->gatePayload($gate) : null,
            'attendance' => $attendance,
            'notifications_queued' => $notified,
            'message' => $isLate ? 'Staff late entry recorded.' : 'Staff entry recorded.',
        ];
    }

    public function recordStaffExit(string $tenantId, array $data, User $actor): array
    {
        $staff = $this->resolveStaff($tenantId, $data);
        $offlineUuid = $data['offline_uuid'] ?? null;
        if ($existing = $this->checkOfflineDuplicate($tenantId, $offlineUuid)) {
            return [
                'duplicate' => true,
                'beep' => 'success',
                'log_id' => $existing->id,
                'log' => $this->logPayload($existing),
                'message' => 'Offline event already synced.',
            ];
        }

        $occurred = $this->parseOccurredAt($data['occurred_at'] ?? null);
        $method = $data['method'] ?? 'manual';
        $gate = $this->resolveGate($tenantId, $data['gate_id'] ?? null, 'staff');
        $setting = $this->settingRow($tenantId);
        $logDate = $occurred->toDateString();

        $pass = null;
        if (! empty($data['gate_pass_id'])) {
            if (! Str::isUuid($data['gate_pass_id'])) {
                $this->fail('gate_pass_id', 'Gate pass not found.');
            }
            $pass = SecurityGatePass::where('tenant_id', $tenantId)->find($data['gate_pass_id']);
            if (! $pass) {
                $this->fail('gate_pass_id', 'Gate pass not found.');
            }
            $this->validatePassForHolder($pass, 'staff', $staff['staff_id'], ['issued', 'approved']);
        }

        $entryLog = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('person_type', 'staff')
            ->where('person_id', $staff['staff_id'])
            ->where('log_date', $logDate)
            ->where('log_type', 'entry')
            ->orderByDesc('occurred_at')
            ->first();
        $entryAt = $entryLog?->occurred_at;
        if (! $entryAt && $staff['staff_type'] === 'teacher') {
            $teacherAttendance = TeacherAttendance::where('tenant_id', $tenantId)
                ->where('teacher_id', $staff['staff_id'])
                ->where('attendance_date', $logDate)
                ->first();
            if ($teacherAttendance?->check_in_time) {
                $entryAt = Carbon::parse($logDate.' '.$teacherAttendance->check_in_time->format('H:i:s'));
            }
        }
        $workHours = null;
        if ($entryAt && $occurred->getTimestamp() > $entryAt->getTimestamp()) {
            $workHours = round(($occurred->getTimestamp() - $entryAt->getTimestamp()) / 3600, 2);
        }
        $standardHours = (float) ($setting->working_hours_standard ?: 8);
        $overtimeHours = $workHours !== null ? max(0, round($workHours - $standardHours, 2)) : null;

        $endMinutes = $this->timeToMinutes($setting->staff_end_time);
        $earlyBoundary = $endMinutes - max(0, (int) $setting->early_departure_grace_minutes);
        $afterBoundary = $endMinutes + max(0, (int) $setting->staff_overtime_after_minutes);
        $exitMinutes = $occurred->hour * 60 + $occurred->minute;

        $status = 'normal';
        $exitType = 'normal';
        $approvedEarly = false;
        $earlyDeparture = false;
        $afterHours = false;
        if ($exitMinutes < $earlyBoundary) {
            $status = 'early_departure';
            $exitType = 'early_departure';
            $earlyDeparture = true;
            $approvedEarly = $pass !== null;
        } elseif ($exitMinutes > $afterBoundary) {
            $status = 'after_hours_exit';
            $exitType = 'normal';
            $afterHours = true;
        }
        $halfDay = $earlyDeparture && $workHours !== null && $workHours < ($standardHours / 2);
        [$isPrimary, $isCross] = $this->locationFlags($tenantId, $staff, $gate);

        $attendanceExtra = [
            'work_hours' => $workHours,
            'overtime_hours' => $overtimeHours,
        ];
        if ($halfDay) {
            $attendanceExtra['status'] = 'half_day';
        }
        $attendance = $this->syncTeacherAttendance($staff, 'exit', $occurred, $method, $actor, $attendanceExtra);

        $log = SecurityGateLog::create([
            'tenant_id' => $tenantId,
            'person_type' => 'staff',
            'person_id' => $staff['staff_id'],
            'person_code' => $staff['staff_code'],
            'person_name' => $staff['staff_name'],
            'photo_url' => $staff['photo_url'] ?? null,
            'user_id' => $staff['user_id'],
            'teacher_id' => $staff['staff_type'] === 'teacher' ? $staff['staff_id'] : null,
            'employee_id' => $staff['staff_type'] === 'employee' ? $staff['staff_id'] : null,
            'department' => $staff['department'],
            'designation' => $staff['designation'],
            'gate_id' => $gate?->id,
            'log_type' => 'exit',
            'method' => $method,
            'occurred_at' => $occurred,
            'log_date' => $logDate,
            'status' => $status,
            'exit_type' => $exitType,
            'gate_pass_id' => $pass?->id,
            'attendance_synced' => (bool) ($attendance['synced'] ?? false),
            'attendance_id' => $attendance['id'] ?? null,
            'attendance_type' => $attendance['type'] ?? null,
            'is_primary_location' => $isPrimary,
            'is_cross_location' => $isCross,
            'work_hours' => $workHours,
            'overtime_hours' => $overtimeHours,
            'offline_uuid' => $offlineUuid,
            'reason' => $data['reason'] ?? null,
            'notes' => $data['notes'] ?? null,
            'meta' => array_filter([
                'staff_type' => $staff['staff_type'],
                'gate_code' => $gate?->code,
                'half_day' => $halfDay ? true : null,
                'early_approved' => $earlyDeparture ? $approvedEarly : null,
                'pass_type' => $pass?->pass_type,
            ], fn ($value) => $value !== null) ?: null,
            'created_by' => $actor->id,
        ]);

        if ($pass) {
            $this->markPassUsedOnExit($pass, $log, $actor->id);
        }

        $notified = 0;
        if ($earlyDeparture && ! $approvedEarly) {
            $recipients = array_values(array_unique(array_merge(
                $this->usersForRoles($tenantId, ['department_head', 'hr_manager', 'school_admin', 'principal']),
                $this->staffManagerUserIds($staff)
            )));
            if ($recipients) {
                $tenant = Tenant::find($tenantId);
                $result = $this->engine->trigger($tenantId, 'security.staff.early_exit', [
                    'staff_name' => $staff['staff_name'],
                    'employee_id' => $staff['staff_code'],
                    'department' => $staff['department'] ?? '',
                    'time' => $occurred->format('h:i A'),
                    'date' => $occurred->format('d M Y'),
                    'work_hours' => $workHours !== null ? (string) $workHours : '',
                    'half_day' => $halfDay ? 'yes' : 'no',
                    'school_name' => $tenant?->name_en ?? '',
                    'message' => sprintf('%s left early at %s without approved gate pass.', $staff['staff_name'], $occurred->format('h:i A')),
                ], ['user_ids' => $recipients]);
                $notified += (int) ($result['queued'] ?? 0);
                $log->update(['alert_sent_at' => now()]);
            }
        } elseif ($afterHours) {
            $recipients = $this->usersForRoles($tenantId, [
                'security_manager', 'security_officer', 'security_guard', 'gate_staff', 'security_staff',
            ]);
            if ($recipients) {
                $tenant = Tenant::find($tenantId);
                $result = $this->engine->trigger($tenantId, 'security.staff.after_hours_exit', [
                    'staff_name' => $staff['staff_name'],
                    'employee_id' => $staff['staff_code'],
                    'department' => $staff['department'] ?? '',
                    'time' => $occurred->format('h:i A'),
                    'date' => $occurred->format('d M Y'),
                    'work_hours' => $workHours !== null ? (string) $workHours : '',
                    'overtime_hours' => $overtimeHours !== null ? (string) $overtimeHours : '',
                    'school_name' => $tenant?->name_en ?? '',
                    'message' => sprintf('%s exited after hours at %s (overtime %s hrs).', $staff['staff_name'], $occurred->format('h:i A'), $overtimeHours ?? 0),
                ], ['user_ids' => $recipients]);
                $notified += (int) ($result['queued'] ?? 0);
                $log->update(['alert_sent_at' => now()]);
            }
        }
        if ($log->alert_sent_at || $notified > 0) {
            $log->refresh();
        }

        return [
            'duplicate' => false,
            'beep' => 'success',
            'status' => $status,
            'exit_type' => $exitType,
            'exit_type_label' => ucwords(str_replace('_', ' ', $exitType)),
            'work_hours' => $workHours,
            'overtime_hours' => $overtimeHours,
            'half_day' => $halfDay,
            'display' => [
                'staff_name' => $staff['staff_name'],
                'staff_code' => $staff['staff_code'],
                'staff_type' => $staff['staff_type'],
                'photo_url' => $staff['photo_url'] ?? null,
                'department' => $staff['department'],
                'designation' => $staff['designation'],
                'gate_name' => $gate?->name,
                'occurred_at' => $occurred->toIso8601String(),
            ],
            'log_id' => $log->id,
            'log' => $this->logPayload($log),
            'staff' => $this->staffPayload($staff),
            'gate' => $gate ? $this->gatePayload($gate) : null,
            'attendance' => $attendance,
            'alerts' => [
                'early_exit_alert' => $earlyDeparture && ! $approvedEarly,
                'after_hours_alert' => $afterHours,
                'notifications_queued' => $notified,
            ],
            'gate_pass_number' => $pass?->pass_number,
            'message' => $status === 'early_departure'
                ? 'Early departure recorded.'
                : ($status === 'after_hours_exit' ? 'After hours exit recorded with overtime.' : 'Staff exit recorded.'),
        ];
    }

    protected function locationFlags(string $tenantId, array $staff, ?SecurityGate $gate): array
    {
        if (! $gate) {
            return [null, false];
        }
        $assignment = SecurityStaffLocationAssignment::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($where) use ($staff) {
                if ($staff['user_id']) {
                    $where->orWhere('user_id', $staff['user_id']);
                }
                $where->orWhere('staff_id', $staff['staff_id']);
            })
            ->orderByDesc('effective_from')
            ->first();
        if ($assignment && $assignment->primary_gate_id) {
            $isPrimary = $assignment->primary_gate_id === $gate->id;

            return [$isPrimary, ! $isPrimary];
        }
        if ($gate->is_default) {
            return [true, false];
        }

        return [null, false];
    }

    // ===== Offline Sync =====

    public function syncOffline(string $tenantId, array $events, User $actor): array
    {
        $results = [];
        $synced = 0;
        $duplicate = 0;
        $failed = 0;

        foreach (array_values($events) as $index => $event) {
            $offlineUuid = $event['offline_uuid'] ?? null;
            $eventType = $event['event_type'] ?? null;
            try {
                if (! $offlineUuid) {
                    $this->fail('offline_uuid', 'Offline UUID is required.');
                }
                if ($existing = $this->checkOfflineDuplicate($tenantId, $offlineUuid)) {
                    $duplicate++;
                    $results[] = [
                        'index' => $index,
                        'offline_uuid' => $offlineUuid,
                        'event_type' => $eventType,
                        'status' => 'duplicate',
                        'log_id' => $existing->id,
                        'log' => $this->logPayload($existing),
                    ];
                    continue;
                }
                $payload = is_array($event['payload'] ?? null) ? $event['payload'] : $event;
                $payload['offline_uuid'] = $offlineUuid;
                $result = match ($eventType) {
                    'student_entry' => $this->recordStudentEntry($tenantId, $payload, $actor),
                    'student_exit' => $this->recordStudentExit($tenantId, $payload, $actor),
                    'staff_entry' => $this->recordStaffEntry($tenantId, $payload, $actor),
                    'staff_exit' => $this->recordStaffExit($tenantId, $payload, $actor),
                    default => throw ValidationException::withMessages(['event_type' => 'Unsupported offline event type.']),
                };
                if (! empty($result['duplicate'])) {
                    $duplicate++;
                    $status = 'duplicate';
                } else {
                    $synced++;
                    $status = 'synced';
                }
                $results[] = [
                    'index' => $index,
                    'offline_uuid' => $offlineUuid,
                    'event_type' => $eventType,
                    'status' => $status,
                    'log_id' => $result['log_id'] ?? null,
                    'beep' => $result['beep'] ?? 'success',
                    'log' => $result['log'] ?? null,
                ];
            } catch (ValidationException $e) {
                $failed++;
                $results[] = [
                    'index' => $index,
                    'offline_uuid' => $offlineUuid,
                    'event_type' => $eventType,
                    'status' => 'failed',
                    'errors' => $e->errors(),
                ];
            } catch (\Throwable $e) {
                $failed++;
                $results[] = [
                    'index' => $index,
                    'offline_uuid' => $offlineUuid,
                    'event_type' => $eventType,
                    'status' => 'failed',
                    'message' => $e->getMessage(),
                ];
            }
        }

        return [
            'total' => count($events),
            'synced' => $synced,
            'duplicate' => $duplicate,
            'failed' => $failed,
            'results' => $results,
        ];
    }
}
