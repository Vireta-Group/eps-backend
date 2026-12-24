<?php

namespace App\Services\Security\Concerns;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Student;
use App\Models\StudentParent;
use App\Models\Teacher;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VisitorSetting;
use App\Models\VisitorVisit;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait VisitorHelpers
{
    use SecurityGateHelpers;

    protected function visitorSettingsRow(string $tenantId): VisitorSetting
    {
        $setting = VisitorSetting::where('tenant_id', $tenantId)->first();
        if (! $setting) {
            $setting = VisitorSetting::create(['tenant_id' => $tenantId] + VisitorSetting::DEFAULTS);
        }

        return $setting;
    }

    protected function parseVisitorDate($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof Carbon) {
            return $value->copy();
        }

        return Carbon::parse($value);
    }

    protected function badgeColorFor(string $purpose, string $relation): string
    {
        if (in_array($purpose, ['official_meeting', 'interview'], true) || $relation === 'official') {
            return 'red';
        }
        if (in_array($purpose, ['delivery', 'maintenance_work'], true)) {
            return 'green';
        }
        if ($relation === 'parent_guardian') {
            return 'blue';
        }

        return 'yellow';
    }

    protected function badgeColorLabel(?string $color): ?string
    {
        return match ($color) {
            'red' => 'Red (Official/Government)',
            'blue' => 'Blue (Parent/Guardian)',
            'green' => 'Green (Delivery/Maintenance)',
            'yellow' => 'Yellow (General Visitor)',
            default => null,
        };
    }

    protected function resolveHost(string $tenantId, array $data): array
    {
        $type = $data['host_type'] ?? null;
        if (! $type || ! isset(VisitorVisit::HOST_TYPES[$type])) {
            $this->fail('host_type', 'A valid host type is required.');
        }

        if ($type === 'student') {
            $identifier = trim((string) ($data['student_id'] ?? $data['host_id'] ?? ''));
            if ($identifier === '') {
                $this->fail('host_id', 'Student host is required.');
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
                $this->fail('host_id', 'Student host not found.');
            }
            $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
            $academic = $student->currentAcademic;

            return [
                'host_type' => 'student',
                'host_id' => $student->id,
                'host_user_id' => null,
                'host_name' => $student->name_en ?: ($student->name_bn ?: $student->student_id),
                'host_details' => [
                    'student_id' => $student->student_id,
                    'name_en' => $student->name_en,
                    'name_bn' => $student->name_bn,
                    'photo_url' => $student->photo_url,
                    'school_class_id' => $academic?->school_class_id,
                    'school_section_id' => $academic?->school_section_id,
                    'class_name' => $academic?->schoolClass?->class_name,
                    'section_name' => $academic?->schoolSection?->section_name,
                    'roll_number' => $academic?->roll_number,
                ],
            ];
        }

        if ($type === 'teacher') {
            $identifier = trim((string) ($data['teacher_id'] ?? $data['staff_id'] ?? $data['host_id'] ?? $data['user_id'] ?? ''));
            if ($identifier === '') {
                $this->fail('host_id', 'Teacher host is required.');
            }
            $teacher = Teacher::where('tenant_id', $tenantId)
                ->where(function ($query) use ($identifier) {
                    if (Str::isUuid($identifier)) {
                        $query->orWhere('id', $identifier)->orWhere('user_id', $identifier);
                    }
                    $query->orWhere('employee_id', $identifier);
                })
                ->first();
            if (! $teacher) {
                $this->fail('host_id', 'Teacher host not found.');
            }
            $teacher->loadMissing('user');
            $user = $teacher->user;

            return [
                'host_type' => 'teacher',
                'host_id' => $teacher->id,
                'host_user_id' => $teacher->user_id,
                'host_name' => $user?->name_en ?: ($user?->name_bn ?: $teacher->employee_id),
                'host_details' => [
                    'employee_id' => $teacher->employee_id,
                    'designation' => $teacher->designation,
                    'department' => $teacher->department,
                    'photo_url' => $user?->profile_photo_url,
                ],
            ];
        }

        if ($type === 'admin_staff') {
            $userCandidates = array_values(array_filter([
                $data['user_id'] ?? null,
                $data['host_id'] ?? null,
            ], fn ($v) => is_string($v) && Str::isUuid($v)));
            $employeeCandidates = array_values(array_filter([
                $data['employee_id'] ?? null,
                $data['staff_id'] ?? null,
                $data['host_id'] ?? null,
            ]));
            $employee = null;
            if ($employeeCandidates) {
                $employee = Employee::where('tenant_id', $tenantId)
                    ->where(function ($query) use ($employeeCandidates) {
                        $query->whereIn('employee_id', $employeeCandidates);
                        foreach ($employeeCandidates as $candidate) {
                            if (Str::isUuid($candidate)) {
                                $query->orWhere('id', $candidate)->orWhere('user_id', $candidate);
                            }
                        }
                    })
                    ->first();
            }
            $user = null;
            if ($userCandidates) {
                $user = User::where('tenant_id', $tenantId)->whereIn('id', $userCandidates)->first();
            }
            if (! $user && $employee?->user_id) {
                $user = User::where('tenant_id', $tenantId)->find($employee->user_id);
            }
            if (! $employee && $user) {
                $employee = Employee::where('tenant_id', $tenantId)->where('user_id', $user->id)->first();
            }
            if (! $employee && ! $user) {
                $this->fail('host_id', 'Admin/Staff host not found.');
            }
            $employee?->loadMissing('department');
            $hostUserId = $employee?->user_id ?: $user?->id;

            return [
                'host_type' => 'admin_staff',
                'host_id' => $employee?->id ?: $user?->id,
                'host_user_id' => $hostUserId,
                'host_name' => $user?->name_en ?: ($user?->name_bn ?: ($employee?->employee_id ?: 'Staff')),
                'host_details' => [
                    'employee_id' => $employee?->employee_id,
                    'designation' => $employee?->designation,
                    'department' => $employee?->department?->name_en ?? $employee?->department?->name_bn,
                    'photo_url' => $user?->profile_photo_url,
                ],
            ];
        }

        if ($type === 'principal') {
            $identifier = $data['user_id'] ?? $data['host_id'] ?? null;
            $user = null;
            if ($identifier && Str::isUuid($identifier)) {
                $user = User::where('tenant_id', $tenantId)->find($identifier);
            }
            if (! $user) {
                $user = User::where('tenant_id', $tenantId)
                    ->where(function ($query) {
                        $query->where('user_type', 'principal')
                            ->orWhereHas('roles', fn ($role) => $role->where('slug', 'principal'));
                    })
                    ->first();
            }
            if (! $user) {
                $this->fail('host_id', 'Principal user not found.');
            }

            return [
                'host_type' => 'principal',
                'host_id' => $user->id,
                'host_user_id' => $user->id,
                'host_name' => $user->name_en ?: ($user->name_bn ?: 'Principal'),
                'host_details' => [
                    'designation' => 'Principal',
                    'photo_url' => $user->profile_photo_url,
                ],
            ];
        }

        // department
        $identifier = trim((string) ($data['department_id'] ?? $data['host_id'] ?? ''));
        $department = null;
        if ($identifier !== '') {
            $department = Department::where('tenant_id', $tenantId)
                ->where(function ($query) use ($identifier) {
                    if (Str::isUuid($identifier)) {
                        $query->orWhere('id', $identifier);
                    }
                    $query->orWhere('code', $identifier)
                        ->orWhere('name_en', $identifier)
                        ->orWhere('name_bn', $identifier);
                })
                ->first();
        }
        if (! $department) {
            $this->fail('host_id', 'Department host not found.');
        }
        $headUserId = null;
        $headName = null;
        if ($department->head_id) {
            $headUser = Str::isUuid($department->head_id)
                ? User::where('tenant_id', $tenantId)->find($department->head_id)
                : null;
            if ($headUser) {
                $headUserId = $headUser->id;
                $headName = $headUser->name_en ?: $headUser->name_bn;
            } else {
                $headEmployee = Str::isUuid($department->head_id)
                    ? Employee::where('tenant_id', $tenantId)->find($department->head_id)
                    : null;
                if ($headEmployee) {
                    $headUserId = $headEmployee->user_id;
                    $headName = $headEmployee->employee_id;
                }
            }
        }

        return [
            'host_type' => 'department',
            'host_id' => $department->id,
            'host_user_id' => $headUserId,
            'host_name' => $department->name_en ?: ($department->name_bn ?: 'Department'),
            'host_details' => [
                'code' => $department->code,
                'name_bn' => $department->name_bn,
                'head_id' => $department->head_id,
                'head_name' => $headName,
                'head_user_id' => $headUserId,
            ],
        ];
    }

    protected function hostRecipientUserIds(VisitorVisit $visit): array
    {
        if ($visit->host_user_id) {
            return [$visit->host_user_id];
        }
        if ($visit->host_type === 'student' && $visit->host_id) {
            $student = Student::where('tenant_id', $visit->tenant_id)->find($visit->host_id);
            if ($student) {
                $ids = StudentParent::where('student_id', $student->id)
                    ->where('status', 'active')
                    ->pluck('user_id')
                    ->all();
                $teacherIds = $this->classTeacherUserIds($student);
                return array_values(array_unique(array_filter(array_merge($ids, $teacherIds))));
            }
        }
        if ($visit->host_type === 'department') {
            $headUserId = $visit->host_details['head_user_id'] ?? null;
            if ($headUserId) {
                return [$headUserId];
            }
        }

        return [];
    }

    protected function securityStaffUserIds(string $tenantId): array
    {
        return $this->usersForRoles($tenantId, [
            'security_manager',
            'security_officer',
            'security_guard',
            'gate_staff',
            'security_staff',
        ]);
    }

    protected function visitorAdminUserIds(string $tenantId): array
    {
        return $this->usersForRoles($tenantId, [
            'school_admin',
            'principal',
            'vice_principal',
        ]);
    }

    protected function visitDeadline(VisitorVisit $visit, ?VisitorSetting $setting = null): ?Carbon
    {
        if (! $visit->entry_time) {
            return null;
        }
        $limit = (int) ($visit->visit_duration_limit_minutes ?: ($setting?->visit_duration_limit_minutes ?: VisitorSetting::DEFAULTS['visit_duration_limit_minutes']));

        return $visit->entry_time->copy()->addMinutes($limit);
    }

    protected function visitorVariables(VisitorVisit $visit, array $extra = []): array
    {
        $tenant = Tenant::find($visit->tenant_id);
        $setting = $this->visitorSettingsRow($visit->tenant_id);
        $gateName = $visit->entry_gate_id
            ? optional(\App\Models\SecurityGate::where('tenant_id', $visit->tenant_id)->find($visit->entry_gate_id))->name
            : null;
        $staffPhone = $setting->contact_phone ?: $tenant?->phone_primary ?: '';
        $hostResponseMinutes = (int) $setting->host_response_timeout_minutes;

        return array_merge([
            'visitor_name' => $visit->visitor_name,
            'visitor_name_bn' => $visit->visitor_name_bn ?? '',
            'visitor_mobile' => $visit->visitor_mobile ?? '',
            'visitor_photo_url' => $visit->visitor_photo_url ?? '',
            'token_number' => $visit->token_number,
            'badge_number' => $visit->badge_number ?? $visit->token_number,
            'host_name' => $visit->host_name,
            'gate_name' => $gateName ?? '',
            'entry_gate' => $gateName ?? '',
            'purpose' => VisitorVisit::PURPOSES[$visit->purpose] ?? $visit->purpose,
            'purpose_label' => VisitorVisit::PURPOSES[$visit->purpose] ?? $visit->purpose,
            'relation' => VisitorVisit::RELATIONS[$visit->relation] ?? $visit->relation,
            'relation_label' => VisitorVisit::RELATIONS[$visit->relation] ?? $visit->relation,
            'time' => now()->format('h:i A'),
            'date' => now()->format('d M Y'),
            'staff_phone' => $staffPhone,
            'school_name' => $tenant?->name_en ?: ($tenant?->name_bn ?: ''),
            'school_phone' => $tenant?->phone_primary ?? '',
            'host_response_timeout_minutes' => (string) $hostResponseMinutes,
        ], $extra);
    }

    protected function visitPayload(VisitorVisit $visit, array $extra = []): array
    {
        $visit->loadMissing(['meetingRoom', 'gate']);
        $setting = $this->visitorSettingsRow($visit->tenant_id);
        $limit = (int) ($visit->visit_duration_limit_minutes ?: $setting->visit_duration_limit_minutes);
        $isInside = $visit->entry_time && ! $visit->exit_time && in_array($visit->status, ['active', 'overstay'], true);
        $currentDuration = null;
        $overstayMinutes = 0;
        $isOverstay = false;
        $deadline = $this->visitDeadline($visit, $setting);
        if ($isInside) {
            $currentDuration = (int) max(0, $visit->entry_time->diffInMinutes(now()));
            if ($deadline && now()->greaterThan($deadline)) {
                $isOverstay = true;
                $overstayMinutes = (int) $deadline->diffInMinutes(now());
            }
        }
        $data = $visit->toArray();
        $data['host_type_label'] = VisitorVisit::HOST_TYPES[$visit->host_type] ?? $visit->host_type;
        $data['relation_label'] = VisitorVisit::RELATIONS[$visit->relation] ?? $visit->relation;
        $data['purpose_label'] = VisitorVisit::PURPOSES[$visit->purpose] ?? $visit->purpose;
        $data['status_label'] = ucwords(str_replace('_', ' ', (string) $visit->status));
        $data['verification_result_label'] = $visit->verification_result
            ? ucfirst($visit->verification_result)
            : null;
        $data['badge_color_label'] = $this->badgeColorLabel($visit->badge_color);
        $data['meeting_room_name'] = $visit->meetingRoom?->name;
        $data['entry_gate_name'] = $visit->gate?->name;
        $data['entry_gate_code'] = $visit->gate?->code;
        $data['duration_limit_minutes'] = $limit;
        $data['deadline_at'] = $deadline?->toIso8601String();
        $data['is_inside'] = (bool) $isInside;
        $data['current_duration_minutes'] = $currentDuration;
        $data['is_overstay'] = $isOverstay;
        $data['overstay_minutes'] = $overstayMinutes;
        $data['allows_entry'] = in_array($visit->status, ['approved', 'waiting'], true);

        return array_merge($data, $extra);
    }

    protected function visitorPayload(\App\Models\Visitor $visitor): array
    {
        $data = $visitor->toArray();
        $data['id_type_label'] = $visitor->id_type
            ? (\App\Models\Visitor::ID_TYPES[$visitor->id_type] ?? $visitor->id_type)
            : null;

        return $data;
    }

    protected function addOverstayLog(VisitorVisit $visit, string $eventType, ?string $notes = null, ?string $actorId = null): void
    {
        \App\Models\VisitorOverstayLog::create([
            'tenant_id' => $visit->tenant_id,
            'visit_id' => $visit->id,
            'visitor_id' => $visit->visitor_id,
            'event_type' => $eventType,
            'notes' => $notes,
            'actor_id' => $actorId,
        ]);
    }
}
