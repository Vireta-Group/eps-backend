<?php

namespace App\Services\Security\Concerns;

use App\Models\AcademicYear;
use App\Models\ClassTeacherAssignment;
use App\Models\Department;
use App\Models\Employee;
use App\Models\SchoolSection;
use App\Models\SecurityGate;
use App\Models\SecurityGateLog;
use App\Models\SecurityGatePass;
use App\Models\SecurityGatePassEvent;
use App\Models\SecurityGateSetting;
use App\Models\SecurityLateSlip;
use App\Models\SecurityStudentRelease;
use App\Models\Student;
use App\Models\StudentAcademicHistory;
use App\Models\StudentAttendance;
use App\Models\StudentGuardian;
use App\Models\StudentParent;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait SecurityGateHelpers
{
    protected function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    protected function settingRow(string $tenantId): SecurityGateSetting
    {
        $setting = SecurityGateSetting::where('tenant_id', $tenantId)->first();
        if (! $setting) {
            $setting = SecurityGateSetting::create(['tenant_id' => $tenantId] + SecurityGateSetting::DEFAULTS);
        }

        return $setting;
    }

    protected function formatTimeValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $string = (string) $value;

        return strlen($string) >= 5 ? substr($string, 0, 5) : $string;
    }

    protected function timeToMinutes($value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $string = $this->formatTimeValue($value);
        $parts = explode(':', $string);

        return ((int) ($parts[0] ?? 0)) * 60 + ((int) ($parts[1] ?? 0));
    }

    protected function parseOccurredAt($value): Carbon
    {
        if ($value === null || $value === '') {
            return now();
        }

        if ($value instanceof Carbon) {
            return $value->copy();
        }

        return Carbon::parse($value);
    }

    /**
     * @return array{0: bool, 1: ?string}
     */
    protected function lateLevelFor(Carbon $occurred, int $startMinutes, int $graceMinutes, int $veryLateMinutes, int $extremelyLateMinutes): array
    {
        $arrival = $occurred->hour * 60 + $occurred->minute;
        $diff = $arrival - $startMinutes;

        if ($diff <= $graceMinutes) {
            return [false, null];
        }

        $veryLateMinutes = max($veryLateMinutes, $graceMinutes + 1);
        $extremelyLateMinutes = max($extremelyLateMinutes, $veryLateMinutes + 1);

        if ($diff < $veryLateMinutes) {
            return [true, 'late'];
        }

        if ($diff < $extremelyLateMinutes) {
            return [true, 'very_late'];
        }

        return [true, 'extremely_late'];
    }

    protected function gatePayload(SecurityGate $gate): array
    {
        $data = $gate->toArray();
        $data['gate_type_label'] = SecurityGate::TYPES[$gate->gate_type] ?? $gate->gate_type;
        $data['location_type_label'] = SecurityGate::LOCATION_TYPES[$gate->location_type] ?? $gate->location_type;
        $data['status_label'] = ucfirst((string) $gate->status);

        return $data;
    }

    protected function logPayload(SecurityGateLog $log): array
    {
        $log->loadMissing('gate');
        $data = $log->toArray();
        $data['gate_name'] = $log->gate?->name;
        $data['gate_code'] = $log->gate?->code;
        $data['status_label'] = ucwords(str_replace('_', ' ', (string) $log->status));
        $data['late_level_label'] = $log->late_level ? ucwords(str_replace('_', ' ', $log->late_level)) : null;
        $data['exit_type_label'] = $log->exit_type ? ucwords(str_replace('_', ' ', $log->exit_type)) : null;
        $data['method_label'] = strtoupper((string) $log->method) === 'RFID' ? 'RFID' : ucfirst((string) $log->method);

        return $data;
    }

    protected function lateSlipPayload(SecurityLateSlip $slip): array
    {
        $slip->loadMissing(['student', 'gateLog', 'gate']);
        $data = $slip->toArray();
        $data['student_name'] = $slip->student?->name_en ?: $slip->student?->name_bn ?: $slip->student?->student_id;
        $data['student_code'] = $slip->student?->student_id;
        $data['class_name'] = $slip->gateLog?->class_name;
        $data['section_name'] = $slip->gateLog?->section_name;
        $data['gate_name'] = $slip->gate?->name;
        $data['status_label'] = ucfirst((string) $slip->status);

        return $data;
    }

    protected function releasePayload(SecurityStudentRelease $release): array
    {
        $release->loadMissing(['student', 'gatePass']);
        $data = $release->toArray();
        $data['student_name'] = $release->student?->name_en ?: $release->student?->name_bn ?: $release->student?->student_id;
        $data['student_code'] = $release->student?->student_id;
        $data['pass_number'] = $release->gatePass?->pass_number;

        return $data;
    }

    protected function studentPayload(Student $student, bool $withGuardians = true): array
    {
        $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        if ($withGuardians) {
            $student->loadMissing('guardians');
        }

        $academic = $student->currentAcademic;
        $guardians = [];
        if ($withGuardians) {
            foreach ($student->guardians as $guardian) {
                $guardians[] = [
                    'id' => $guardian->id,
                    'name_en' => $guardian->name_en,
                    'name_bn' => $guardian->name_bn,
                    'guardian_type' => $guardian->guardian_type,
                    'mobile' => $guardian->mobile,
                    'email' => $guardian->email,
                    'is_primary' => (bool) $guardian->is_primary,
                ];
            }
        }

        return [
            'id' => $student->id,
            'student_id' => $student->student_id,
            'name_en' => $student->name_en,
            'name_bn' => $student->name_bn,
            'name' => $student->name_en ?: $student->name_bn ?: $student->student_id,
            'photo_url' => $student->photo_url,
            'mobile' => $student->mobile,
            'email' => $student->email,
            'academic_year_id' => $academic?->academic_year_id,
            'school_class_id' => $academic?->school_class_id,
            'school_section_id' => $academic?->school_section_id,
            'class_name' => $academic?->schoolClass?->class_name,
            'section_name' => $academic?->schoolSection?->section_name,
            'roll_number' => $academic?->roll_number,
            'guardians' => $guardians,
        ];
    }

    protected function resolveStudent(string $tenantId, ?string $identifier): Student
    {
        $identifier = trim((string) $identifier);
        if ($identifier === '') {
            $this->fail('student', 'Student identifier is required.');
        }

        $student = Student::where('tenant_id', $tenantId)
            ->where(function ($query) use ($identifier) {
                if (Str::isUuid($identifier)) {
                    $query->orWhere('id', $identifier);
                }
                $query->orWhere('student_id', $identifier);
            })
            ->first();

        if (! $student) {
            $this->fail('student', 'Student not found.');
        }

        return $student;
    }

    protected function resolveStaff(string $tenantId, array $data): array
    {
        $type = $data['staff_type'] ?? null;
        $staffId = $data['staff_id'] ?? null;
        $code = $data['staff_code'] ?? $data['code'] ?? null;
        $userId = $data['user_id'] ?? null;
        $userCandidates = [];

        if ($userId && Str::isUuid($userId)) {
            $userCandidates[] = $userId;
        }
        if ($staffId && ! Str::isUuid($staffId) && ! $code) {
            $code = $staffId;
        }
        if ($code) {
            if (Str::isUuid($code)) {
                $userCandidates[] = $code;
            }
            $foundUser = User::where('tenant_id', $tenantId)
                ->where(function ($query) use ($code) {
                    $query->where('username', $code)
                        ->orWhere('email', $code)
                        ->orWhere('phone', $code);
                })
                ->first();
            if ($foundUser) {
                $userCandidates[] = $foundUser->id;
            }
        }
        $userCandidates = array_values(array_unique($userCandidates));
        $types = $type && in_array($type, ['teacher', 'employee'], true) ? [$type] : ['teacher', 'employee'];

        foreach ($types as $staffType) {
            $modelClass = $staffType === 'teacher' ? Teacher::class : Employee::class;
            $query = $modelClass::where('tenant_id', $tenantId);
            $query->where(function ($where) use ($staffId, $code, $userCandidates) {
                $hasCondition = false;
                if ($staffId) {
                    if (Str::isUuid($staffId)) {
                        $where->orWhere('id', $staffId)->orWhere('user_id', $staffId);
                    } else {
                        $where->orWhere('employee_id', $staffId);
                    }
                    $hasCondition = true;
                }
                if ($code) {
                    $where->orWhere('employee_id', $code);
                    $hasCondition = true;
                }
                foreach ($userCandidates as $candidate) {
                    $where->orWhere('user_id', $candidate);
                    $hasCondition = true;
                }
                if (! $hasCondition) {
                    $where->whereRaw('1 = 0');
                }
            });
            $model = $query->first();
            if (! $model) {
                continue;
            }
            $model->loadMissing('user');
            $user = $model->user;
            $department = null;
            if ($staffType === 'teacher') {
                $department = $model->department;
            } else {
                $model->loadMissing('department');
                $department = $model->department?->name_en ?? $model->department?->name_bn ?? $model->work_location;
            }

            return [
                'staff_type' => $staffType,
                'staff_id' => $model->id,
                'user_id' => $model->user_id,
                'staff_code' => $model->employee_id,
                'staff_name' => $user?->name_en ?: $user?->name_bn ?: $model->employee_id,
                'photo_url' => $user?->profile_photo_url,
                'department' => $department,
                'designation' => $model->designation,
                'model' => $model,
                'user' => $user,
            ];
        }

        $this->fail('staff', 'Staff member not found.');
    }

    protected function staffPayload(array $staff): array
    {
        return [
            'staff_type' => $staff['staff_type'],
            'staff_id' => $staff['staff_id'],
            'user_id' => $staff['user_id'],
            'staff_code' => $staff['staff_code'],
            'staff_name' => $staff['staff_name'],
            'photo_url' => $staff['photo_url'] ?? null,
            'department' => $staff['department'] ?? null,
            'designation' => $staff['designation'] ?? null,
        ];
    }

    protected function studentParentUserIds(Student $student): array
    {
        return StudentParent::where('student_id', $student->id)
            ->where('status', 'active')
            ->pluck('user_id')
            ->unique()
            ->values()
            ->all();
    }

    protected function primaryGuardian(Student $student): ?StudentGuardian
    {
        return StudentGuardian::where('student_id', $student->id)
            ->orderByDesc('is_primary')
            ->first();
    }

    protected function classTeacherUserIds(Student $student): array
    {
        $student->loadMissing('currentAcademic');
        $sectionId = $student->currentAcademic?->school_section_id;
        if (! $sectionId) {
            return [];
        }
        $teacherIds = [];
        $section = SchoolSection::where('tenant_id', $student->tenant_id)->find($sectionId);
        if ($section?->class_teacher_id) {
            $teacherIds[] = $section->class_teacher_id;
        }
        $assignmentIds = ClassTeacherAssignment::where('tenant_id', $student->tenant_id)
            ->where('school_section_id', $sectionId)
            ->where('is_active', true)
            ->pluck('teacher_id')
            ->all();
        $teacherIds = array_values(array_unique(array_merge($teacherIds, $assignmentIds)));
        if (! $teacherIds) {
            return [];
        }

        return Teacher::where('tenant_id', $student->tenant_id)
            ->whereIn('id', $teacherIds)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->unique()
            ->values()
            ->all();
    }

    protected function usersForRoles(string $tenantId, array $slugs, array $userTypes = []): array
    {
        $userTypes = array_values(array_unique(array_merge(['super_admin', 'tenant_admin', 'admin'], $userTypes)));
        $ids = User::where('tenant_id', $tenantId)
            ->whereIn('user_type', $userTypes)
            ->pluck('id')
            ->all();
        if ($slugs) {
            $roleUsers = User::where('tenant_id', $tenantId)
                ->whereHas('roles', fn ($query) => $query->whereIn('slug', $slugs))
                ->pluck('id')
                ->all();
            $ids = array_merge($ids, $roleUsers);
        }

        return array_values(array_unique($ids));
    }

    protected function staffManagerUserIds(array $staff): array
    {
        $ids = [];
        $model = $staff['model'] ?? null;
        if (! $model || ($staff['staff_type'] ?? null) !== 'employee') {
            return $ids;
        }
        $tenantId = $model->tenant_id;
        $managerId = $model->reporting_manager_id ?? null;
        if ($managerId && Str::isUuid($managerId)) {
            $managerUser = User::where('tenant_id', $tenantId)->find($managerId);
            if ($managerUser) {
                $ids[] = $managerUser->id;
            }
            $managerEmployee = Employee::where('tenant_id', $tenantId)->find($managerId);
            if ($managerEmployee?->user_id) {
                $ids[] = $managerEmployee->user_id;
            }
        }
        $departmentId = $model->department_id ?? null;
        if ($departmentId) {
            $department = Department::where('tenant_id', $tenantId)->find($departmentId);
            $headId = $department?->head_id;
            if ($headId && Str::isUuid($headId)) {
                $headUser = User::where('tenant_id', $tenantId)->find($headId);
                if ($headUser) {
                    $ids[] = $headUser->id;
                }
                $headEmployee = Employee::where('tenant_id', $tenantId)->find($headId);
                if ($headEmployee?->user_id) {
                    $ids[] = $headEmployee->user_id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    protected function queueGuardianDirect(string $tenantId, string $eventKey, array $variables, StudentGuardian $guardian): int
    {
        $queued = 0;
        $phone = trim((string) $guardian->mobile);
        $email = trim((string) $guardian->email);

        foreach (['sms', 'email'] as $channel) {
            if ($channel === 'sms' && $phone === '') {
                continue;
            }
            if ($channel === 'email' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            try {
                $notification = $this->dispatcher->queue(
                    $tenantId,
                    $eventKey,
                    $channel,
                    $variables,
                    null,
                    'guardian',
                    $phone !== '' ? $phone : null,
                    $email !== '' ? $email : null
                );
                if ($notification !== null) {
                    $queued++;
                }
            } catch (\Throwable $e) {
                // Keep gate operations running even if notification delivery queue fails.
            }
        }

        return $queued;
    }

    protected function parentVariables(Student $student, Carbon $occurred, array $extra = []): array
    {
        $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        $tenant = Tenant::find($student->tenant_id);
        $guardian = $this->primaryGuardian($student);

        return array_merge([
            'student_name' => $student->name_en ?: $student->name_bn ?: $student->student_id,
            'student_code' => $student->student_id,
            'time' => $occurred->format('h:i A'),
            'date' => $occurred->format('d M Y'),
            'class' => $student->currentAcademic?->schoolClass?->class_name ?? '',
            'section' => $student->currentAcademic?->schoolSection?->section_name ?? '',
            'roll' => (string) ($student->currentAcademic?->roll_number ?? ''),
            'school_name' => $tenant?->name_en ?? '',
            'guardian_name' => $guardian?->name_en ?: $guardian?->name_bn ?: '',
        ], $extra);
    }

    protected function syncStudentAttendance(
        string $tenantId,
        Student $student,
        ?StudentAcademicHistory $academic,
        string $mode,
        Carbon $occurred,
        string $method,
        User $actor,
        bool $createIfMissing = true
    ): array {
        try {
            if (! $academic || ! $academic->academic_year_id || ! $academic->school_class_id || ! $academic->school_section_id) {
                return ['synced' => false, 'id' => null, 'type' => null];
            }
            $date = $occurred->toDateString();
            $attendance = StudentAttendance::where('tenant_id', $tenantId)
                ->where('student_id', $student->id)
                ->where('attendance_date', $date)
                ->whereNull('period_id')
                ->first();

            if (! $attendance) {
                if (! $createIfMissing) {
                    return ['synced' => false, 'id' => null, 'type' => null];
                }
                $attendance = new StudentAttendance([
                    'tenant_id' => $tenantId,
                    'student_id' => $student->id,
                    'academic_year_id' => $academic->academic_year_id,
                    'school_class_id' => $academic->school_class_id,
                    'school_section_id' => $academic->school_section_id,
                    'attendance_date' => $date,
                    'status' => StudentAttendance::STATUS_PRESENT,
                ]);
            }

            if ($mode === 'exit') {
                $attendance->departure_time = $occurred->format('H:i:s');
                if (! $attendance->exists) {
                    $attendance->status = StudentAttendance::STATUS_PRESENT;
                }
            } elseif ($mode === 'reentry') {
                if (! $attendance->exists) {
                    $attendance->arrival_time = $occurred->format('H:i:s');
                }
                $attendance->status = StudentAttendance::STATUS_PRESENT;
            } else {
                if (! $attendance->arrival_time) {
                    $attendance->arrival_time = $occurred->format('H:i:s');
                }
                $attendance->status = StudentAttendance::STATUS_PRESENT;
                $attendance->academic_year_id = $academic->academic_year_id;
                $attendance->school_class_id = $academic->school_class_id;
                $attendance->school_section_id = $academic->school_section_id;
            }
            $attendance->source = $method;
            $attendance->marked_by = $actor->id;
            $attendance->created_by = $attendance->created_by ?: $actor->id;
            $attendance->save();

            return ['synced' => true, 'id' => $attendance->id, 'type' => 'student_attendance'];
        } catch (\Throwable $e) {
            return ['synced' => false, 'id' => null, 'type' => null, 'error' => $e->getMessage()];
        }
    }

    protected function syncTeacherAttendance(array $staff, string $mode, Carbon $occurred, string $method, User $actor, array $extra = []): array
    {
        if (($staff['staff_type'] ?? null) !== 'teacher' || empty($staff['staff_id'])) {
            return ['synced' => false, 'id' => null, 'type' => null];
        }
        try {
            $tenantId = $staff['model']->tenant_id;
            $date = $occurred->toDateString();
            $attendance = TeacherAttendance::where('tenant_id', $tenantId)
                ->where('teacher_id', $staff['staff_id'])
                ->where('attendance_date', $date)
                ->first();

            $status = $extra['status'] ?? null;
            $isLate = $extra['late'] ?? false;
            $academicYearId = $extra['academic_year_id'] ?? null;
            if ($academicYearId === null) {
                $academicYearId = AcademicYear::where('tenant_id', $tenantId)->where('is_current', true)->value('id');
            }

            if (! $attendance) {
                $attendance = new TeacherAttendance([
                    'tenant_id' => $tenantId,
                    'teacher_id' => $staff['staff_id'],
                    'academic_year_id' => $academicYearId,
                    'attendance_date' => $date,
                    'status' => $status ?: ($isLate ? 'late' : 'present'),
                    'source' => $method,
                    'marked_by' => $actor->id,
                    'created_by' => $actor->id,
                ]);
            }

            if ($mode === 'entry') {
                if (! $attendance->check_in_time) {
                    $attendance->check_in_time = $occurred->format('H:i:s');
                    $attendance->status = $status ?: ($isLate ? 'late' : 'present');
                }
                if (! $attendance->academic_year_id && $academicYearId) {
                    $attendance->academic_year_id = $academicYearId;
                }
                $attendance->source = $method;
                $attendance->marked_by = $actor->id;
            } else {
                $attendance->check_out_time = $occurred->format('H:i:s');
                if (array_key_exists('work_hours', $extra) && $extra['work_hours'] !== null) {
                    $attendance->work_hours = $extra['work_hours'];
                }
                if (array_key_exists('overtime_hours', $extra) && $extra['overtime_hours'] !== null) {
                    $attendance->overtime_hours = $extra['overtime_hours'];
                }
                if ($status) {
                    $attendance->status = $status;
                }
                if (! $attendance->check_in_time) {
                    $attendance->check_in_time = $occurred->format('H:i:s');
                }
            }
            $attendance->save();

            return ['synced' => true, 'id' => $attendance->id, 'type' => 'teacher_attendance'];
        } catch (\Throwable $e) {
            return ['synced' => false, 'id' => null, 'type' => null, 'error' => $e->getMessage()];
        }
    }

    protected function validatePassForHolder(
        SecurityGatePass $pass,
        string $holderType,
        string $holderId,
        array $statuses = ['approved', 'issued']
    ): SecurityGatePass {
        if ($pass->holder_type !== $holderType || $pass->holder_id !== $holderId) {
            $this->fail('gate_pass_id', 'Gate pass does not belong to this person.');
        }
        if ($pass->expires_at && $pass->expires_at->isPast()) {
            if (in_array($pass->status, ['pending', 'approved', 'issued'], true)) {
                $pass->update(['status' => SecurityGatePass::STATUS_EXPIRED]);
                SecurityGatePassEvent::create([
                    'tenant_id' => $pass->tenant_id,
                    'gate_pass_id' => $pass->id,
                    'event_type' => 'expired',
                    'actor_id' => null,
                    'notes' => 'Auto expired on scan.',
                ]);
            }
            $this->fail('gate_pass_id', 'Gate pass has expired.');
        }
        if (! in_array($pass->status, $statuses, true)) {
            $this->fail('gate_pass_id', 'Gate pass is not valid for this action (status: '.$pass->status.').');
        }

        return $pass;
    }

    protected function markPassUsedOnExit(SecurityGatePass $pass, SecurityGateLog $log, ?string $actorId = null): void
    {
        if ($pass->is_reentry) {
            $pass->update(['exit_gate_log_id' => $log->id]);
            SecurityGatePassEvent::create([
                'tenant_id' => $pass->tenant_id,
                'gate_pass_id' => $pass->id,
                'event_type' => 'exit_recorded',
                'actor_id' => $actorId,
                'notes' => 'Exit recorded with re-entry pass '.$pass->pass_number.'.',
            ]);

            return;
        }
        $pass->update([
            'status' => SecurityGatePass::STATUS_USED,
            'used_at' => $log->occurred_at,
            'exit_gate_log_id' => $log->id,
        ]);
        SecurityGatePassEvent::create([
            'tenant_id' => $pass->tenant_id,
            'gate_pass_id' => $pass->id,
            'event_type' => 'used',
            'actor_id' => $actorId,
            'notes' => 'Gate pass used at exit (log '.$log->id.').',
        ]);
    }

    protected function markReentryPassUsed(SecurityGatePass $pass, SecurityGateLog $log, ?string $actorId = null): void
    {
        $pass->update([
            'status' => SecurityGatePass::STATUS_USED,
            'used_at' => $log->occurred_at,
            'reentry_gate_log_id' => $log->id,
        ]);
        SecurityGatePassEvent::create([
            'tenant_id' => $pass->tenant_id,
            'gate_pass_id' => $pass->id,
            'event_type' => 'used',
            'actor_id' => $actorId,
            'notes' => 'Re-entry completed (log '.$log->id.').',
        ]);
    }

    protected function nextNumber(string $modelClass, string $tenantId, string $field, string $prefix): string
    {
        $existing = $modelClass::where('tenant_id', $tenantId)
            ->where($field, 'like', $prefix.'%')
            ->pluck($field);
        $max = 0;
        foreach ($existing as $number) {
            $suffix = substr((string) $number, strlen($prefix));
            if (ctype_digit($suffix)) {
                $max = max($max, (int) $suffix);
            }
        }
        $next = $max + 1;
        do {
            $candidate = $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $next++;
        } while ($existing->contains($candidate));

        return $candidate;
    }
}
