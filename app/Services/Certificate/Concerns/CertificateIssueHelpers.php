<?php

namespace App\Services\Certificate\Concerns;

use App\Models\CertificateDistribution;
use App\Models\CertificateIssuance;
use App\Models\CertificateIssuanceSignature;
use App\Models\CertificateIssueApproval;
use App\Models\CertificateIssueBatch;
use App\Models\CertificateIssueBatchItem;
use App\Models\CertificateNumberFormat;
use App\Models\CertificateNumberResetLog;
use App\Models\CertificateNumberSequence;
use App\Models\CertificateRequest;
use App\Models\CertificateRequestPayment;
use App\Models\CertificateReservedRange;
use App\Models\CertificateSeal;
use App\Models\CertificateSerialLog;
use App\Models\CertificateTemplate;
use App\Models\CertificateType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Student;
use App\Models\StudentParent;
use App\Models\Teacher;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

trait CertificateIssueHelpers
{
    use CertificateHelpers;

    // ===== Finders =====

    protected function findCertificateNumberFormat(string $tenantId, string $id): CertificateNumberFormat
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $format = CertificateNumberFormat::where('tenant_id', $tenantId)->find($id);
        if (! $format) {
            abort(404);
        }

        return $format;
    }

    protected function findCertificateReservedRange(string $tenantId, string $id): CertificateReservedRange
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $range = CertificateReservedRange::where('tenant_id', $tenantId)->find($id);
        if (! $range) {
            abort(404);
        }

        return $range;
    }

    protected function findCertificateIssuance(string $tenantId, string $id): CertificateIssuance
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $issuance = CertificateIssuance::where('tenant_id', $tenantId)->find($id);
        if (! $issuance) {
            abort(404);
        }

        return $issuance;
    }

    protected function findCertificateRequest(string $tenantId, string $id): CertificateRequest
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $request = CertificateRequest::where('tenant_id', $tenantId)->find($id);
        if (! $request) {
            abort(404);
        }

        return $request;
    }

    protected function findCertificateRequestPayment(string $tenantId, string $requestId, string $id): CertificateRequestPayment
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $payment = CertificateRequestPayment::where('tenant_id', $tenantId)
            ->where('request_id', $requestId)
            ->find($id);
        if (! $payment) {
            abort(404);
        }

        return $payment;
    }

    protected function findCertificateIssueBatch(string $tenantId, string $id): CertificateIssueBatch
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $batch = CertificateIssueBatch::where('tenant_id', $tenantId)->find($id);
        if (! $batch) {
            abort(404);
        }

        return $batch;
    }

    protected function findCertificateIssueBatchItem(string $tenantId, string $batchId, string $id): CertificateIssueBatchItem
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $item = CertificateIssueBatchItem::where('tenant_id', $tenantId)
            ->where('batch_id', $batchId)
            ->find($id);
        if (! $item) {
            abort(404);
        }

        return $item;
    }

    protected function findCertificateDistribution(string $tenantId, string $id): CertificateDistribution
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $distribution = CertificateDistribution::where('tenant_id', $tenantId)->find($id);
        if (! $distribution) {
            abort(404);
        }

        return $distribution;
    }

    protected function findCertificateIssueApproval(string $tenantId, string $id): CertificateIssueApproval
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $approval = CertificateIssueApproval::where('tenant_id', $tenantId)->find($id);
        if (! $approval) {
            abort(404);
        }

        return $approval;
    }

    // ===== Permissions =====

    protected function certificateIsAdmin(User $user): bool
    {
        if (in_array($user->user_type, ['super_admin', 'tenant_admin', 'admin'], true)) {
            return true;
        }

        return $this->certificateUserHasRoleSlug($user, [
            'super_admin',
            'tenant_admin',
            'school_admin',
            'principal',
            'vice_principal',
            'admin',
        ]);
    }

    protected function certificateCanManage(User $user): bool
    {
        if ($this->certificateIsAdmin($user)) {
            return true;
        }

        if (in_array($user->user_type, ['staff', 'teacher', 'hr_manager'], true)) {
            return true;
        }

        return $this->certificateUserHasRoleSlug($user, [
            'teacher',
            'class_teacher',
            'exam_controller',
            'hr_manager',
            'event_coordinator',
            'coordinator',
            'counselor',
            'staff',
        ]);
    }

    protected function certificateUserRoleSlugs(User $user): array
    {
        if (! $user->exists) {
            return [];
        }

        return $user->roles()->pluck('slug')
            ->map(fn ($slug) => strtolower(trim((string) $slug)))
            ->filter(fn ($slug) => $slug !== '')
            ->unique()
            ->values()
            ->all();
    }

    protected function certificateUserHasRoleSlug(User $user, array $slugs): bool
    {
        if (! $user->exists) {
            return false;
        }

        $slugs = array_map(fn ($slug) => strtolower(trim((string) $slug)), $slugs);

        return $user->roles()->whereIn('slug', $slugs)->exists();
    }

    protected function certificateCanIssueType(CertificateType $type, User $actor): bool
    {
        if ($this->certificateIsAdmin($actor)) {
            return true;
        }

        $allowed = $this->certificateNormalizeRoles($type->allowed_issuer_roles);
        $roles = $this->certificateUserRoleSlugs($actor);

        if ($type->issuer_mode === 'admin_only') {
            return false;
        }

        if ($type->issuer_mode === 'teacher_admin') {
            if ($this->certificateCanManage($actor)) {
                return true;
            }

            return array_intersect($roles, $allowed) !== [];
        }

        if ($allowed !== []) {
            return array_intersect($roles, $allowed) !== [];
        }

        return $this->certificateCanManage($actor);
    }

    protected function certificateAssertCanIssue(CertificateType $type, User $actor): void
    {
        if (! $this->certificateCanIssueType($type, $actor)) {
            $this->fail('permission', 'You do not have permission to issue this certificate type.');
        }
    }

    protected function certificateAssertAdmin(User $actor, string $message = 'You do not have permission to perform this action.'): void
    {
        if (! $this->certificateIsAdmin($actor)) {
            $this->fail('permission', $message);
        }
    }

    protected function certificateApprovalRoles(CertificateType $type): array
    {
        $configured = $this->certificateNormalizeRoles($type->approver_roles);

        if ($type->system_key === 'character') {
            return array_values(array_unique(array_merge(['principal', 'school_admin', 'admin'], $configured)));
        }

        if ($type->system_key === 'merit') {
            return array_values(array_unique(array_merge(
                ['academic_committee', 'academic_coordinator', 'principal', 'vice_principal', 'school_admin', 'admin'],
                $configured
            )));
        }

        if ($configured !== []) {
            return $configured;
        }

        return ['principal', 'school_admin', 'admin'];
    }

    protected function certificateUserCanApprove(array $roles, User $actor): bool
    {
        $roles = $this->certificateNormalizeRoles($roles);
        if ($roles === []) {
            $roles = ['principal', 'school_admin', 'admin'];
        }

        if (in_array($actor->user_type, ['super_admin', 'tenant_admin', 'admin'], true)) {
            return true;
        }

        $userRoles = $this->certificateUserRoleSlugs($actor);
        if (array_intersect($roles, $userRoles) !== []) {
            return true;
        }

        if (in_array('admin', $roles, true) && $this->certificateIsAdmin($actor)) {
            return true;
        }

        return false;
    }

    protected function certificateDisplayName(?User $user): string
    {
        if (! $user) {
            return 'System';
        }

        return (string) ($user->name_en ?: ($user->name_bn ?: ($user->email ?: 'System')));
    }

    // ===== Helpers =====

    protected function certificatePaginateCollection(array $items, int $perPage, int $page): LengthAwarePaginator
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $total = count($items);
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);

        return new LengthAwarePaginator($slice, $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    protected function certificateTenantSchoolCode(string $tenantId): string
    {
        $tenant = Tenant::find($tenantId);
        $source = $tenant?->name_short ?: $tenant?->slug ?: $tenant?->name_en ?: 'SCHOOL';
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $source) ?? '');

        return $code !== '' ? substr($code, 0, 6) : 'SCHOOL';
    }

    protected function certificateTypeCode(?CertificateType $type): string
    {
        if (! $type) {
            return 'CERT';
        }
        $code = strtoupper(trim((string) $type->code));
        $code = preg_replace('/^CERT[-_]/', '', $code) ?? $code;
        $code = preg_replace('/[^A-Z0-9]/', '-', $code) ?? $code;
        $code = trim($code, '-');

        return $code !== '' ? $code : 'CERT';
    }

    protected function certificateVerifyUrl(string $number): string
    {
        return url('/api/v1/certificates/verify/'.rawurlencode($number));
    }

    // ===== Recipients =====

    protected function certificateResolveRecipient(string $tenantId, string $recipientType, ?string $recipientId, ?string $recipientCode = null, array $override = []): array
    {
        $recipientType = in_array($recipientType, ['student', 'staff', 'other'], true) ? $recipientType : 'student';

        if ($recipientType === 'student') {
            $student = null;
            $identifier = $recipientId ?: $recipientCode;
            if ($identifier !== null && trim((string) $identifier) !== '') {
                $identifier = trim((string) $identifier);
                $student = Student::where('tenant_id', $tenantId)
                    ->where(function ($where) use ($identifier) {
                        if (Str::isUuid($identifier)) {
                            $where->where('id', $identifier)->orWhere('student_id', $identifier);
                        } else {
                            $where->where('student_id', $identifier);
                        }
                    })
                    ->first();
            }
            if (! $student) {
                $this->fail('recipient_id', 'Recipient student not found in this school.');
            }
            $data = $this->certificateStudentData($student);
            $data['recipient_type'] = 'student';
            $data['recipient_id'] = $student->id;
            $data['recipient_code'] = $student->student_id;
            $data['recipient_designation'] = null;
            $data['recipient_department'] = null;
            $data['recipient_snapshot'] = [
                'student_id' => $student->id,
                'student_code' => $student->student_id,
                'name_en' => $student->name_en,
                'name_bn' => $student->name_bn,
                'father_name' => $student->father_name,
                'mother_name' => $student->mother_name,
                'date_of_birth' => $student->date_of_birth?->format('Y-m-d'),
                'gender' => $student->gender,
                'class_name' => $data['recipient_class'],
                'section_name' => $data['recipient_section'],
                'roll_number' => $data['recipient_roll'],
            ];

            return $data;
        }

        if ($recipientType === 'staff') {
            $identifier = trim((string) ($recipientId ?: $recipientCode));
            if ($identifier === '') {
                $this->fail('recipient_id', 'Staff recipient is required.');
            }
            $employee = null;
            $teacher = null;
            if (Str::isUuid($identifier)) {
                $employee = Employee::where('tenant_id', $tenantId)->find($identifier);
                if (! $employee) {
                    $teacher = Teacher::where('tenant_id', $tenantId)->find($identifier);
                }
            } else {
                $employee = Employee::where('tenant_id', $tenantId)->where('employee_id', $identifier)->first();
                if (! $employee) {
                    $teacher = Teacher::where('tenant_id', $tenantId)->where('employee_id', $identifier)->first();
                }
            }
            $staff = $employee ?: $teacher;
            if (! $staff) {
                $this->fail('recipient_id', 'Staff recipient not found in this school.');
            }
            $staff->loadMissing('user');
            $user = $staff->user;
            $name = $user?->name_en ?: ($user?->name_bn ?: ($staff->employee_id ?: 'Staff Member'));
            $department = null;
            if ($employee && $employee->department_id) {
                $department = Department::where('tenant_id', $tenantId)->find($employee->department_id);
            }
            $departmentName = $department?->name_en ?: $department?->name_bn;
            $designation = $staff->designation;

            return [
                'recipient_type' => 'staff',
                'recipient_id' => $staff->id,
                'recipient_code' => $staff->employee_id,
                'recipient_name' => $name,
                'recipient_name_en' => $user?->name_en ?: $name,
                'recipient_name_bn' => $user?->name_bn,
                'recipient_class' => $designation,
                'recipient_class_bn' => $designation,
                'recipient_section' => null,
                'recipient_roll' => null,
                'recipient_designation' => $designation,
                'recipient_department' => $departmentName,
                'recipient_dob' => null,
                'recipient_gender' => null,
                'recipient_photo' => $user?->profile_photo_url,
                'recipient_mobile' => $user?->phone,
                'recipient_email' => $user?->email,
                'recipient_snapshot' => [
                    'staff_id' => $staff->id,
                    'employee_id' => $staff->employee_id,
                    'name_en' => $user?->name_en ?: $name,
                    'name_bn' => $user?->name_bn,
                    'designation' => $designation,
                    'department' => $departmentName,
                    'email' => $user?->email,
                    'mobile' => $user?->phone,
                    'user_id' => $staff->user_id,
                ],
            ];
        }

        $name = trim((string) ($override['recipient_name'] ?? ($override['name'] ?? '')));
        if ($name === '') {
            $this->fail('recipient_name', 'Recipient name is required for other recipient type.');
        }
        $email = $override['recipient_email'] ?? ($override['email'] ?? null);
        $mobile = $override['recipient_mobile'] ?? ($override['mobile'] ?? null);
        $snapshot = [
            'name' => $name,
            'name_en' => $override['recipient_name_en'] ?? $name,
            'name_bn' => $override['recipient_name_bn'] ?? null,
            'email' => $email,
            'mobile' => $mobile,
            'class_name' => $override['recipient_class'] ?? ($override['class_name'] ?? null),
            'section_name' => $override['recipient_section'] ?? ($override['section_name'] ?? null),
            'roll_number' => $override['recipient_roll'] ?? ($override['roll_number'] ?? null),
            'designation' => $override['recipient_designation'] ?? ($override['designation'] ?? null),
            'department' => $override['recipient_department'] ?? ($override['department'] ?? null),
            'organization' => $override['organization'] ?? null,
        ];

        return [
            'recipient_type' => 'other',
            'recipient_id' => $override['recipient_id'] ?? null,
            'recipient_code' => $override['recipient_code'] ?? null,
            'recipient_name' => $name,
            'recipient_name_en' => $snapshot['name_en'],
            'recipient_name_bn' => $snapshot['name_bn'],
            'recipient_class' => $snapshot['class_name'],
            'recipient_class_bn' => $snapshot['class_name'],
            'recipient_section' => $snapshot['section_name'],
            'recipient_roll' => $snapshot['roll_number'],
            'recipient_designation' => $snapshot['designation'],
            'recipient_department' => $snapshot['department'],
            'recipient_dob' => $override['recipient_dob'] ?? null,
            'recipient_gender' => $override['recipient_gender'] ?? null,
            'recipient_photo' => $override['recipient_photo'] ?? null,
            'recipient_mobile' => $mobile,
            'recipient_email' => $email,
            'recipient_snapshot' => $snapshot,
        ];
    }

    protected function certificateSearchRecipients(string $tenantId, string $search, string $type = 'all', int $limit = 25): array
    {
        $search = trim($search);
        if ($search === '') {
            $this->fail('search', 'Search query is required.');
        }
        $limit = max(1, min(50, $limit));
        $pattern = '%'.$search.'%';
        $results = [];

        if ($type === 'all' || $type === 'student') {
            $students = Student::where('tenant_id', $tenantId)
                ->where(function ($where) use ($pattern) {
                    $where->where('name_en', 'ilike', $pattern)
                        ->orWhere('name_bn', 'ilike', $pattern)
                        ->orWhere('student_id', 'ilike', $pattern)
                        ->orWhere('mobile', 'ilike', $pattern)
                        ->orWhere('email', 'ilike', $pattern);
                })
                ->with(['currentAcademic.schoolClass', 'currentAcademic.schoolSection'])
                ->limit($limit)
                ->get();
            foreach ($students as $student) {
                $data = $this->certificateStudentData($student);
                $results[] = [
                    'recipient_type' => 'student',
                    'recipient_id' => $student->id,
                    'recipient_code' => $student->student_id,
                    'recipient_name' => $data['recipient_name'],
                    'recipient_name_en' => $data['recipient_name_en'],
                    'recipient_name_bn' => $data['recipient_name_bn'],
                    'class_name' => $data['recipient_class'],
                    'section_name' => $data['recipient_section'],
                    'roll_number' => $data['recipient_roll'],
                    'recipient_email' => $data['recipient_email'],
                    'recipient_mobile' => $data['recipient_mobile'],
                    'recipient_photo' => $data['recipient_photo'],
                ];
            }
        }

        if ($type === 'all' || $type === 'staff') {
            $employees = Employee::where('tenant_id', $tenantId)
                ->where(function ($where) use ($pattern) {
                    $where->where('employee_id', 'ilike', $pattern)
                        ->orWhere('designation', 'ilike', $pattern)
                        ->orWhereHas('user', function ($userQuery) use ($pattern) {
                            $userQuery->where('name_en', 'ilike', $pattern)
                                ->orWhere('name_bn', 'ilike', $pattern)
                                ->orWhere('email', 'ilike', $pattern)
                                ->orWhere('phone', 'ilike', $pattern);
                        });
                })
                ->with('user')
                ->limit($limit)
                ->get();
            foreach ($employees as $employee) {
                $user = $employee->user;
                $name = $user?->name_en ?: ($user?->name_bn ?: ($employee->employee_id ?: 'Staff Member'));
                $results[] = [
                    'recipient_type' => 'staff',
                    'recipient_id' => $employee->id,
                    'recipient_code' => $employee->employee_id,
                    'recipient_name' => $name,
                    'recipient_name_en' => $user?->name_en ?: $name,
                    'recipient_name_bn' => $user?->name_bn,
                    'class_name' => $employee->designation,
                    'section_name' => null,
                    'roll_number' => null,
                    'recipient_email' => $user?->email,
                    'recipient_mobile' => $user?->phone,
                    'recipient_photo' => $user?->profile_photo_url,
                ];
            }
        }

        return array_slice($results, 0, $limit);
    }

    // ===== Fields =====

    protected function certificateAutoFieldValues(array $recipient, array $extra = []): array
    {
        $auto = [
            'student_id' => $recipient['recipient_code'] ?? null,
            'student_code' => $recipient['recipient_code'] ?? null,
            'student_name' => $recipient['recipient_name'] ?? null,
            'recipient_name' => $recipient['recipient_name'] ?? null,
            'class_name' => $recipient['recipient_class'] ?? null,
            'class' => $recipient['recipient_class'] ?? null,
            'class_or_designation' => ($recipient['recipient_class'] ?? null) ?: ($recipient['recipient_designation'] ?? null),
            'section_name' => $recipient['recipient_section'] ?? null,
            'section' => $recipient['recipient_section'] ?? null,
            'roll_number' => $recipient['recipient_roll'] ?? null,
            'roll' => $recipient['recipient_roll'] ?? null,
            'date_of_birth' => $recipient['recipient_dob'] ?? null,
            'dob' => $recipient['recipient_dob'] ?? null,
            'designation' => $recipient['recipient_designation'] ?? null,
            'department' => $recipient['recipient_department'] ?? null,
            'recipient_email' => $recipient['recipient_email'] ?? null,
            'email' => $recipient['recipient_email'] ?? null,
            'recipient_mobile' => $recipient['recipient_mobile'] ?? null,
            'mobile' => $recipient['recipient_mobile'] ?? null,
            'name_en' => $recipient['recipient_name_en'] ?? null,
            'name_bn' => $recipient['recipient_name_bn'] ?? null,
        ];
        foreach ($auto as $key => $value) {
            if ($value === null || $value === '') {
                unset($auto[$key]);
            }
        }

        return array_merge($auto, $extra);
    }

    protected function certificateNormalizeFieldValues(CertificateType $type, array $input, array $auto = []): array
    {
        $type->loadMissing('fields');
        $values = [];
        $definedKeys = [];
        foreach ($type->fields as $field) {
            if (! $field->is_active) {
                continue;
            }
            $key = $field->field_key;
            $definedKeys[$key] = true;
            $value = null;
            if (array_key_exists($key, $input) && $input[$key] !== null && $input[$key] !== '') {
                $value = $input[$key];
            } elseif (array_key_exists($key, $auto) && $auto[$key] !== null && $auto[$key] !== '') {
                $value = $auto[$key];
            } elseif ($field->default_value !== null && $field->default_value !== '') {
                $value = $field->default_value;
            }

            $value = $this->certificateValidateFieldValue($field, $value);
            if ($value === null || $value === '') {
                if ($field->is_required) {
                    $this->fail('field_values', 'Field "'.$field->label.'" is required.');
                }
                continue;
            }
            $values[$key] = $value;
        }

        foreach ($input as $key => $value) {
            if (isset($definedKeys[$key]) || ! is_scalar($value) || $value === null) {
                continue;
            }
            $string = trim((string) $value);
            if ($string !== '') {
                $values[(string) $key] = $string;
            }
        }

        foreach ($auto as $key => $value) {
            if (isset($definedKeys[$key]) || isset($values[$key]) || ! is_scalar($value) || $value === null) {
                continue;
            }
            $string = trim((string) $value);
            if ($string !== '') {
                $values[(string) $key] = $string;
            }
        }

        return $values;
    }

    protected function certificateSanitizeFieldValues(CertificateType $type, array $input): array
    {
        $type->loadMissing('fields');
        $values = [];
        foreach ($type->fields as $field) {
            if (! $field->is_active || ! array_key_exists($field->field_key, $input)) {
                continue;
            }
            $value = $input[$field->field_key];
            if ($value === null || $value === '') {
                continue;
            }
            $validated = $this->certificateValidateFieldValue($field, $value);
            if ($validated !== null && $validated !== '') {
                $values[$field->field_key] = $validated;
            }
        }
        foreach ($input as $key => $value) {
            if (! is_scalar($value) || $value === null || $value === '') {
                continue;
            }
            if (! array_key_exists((string) $key, $values)) {
                $values[(string) $key] = trim((string) $value);
            }
        }

        return $values;
    }

    protected function certificateValidateFieldValue($field, $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $string = is_scalar($value) ? trim((string) $value) : '';
        if ($string === '') {
            return null;
        }

        if ($field->field_type === 'date') {
            try {
                return Carbon::parse($string)->format('Y-m-d');
            } catch (\Throwable $e) {
                $this->fail('field_values', 'Field "'.$field->label.'" must be a valid date.');
            }
        }
        if ($field->field_type === 'number') {
            if (! is_numeric($string)) {
                $this->fail('field_values', 'Field "'.$field->label.'" must be a number.');
            }
        }
        if ($field->field_type === 'dropdown') {
            $options = array_map(fn ($option) => (string) $option, (array) ($field->options ?? []));
            if ($options !== [] && ! in_array($string, $options, true)) {
                $this->fail('field_values', 'Field "'.$field->label.'" has an invalid option.');
            }
        }

        return $string;
    }

    // ===== Template =====

    protected function certificateResolveTemplate(string $tenantId, CertificateType $type, ?string $templateId): ?CertificateTemplate
    {
        if ($templateId !== null && trim($templateId) !== '') {
            $template = CertificateTemplate::where('tenant_id', $tenantId)->find($templateId);
            if (! $template) {
                $this->fail('template_id', 'Certificate template not found in this school.');
            }
            if ($template->certificate_type_id !== null && $template->certificate_type_id !== $type->id) {
                $this->fail('template_id', 'Selected template does not belong to this certificate type.');
            }

            return $template;
        }

        if ($type->default_template_id) {
            $template = CertificateTemplate::where('tenant_id', $tenantId)->find($type->default_template_id);
            if ($template) {
                return $template;
            }
        }

        return CertificateTemplate::where('tenant_id', $tenantId)
            ->where('certificate_type_id', $type->id)
            ->orderByRaw("CASE WHEN status = 'published' THEN 0 ELSE 1 END")
            ->orderByDesc('version')
            ->first();
    }

    protected function certificateTemplateSnapshot(?CertificateTemplate $template): ?array
    {
        if (! $template) {
            return null;
        }
        $data = $template->toArray();
        $data['snapshot_version'] = (int) $template->version;
        $data['snapshot_status'] = $template->status;

        return $data;
    }

    protected function certificateTemplateFromSnapshot(string $tenantId, CertificateType $type, ?CertificateTemplate $template, ?array $snapshot, string $language): CertificateTemplate
    {
        if (is_array($snapshot) && $snapshot !== []) {
            $model = new CertificateTemplate();
            $model->forceFill($snapshot);
            $model->exists = true;
            if (! $model->tenant_id) {
                $model->tenant_id = $tenantId;
            }

            return $model;
        }
        if ($template) {
            return $template;
        }

        $size = CertificateTemplate::CANVAS_SIZES['a4_landscape'];
        $model = new CertificateTemplate();
        $model->forceFill([
            'tenant_id' => $tenantId,
            'certificate_type_id' => $type->id,
            'name' => $type->name ?: 'Certificate',
            'canvas_size' => 'a4_landscape',
            'width_mm' => $size['width_mm'],
            'height_mm' => $size['height_mm'],
            'background_type' => 'solid',
            'background_color' => '#ffffff',
            'background_opacity' => 100,
            'default_language' => $language,
            'languages' => array_values(array_unique([$language, 'en'])),
            'is_bilingual' => false,
            'settings' => [],
            'elements' => [],
            'status' => 'published',
            'version' => 1,
        ]);

        return $model;
    }

    // ===== Authority / Variables =====

    protected function certificateAuthoritySnapshot(string $tenantId, ?CertificateType $type = null): array
    {
        $school = $this->certificateSchoolInfo($tenantId);
        $seal = CertificateSeal::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->first();
        $principal = $school['principal'] ?? null;
        $principalName = $principal['name'] ?? ($school['name'] ?? 'School Authority');
        $principalDesignation = $principal['designation'] ?? 'Principal';

        return [
            'school_id' => $tenantId,
            'school_name' => $school['name'],
            'school_name_en' => $school['name_en'],
            'school_name_bn' => $school['name_bn'],
            'school_name_short' => $school['name_short'],
            'school_address' => $school['address'],
            'school_eiin' => $school['eiin_number'],
            'school_board' => $school['board_affiliation'],
            'school_phone' => $school['phone'],
            'school_email' => $school['email'],
            'school_website' => $school['website'],
            'school_logo' => $school['logo_url'],
            'eiin_number' => $school['eiin_number'],
            'board_affiliation' => $school['board_affiliation'],
            'principal_name' => $principalName,
            'principal_designation' => $principalDesignation,
            'principal_signature_url' => $principal['signature_url'] ?? null,
            'authority_name' => $principalName,
            'authority_designation' => $principalDesignation,
            'authority_signature' => $principal['signature_url'] ?? null,
            'school_seal_url' => $seal?->image_url,
            'seal_name' => $seal?->name,
            'certificate_type' => $type?->name,
            'contacts' => $school['contacts'],
            'captured_at' => now()->toIso8601String(),
        ];
    }

    protected function certificateBuildVariables(
        string $tenantId,
        CertificateType $type,
        ?CertificateTemplate $template,
        array $recipient,
        array $fieldValues,
        array $authority,
        string $language,
        string $issueDate,
        string $dateFormat,
        string $issueDateText,
        ?string $certificateNumber,
        ?string $verifyUrl
    ): array {
        $fields = [];
        $fieldLabels = [];
        $type->loadMissing('fields');
        foreach ($type->fields as $field) {
            $fieldLabels[$field->field_key] = $field->label;
            if (array_key_exists($field->field_key, $fieldValues)) {
                $fields[$field->field_key] = $fieldValues[$field->field_key];
            }
        }
        foreach ($fieldValues as $key => $value) {
            $fields[$key] = $value;
        }

        $number = $certificateNumber ?: 'PREVIEW-'.now()->year.'-0001';
        $url = $verifyUrl ?: $this->certificateVerifyUrl($number);
        $principalName = $authority['principal_name'] ?? 'School Authority';
        $principalDesignation = $authority['principal_designation'] ?? 'Principal';

        return array_merge([
            'school_name' => $authority['school_name'] ?? 'School',
            'school_name_en' => $authority['school_name_en'] ?? null,
            'school_name_bn' => $authority['school_name_bn'] ?? null,
            'school_address' => $authority['school_address'] ?? null,
            'school_eiin' => $authority['school_eiin'] ?? null,
            'school_board' => $authority['school_board'] ?? null,
            'school_phone' => $authority['school_phone'] ?? null,
            'school_email' => $authority['school_email'] ?? null,
            'school_website' => $authority['school_website'] ?? null,
            'school_logo' => $authority['school_logo'] ?? null,
            'issuing_school' => $authority['school_name'] ?? 'School',
            'eiin_number' => $authority['eiin_number'] ?? null,
            'board_affiliation' => $authority['board_affiliation'] ?? null,
            'certificate_title' => $template?->name ?: ($type->name ?: 'Certificate'),
            'certificate_type' => $type->name,
            'certificate_type_code' => $type->code,
            'certificate_code' => $type->code,
            'certificate_number' => $number,
            'issue_date' => $issueDate,
            'issue_date_bn' => $issueDate,
            'issue_date_text' => $issueDateText,
            'date_format' => $dateFormat,
            'language' => $language,
            'principal_name' => $principalName,
            'principal_designation' => $principalDesignation,
            'principal_signature' => $authority['principal_signature_url'] ?? null,
            'authority_name' => $principalName,
            'authority_designation' => $principalDesignation,
            'authority_signature' => $authority['principal_signature_url'] ?? null,
            'school_seal' => $authority['school_seal_url'] ?? null,
            'verify_url' => $url,
            'qr_data' => $url,
            'fields' => $fields,
            'field_labels' => $fieldLabels,
        ], $recipient, $fields);
    }

    protected function certificateTamperPayload(
        string $tenantId,
        string $certificateNumber,
        CertificateType $type,
        array $recipient,
        string $issueDate,
        string $verifyUrl,
        string $templateName = ''
    ): array {
        return [
            'tenant_id' => $tenantId,
            'school_code' => $this->certificateTenantSchoolCode($tenantId),
            'certificate_number' => $certificateNumber,
            'certificate_type_code' => $type->code,
            'recipient_name' => $recipient['recipient_name'] ?? null,
            'recipient_code' => $recipient['recipient_code'] ?? null,
            'issue_date' => $issueDate,
            'verify_url' => $verifyUrl,
            'template' => $templateName,
        ];
    }

    protected function certificateTamperHashFromPayload(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    protected function certificateTamperHash(
        string $tenantId,
        string $certificateNumber,
        CertificateType $type,
        array $recipient,
        string $issueDate,
        string $verifyUrl,
        string $templateName = ''
    ): string {
        $payload = $this->certificateTamperPayload(
            $tenantId,
            $certificateNumber,
            $type,
            $recipient,
            $issueDate,
            $verifyUrl,
            $templateName
        );

        return $this->certificateTamperHashFromPayload($payload);
    }

    // ===== Date formatting =====

    protected function certificateBengaliDigits(string $value): string
    {
        return strtr($value, [
            '0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪',
            '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯',
        ]);
    }

    protected function certificateFormatDate(Carbon|string $date, string $format = 'bn'): string
    {
        $carbon = $date instanceof Carbon ? $date->copy() : Carbon::parse($date);
        if ($format === 'en') {
            return $carbon->format('F j, Y');
        }
        if ($format === 'short') {
            return $carbon->format('d/m/Y');
        }
        $months = [
            1 => 'জানুয়ারি',
            2 => 'ফেব্রুয়ারি',
            3 => 'মার্চ',
            4 => 'এপ্রিল',
            5 => 'মে',
            6 => 'জুন',
            7 => 'জুলাই',
            8 => 'আগস্ট',
            9 => 'সেপ্টেম্বর',
            10 => 'অক্টোবর',
            11 => 'নভেম্বর',
            12 => 'ডিসেম্বর',
        ];
        $month = $months[(int) $carbon->format('n')] ?? $carbon->format('F');

        return $this->certificateBengaliDigits($carbon->format('j').' '.$month.' '.$carbon->format('Y'));
    }

    // ===== Student / Parent / Staff linkage =====

    protected function certificateStudentForUser(string $tenantId, User $user): ?Student
    {
        if ($user->tenant_id !== $tenantId || ! $user->profile_id) {
            return null;
        }
        $identifier = (string) $user->profile_id;

        return Student::where('tenant_id', $tenantId)
            ->where(function ($where) use ($identifier) {
                if (Str::isUuid($identifier)) {
                    $where->where('id', $identifier)->orWhere('student_id', $identifier);
                } else {
                    $where->where('student_id', $identifier);
                }
            })
            ->first();
    }

    protected function certificateParentStudentIds(string $tenantId, User $user): array
    {
        if ($user->tenant_id !== $tenantId) {
            return [];
        }

        return StudentParent::where('user_id', $user->id)
            ->where('status', 'active')
            ->pluck('student_id')
            ->unique()
            ->values()
            ->all();
    }

    protected function certificateLinkedStudentIds(string $tenantId, User $user): array
    {
        $ids = $this->certificateParentStudentIds($tenantId, $user);
        $own = $this->certificateStudentForUser($tenantId, $user);
        if ($own) {
            $ids[] = $own->id;
        }

        return array_values(array_unique(array_filter($ids)));
    }

    protected function certificateIsLinkedToStudent(User $user, Student $student): bool
    {
        if ($user->tenant_id !== $student->tenant_id) {
            return false;
        }
        $own = $this->certificateStudentForUser($student->tenant_id, $user);
        if ($own && $own->id === $student->id) {
            return true;
        }

        return StudentParent::where('user_id', $user->id)
            ->where('student_id', $student->id)
            ->where('status', 'active')
            ->exists();
    }

    protected function certificateUsersForStudent(string $tenantId, string $studentId): array
    {
        $parentIds = StudentParent::where('student_id', $studentId)
            ->where('status', 'active')
            ->pluck('user_id')
            ->all();
        $studentUserIds = User::where('tenant_id', $tenantId)
            ->where('profile_id', $studentId)
            ->pluck('id')
            ->all();

        return array_values(array_unique(array_filter(array_merge($parentIds, $studentUserIds))));
    }

    protected function certificateRecipientUserIds(CertificateIssuance $issuance): array
    {
        $ids = [];
        if ($issuance->recipient_type === 'student' && $issuance->recipient_id) {
            $ids = $this->certificateUsersForStudent($issuance->tenant_id, $issuance->recipient_id);
        } elseif ($issuance->recipient_type === 'staff' && $issuance->recipient_id) {
            $employee = Employee::where('tenant_id', $issuance->tenant_id)->find($issuance->recipient_id);
            $teacher = $employee ? null : Teacher::where('tenant_id', $issuance->tenant_id)->find($issuance->recipient_id);
            $staff = $employee ?: $teacher;
            $snapshot = (array) ($issuance->recipient_snapshot ?? []);
            $ids = array_values(array_filter([$staff?->user_id, $snapshot['user_id'] ?? null]));
        }
        if ($issuance->request_id) {
            $request = CertificateRequest::where('tenant_id', $issuance->tenant_id)->find($issuance->request_id);
            if ($request?->requester_user_id) {
                $ids[] = $request->requester_user_id;
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    protected function certificateApproverUserIds(string $tenantId, array $roles): array
    {
        $roles = array_values(array_unique(array_filter(array_map(fn ($role) => strtolower(trim((string) $role)), $roles))));
        $query = User::where('tenant_id', $tenantId);
        if ($roles === []) {
            $query->whereIn('user_type', ['super_admin', 'tenant_admin', 'admin']);
        } else {
            $query->where(function ($where) use ($roles) {
                $where->whereIn('user_type', ['super_admin', 'tenant_admin', 'admin'])
                    ->orWhereHas('roles', fn ($roleQuery) => $roleQuery->whereIn('slug', $roles));
            });
        }

        return $query->pluck('id')->unique()->values()->all();
    }

    protected function syncCertificateBatchItem(CertificateIssuance $issuance, string $itemStatus, ?string $errorMessage = null): void
    {
        if (! $issuance->batch_id) {
            return;
        }
        $item = CertificateIssueBatchItem::where('tenant_id', $issuance->tenant_id)
            ->where('batch_id', $issuance->batch_id)
            ->where('certificate_issuance_id', $issuance->id)
            ->orderBy('row_number')
            ->first();
        if (! $item) {
            return;
        }
        $item->update([
            'certificate_issuance_id' => $issuance->id,
            'status' => $itemStatus,
            'error_message' => $errorMessage,
            'processed_at' => $item->processed_at ?: now(),
        ]);
        $batch = CertificateIssueBatch::where('tenant_id', $issuance->tenant_id)->find($issuance->batch_id);
        if (! $batch) {
            return;
        }
        $counts = CertificateIssueBatchItem::where('tenant_id', $issuance->tenant_id)
            ->where('batch_id', $batch->id)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $batch->update([
            'issued_items' => (int) ($counts['issued'] ?? 0),
            'pending_approval_items' => (int) ($counts['pending_approval'] ?? 0),
            'scheduled_items' => (int) ($counts['scheduled'] ?? 0),
            'failed_items' => (int) ($counts['failed'] ?? 0),
        ]);
    }

    // ===== Notifications =====

    protected function emptyCertificateNotificationResult(?\Throwable $error = null): array
    {
        $result = [
            'rules' => 0,
            'recipients' => 0,
            'queued' => 0,
            'skipped_unsubscribed' => 0,
            'skipped_cooldown' => 0,
            'skipped_no_channel' => 0,
        ];
        if ($error) {
            $result['error'] = $error->getMessage();
        }

        return $result;
    }

    protected function certificateEngineContext(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter($userIds)));
        if ($ids === []) {
            return [];
        }

        return ['user_ids' => $ids];
    }

    protected function notifyCertificateApprovalRequested(string $tenantId, array $variables, array $userIds = []): array
    {
        try {
            return $this->engine->trigger($tenantId, 'certificate.approval.requested', $variables, $this->certificateEngineContext($userIds));
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function notifyCertificateApprovalApproved(string $tenantId, array $variables, array $userIds): array
    {
        $context = $this->certificateEngineContext($userIds);
        if ($context === []) {
            return $this->emptyCertificateNotificationResult();
        }
        try {
            return $this->engine->trigger($tenantId, 'certificate.approval.approved', $variables, $context);
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function notifyCertificateApprovalRejected(string $tenantId, array $variables, array $userIds): array
    {
        $context = $this->certificateEngineContext($userIds);
        if ($context === []) {
            return $this->emptyCertificateNotificationResult();
        }
        try {
            return $this->engine->trigger($tenantId, 'certificate.approval.rejected', $variables, $context);
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function notifyCertificateRequestSubmitted(string $tenantId, array $variables, array $userIds = []): array
    {
        try {
            return $this->engine->trigger($tenantId, 'certificate.request.submitted', $variables, $this->certificateEngineContext($userIds));
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function notifyCertificateRequestStatus(string $tenantId, array $variables, array $userIds): array
    {
        $context = $this->certificateEngineContext($userIds);
        if ($context === []) {
            return $this->emptyCertificateNotificationResult();
        }
        try {
            return $this->engine->trigger($tenantId, 'certificate.request.status', $variables, $context);
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function notifyCertificateBulkCompleted(string $tenantId, array $variables, array $userIds): array
    {
        $context = $this->certificateEngineContext($userIds);
        if ($context === []) {
            return $this->emptyCertificateNotificationResult();
        }
        try {
            return $this->engine->trigger($tenantId, 'certificate.bulk.completed', $variables, $context);
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function notifyCertificateIssued(string $tenantId, array $variables, array $userIds): array
    {
        $context = $this->certificateEngineContext($userIds);
        if ($context === []) {
            return $this->emptyCertificateNotificationResult();
        }
        try {
            return $this->engine->trigger($tenantId, 'certificate.issued', $variables, $context);
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function notifyCertificateDistributed(string $tenantId, array $variables, array $userIds): array
    {
        $context = $this->certificateEngineContext($userIds);
        if ($context === []) {
            return $this->emptyCertificateNotificationResult();
        }
        try {
            return $this->engine->trigger($tenantId, 'certificate.distributed', $variables, $context);
        } catch (\Throwable $e) {
            return $this->emptyCertificateNotificationResult($e);
        }
    }

    protected function certificateNotificationSchoolName(string $tenantId): string
    {
        return (string) ($this->certificateSchoolInfo($tenantId)['name'] ?? 'School');
    }
}
