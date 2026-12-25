<?php

namespace App\Services\Health;

use App\Models\HealthCheckup;
use App\Models\HealthCheckupSchedule;
use App\Models\SchoolClass;
use App\Models\SchoolSection;
use App\Models\Student;
use App\Models\StudentHealthProfile;
use App\Services\Health\Concerns\HealthProfileHelpers;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Str;

class HealthCheckupService
{
    use HealthProfileHelpers;

    public const FINDINGS_LEVELS = [
        'normal' => 'Normal',
        'mild_concern' => 'Mild Concern',
        'moderate_concern' => 'Moderate Concern',
        'requires_treatment' => 'Requires Treatment',
    ];

    public const RECORD_STATUSES = [
        'done' => 'Done',
        'pending' => 'Pending',
        'absent' => 'Absent (not present on checkup day)',
        'deferred' => 'Deferred (parent request)',
    ];

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(): array
    {
        return [
            'checkup_types' => HealthCheckupSchedule::CHECKUP_TYPES,
            'findings_levels' => self::FINDINGS_LEVELS,
            'record_statuses' => self::RECORD_STATUSES,
            'schedule_statuses' => HealthCheckupSchedule::STATUSES,
            'target_scopes' => HealthCheckupSchedule::TARGET_SCOPES,
            'consent_options' => ['yes' => 'Yes', 'no' => 'No'],
        ];
    }

    protected function findSchedule(string $tenantId, string $id): HealthCheckupSchedule
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $schedule = HealthCheckupSchedule::where('tenant_id', $tenantId)->find($id);
        if (! $schedule) {
            abort(404);
        }

        return $schedule;
    }

    protected function findCheckup(string $tenantId, string $id): HealthCheckup
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $checkup = HealthCheckup::where('tenant_id', $tenantId)->find($id);
        if (! $checkup) {
            abort(404);
        }

        return $checkup;
    }

    protected function scheduleTargetQuery(HealthCheckupSchedule $schedule, ?array $overrideStudentIds = null)
    {
        $query = Student::where('tenant_id', $schedule->tenant_id)->where('is_active', true);
        if ($overrideStudentIds !== null) {
            return $query->whereIn('id', $overrideStudentIds);
        }
        if ($schedule->target_scope === 'all_students') {
            return $query;
        }
        if ($schedule->target_scope === 'class') {
            return $query->whereHas('currentAcademic', fn ($academic) => $academic->where('school_class_id', $schedule->school_class_id));
        }
        if ($schedule->target_scope === 'section') {
            return $query->whereHas('currentAcademic', fn ($academic) => $academic->where('school_section_id', $schedule->school_section_id));
        }
        $ids = (array) ($schedule->target_student_ids ?? []);
        if (! $ids) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('id', $ids);
    }

    public function schedulePayload(HealthCheckupSchedule $schedule, bool $withStats = false): array
    {
        $schedule->loadMissing(['schoolClass', 'schoolSection', 'examiner']);
        $data = [
            'id' => $schedule->id,
            'tenant_id' => $schedule->tenant_id,
            'schedule_code' => $schedule->schedule_code,
            'title' => $schedule->title,
            'checkup_type' => $schedule->checkup_type,
            'checkup_type_label' => HealthCheckupSchedule::CHECKUP_TYPES[$schedule->checkup_type] ?? $schedule->checkup_type,
            'schedule_date' => $schedule->schedule_date?->format('Y-m-d'),
            'end_date' => $schedule->end_date?->format('Y-m-d'),
            'school_class_id' => $schedule->school_class_id,
            'class_name' => $schedule->schoolClass?->class_name,
            'school_section_id' => $schedule->school_section_id,
            'section_name' => $schedule->schoolSection?->section_name,
            'target_scope' => $schedule->target_scope,
            'target_scope_label' => HealthCheckupSchedule::TARGET_SCOPES[$schedule->target_scope] ?? $schedule->target_scope,
            'target_student_ids' => (array) ($schedule->target_student_ids ?? []),
            'examiner_name' => $schedule->examiner_name,
            'examiner_id' => $schedule->examiner_id,
            'examiner_user_name' => $this->healthDisplayName($schedule->examiner),
            'venue' => $schedule->venue,
            'consent_required' => (bool) $schedule->consent_required,
            'status' => $schedule->status,
            'status_label' => HealthCheckupSchedule::STATUSES[$schedule->status] ?? $schedule->status,
            'instructions' => $schedule->instructions,
            'notes' => $schedule->notes,
            'created_at' => $schedule->created_at?->toIso8601String(),
            'updated_at' => $schedule->updated_at?->toIso8601String(),
        ];
        if ($withStats) {
            $counts = HealthCheckup::where('tenant_id', $schedule->tenant_id)
                ->where('schedule_id', $schedule->id)
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');
            $targetCount = $this->scheduleTargetQuery($schedule)->count();
            $totalRecords = (int) $counts->sum();
            $done = (int) ($counts['done'] ?? 0);
            $data['stats'] = [
                'target_students' => $targetCount,
                'total_records' => $totalRecords,
                'done' => $done,
                'pending' => (int) ($counts['pending'] ?? 0),
                'absent' => (int) ($counts['absent'] ?? 0),
                'deferred' => (int) ($counts['deferred'] ?? 0),
                'not_scheduled' => max(0, $targetCount - $totalRecords),
                'completion_rate' => $targetCount > 0 ? round(($done / $targetCount) * 100, 2) : 0.0,
            ];
        }

        return $data;
    }

    public function listSchedules(string $tenantId, array $filters = [], int $perPage = 25): array
    {
        $query = HealthCheckupSchedule::where('tenant_id', $tenantId)->with(['schoolClass', 'schoolSection', 'examiner']);
        if (! empty($filters['checkup_type'])) {
            $query->where('checkup_type', $filters['checkup_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['class_id'])) {
            $query->where('school_class_id', $filters['class_id']);
        }
        if (! empty($filters['section_id'])) {
            $query->where('school_section_id', $filters['section_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('schedule_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('schedule_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('title', 'ilike', $like)->orWhere('schedule_code', 'ilike', $like);
            });
        }
        $paginator = $query->orderByDesc('schedule_date')->paginate($perPage);
        $paginator->through(fn (HealthCheckupSchedule $schedule) => $this->schedulePayload($schedule, true));

        return $paginator->toArray();
    }

    protected function validateScheduleReferences(string $tenantId, array $data, ?HealthCheckupSchedule $existing = null): void
    {
        $classId = $data['school_class_id'] ?? $existing?->school_class_id;
        if ($classId && ! SchoolClass::where('tenant_id', $tenantId)->find($classId)) {
            $this->fail('school_class_id', 'Selected class does not exist.');
        }
        $sectionId = $data['school_section_id'] ?? $existing?->school_section_id;
        if ($sectionId && ! SchoolSection::where('tenant_id', $tenantId)->find($sectionId)) {
            $this->fail('school_section_id', 'Selected section does not exist.');
        }
        $examinerId = $data['examiner_id'] ?? null;
        if ($examinerId) {
            $this->findTenantUser($tenantId, $examinerId, 'examiner_id', true);
        }
    }

    public function createSchedule(string $tenantId, array $data, $actor): array
    {
        $this->validateScheduleReferences($tenantId, $data);
        $prefix = 'HC-'.now()->format('Ym').'-';
        $code = $this->nextNumber(HealthCheckupSchedule::class, $tenantId, 'schedule_code', $prefix);
        $schedule = HealthCheckupSchedule::create([
            'tenant_id' => $tenantId,
            'schedule_code' => $code,
            'title' => $data['title'] ?? (HealthCheckupSchedule::CHECKUP_TYPES[$data['checkup_type']] ?? 'Health Checkup'),
            'checkup_type' => $data['checkup_type'],
            'schedule_date' => $data['schedule_date'],
            'end_date' => $data['end_date'] ?? null,
            'school_class_id' => $data['school_class_id'] ?? null,
            'school_section_id' => $data['school_section_id'] ?? null,
            'target_scope' => $data['target_scope'] ?? 'class',
            'target_student_ids' => $data['target_student_ids'] ?? null,
            'examiner_name' => $data['examiner_name'] ?? null,
            'examiner_id' => $data['examiner_id'] ?? null,
            'venue' => $data['venue'] ?? null,
            'consent_required' => (bool) ($data['consent_required'] ?? false),
            'status' => $data['status'] ?? 'scheduled',
            'instructions' => $data['instructions'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor?->id,
            'updated_by' => $actor?->id,
        ]);

        return $this->schedulePayload($schedule->fresh(), true);
    }

    public function showSchedule(string $tenantId, string $id): array
    {
        $schedule = $this->findSchedule($tenantId, $id);
        $payload = $this->schedulePayload($schedule, true);
        $payload['checkups'] = HealthCheckup::where('tenant_id', $tenantId)
            ->where('schedule_id', $schedule->id)
            ->with(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'schedule', 'examiner'])
            ->orderBy('checkup_date')
            ->get()
            ->map(fn (HealthCheckup $checkup) => $this->checkupPayload($checkup))
            ->all();

        return $payload;
    }

    public function updateSchedule(string $tenantId, string $id, array $data, $actor): array
    {
        $schedule = $this->findSchedule($tenantId, $id);
        $this->validateScheduleReferences($tenantId, $data, $schedule);
        $fields = [
            'title', 'checkup_type', 'schedule_date', 'end_date', 'school_class_id', 'school_section_id',
            'target_scope', 'target_student_ids', 'examiner_name', 'examiner_id', 'venue', 'consent_required',
            'status', 'instructions', 'notes',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $schedule->{$field} = $data[$field];
            }
        }
        $schedule->updated_by = $actor?->id;
        $schedule->save();

        return $this->schedulePayload($schedule->fresh(), true);
    }

    public function deleteSchedule(string $tenantId, string $id): array
    {
        $schedule = $this->findSchedule($tenantId, $id);
        if ($schedule->checkups()->exists()) {
            $this->fail('schedule', 'Schedule has linked checkup records and cannot be deleted.');
        }
        $payload = $this->schedulePayload($schedule);
        $schedule->delete();

        return ['deleted' => true, 'schedule' => $payload];
    }

    public function generateScheduleRecords(string $tenantId, string $id, array $data, $actor): array
    {
        $schedule = $this->findSchedule($tenantId, $id);
        $overrideIds = null;
        if (! empty($data['student_ids']) && is_array($data['student_ids'])) {
            $overrideIds = array_values(array_filter($data['student_ids']));
        }
        $students = $this->scheduleTargetQuery($schedule, $overrideIds)->orderBy('name_en')->get();
        $created = 0;
        $skipped = 0;
        $records = [];
        foreach ($students as $student) {
            $exists = HealthCheckup::where('tenant_id', $tenantId)
                ->where('schedule_id', $schedule->id)
                ->where('student_id', $student->id)
                ->exists();
            if ($exists) {
                $skipped++;
                continue;
            }
            $checkup = HealthCheckup::create([
                'tenant_id' => $tenantId,
                'student_id' => $student->id,
                'schedule_id' => $schedule->id,
                'checkup_date' => $data['checkup_date'] ?? $schedule->schedule_date?->format('Y-m-d') ?? now()->format('Y-m-d'),
                'checkup_type' => $schedule->checkup_type,
                'doctor_name' => $schedule->examiner_name,
                'examiner_id' => $schedule->examiner_id,
                'status' => 'pending',
                'consent_required' => (bool) $schedule->consent_required,
                'notes' => $schedule->instructions,
                'created_by' => $actor?->id,
            ]);
            $created++;
            $records[] = $this->checkupPayload($checkup->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'schedule', 'examiner']));
        }
        if ($created > 0 && $schedule->status === 'scheduled') {
            $schedule->status = 'in_progress';
            $schedule->updated_by = $actor?->id;
            $schedule->save();
        }

        return [
            'schedule' => $this->schedulePayload($schedule->fresh(), true),
            'target_students' => $students->count(),
            'created_count' => $created,
            'skipped_count' => $skipped,
            'records' => $records,
        ];
    }

    public function checkupPayload(HealthCheckup $checkup): array
    {
        $checkup->loadMissing(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'schedule', 'examiner']);
        $student = $checkup->student;

        return [
            'id' => $checkup->id,
            'tenant_id' => $checkup->tenant_id,
            'student_id' => $checkup->student_id,
            'student' => $student ? $this->healthStudentSummary($student) : null,
            'schedule_id' => $checkup->schedule_id,
            'schedule_title' => $checkup->schedule?->title,
            'checkup_date' => $checkup->checkup_date?->format('Y-m-d'),
            'checkup_type' => $checkup->checkup_type,
            'checkup_type_label' => HealthCheckupSchedule::CHECKUP_TYPES[$checkup->checkup_type] ?? $checkup->checkup_type,
            'examiner_id' => $checkup->examiner_id,
            'examiner_name' => $checkup->doctor_name ?: $this->healthDisplayName($checkup->examiner),
            'doctor_name' => $checkup->doctor_name,
            'findings' => $checkup->findings,
            'findings_level' => $checkup->findings_level,
            'findings_level_label' => self::FINDINGS_LEVELS[$checkup->findings_level] ?? null,
            'recommendations' => $checkup->recommendations,
            'follow_up_date' => $checkup->follow_up_date?->format('Y-m-d'),
            'referral_required' => (bool) $checkup->referral_required,
            'report_url' => $checkup->report_url,
            'status' => $checkup->status ?: 'done',
            'status_label' => self::RECORD_STATUSES[$checkup->status ?: 'done'] ?? null,
            'status_reason' => $checkup->status_reason,
            'parent_notified' => (bool) $checkup->parent_notified,
            'parent_notified_at' => $checkup->parent_notified_at?->toIso8601String(),
            'notification_result' => $checkup->notification_result,
            'consent_required' => (bool) $checkup->consent_required,
            'consent_given' => (bool) $checkup->consent_given,
            'consent_by' => $checkup->consent_by,
            'consent_at' => $checkup->consent_at?->toIso8601String(),
            'notes' => $checkup->notes,
            'created_by' => $checkup->created_by,
            'created_at' => $checkup->created_at?->toIso8601String(),
            'updated_at' => $checkup->updated_at?->toIso8601String(),
        ];
    }

    public function listCheckups(string $tenantId, array $filters = [], int $perPage = 25): array
    {
        $query = HealthCheckup::where('tenant_id', $tenantId)
            ->with(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'schedule', 'examiner']);
        if (! empty($filters['student_id'])) {
            $student = $this->resolveHealthStudent($tenantId, $filters['student_id']);
            $query->where('student_id', $student->id);
        }
        if (! empty($filters['schedule_id'])) {
            $query->where('schedule_id', $filters['schedule_id']);
        }
        if (! empty($filters['checkup_type'])) {
            $query->where('checkup_type', $filters['checkup_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['findings_level'])) {
            $query->where('findings_level', $filters['findings_level']);
        }
        if (array_key_exists('referral_required', $filters) && $filters['referral_required'] !== null && $filters['referral_required'] !== '') {
            $query->where('referral_required', filter_var($filters['referral_required'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('checkup_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('checkup_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['class_id']) || ! empty($filters['section_id']) || ! empty($filters['gender']) || ! empty($filters['search'])) {
            $query->whereHas('student', function ($studentQuery) use ($filters) {
                $this->applyHealthStudentFilters($studentQuery, $filters);
            });
        }
        $paginator = $query->orderByDesc('checkup_date')->orderByDesc('created_at')->paginate($perPage);
        $paginator->through(fn (HealthCheckup $checkup) => $this->checkupPayload($checkup));

        return $paginator->toArray();
    }

    protected function validateCheckupReferences(string $tenantId, array $data): void
    {
        if (! empty($data['schedule_id'])) {
            $this->findSchedule($tenantId, $data['schedule_id']);
        }
        if (! empty($data['examiner_id'])) {
            $this->findTenantUser($tenantId, $data['examiner_id'], 'examiner_id', true);
        }
    }

    public function createCheckup(string $tenantId, array $data, $actor): array
    {
        $student = $this->resolveHealthStudent($tenantId, $data['student_id'] ?? null);
        $this->validateCheckupReferences($tenantId, $data);
        $consentGiven = (bool) ($data['consent_given'] ?? false);
        $checkup = HealthCheckup::create([
            'tenant_id' => $tenantId,
            'student_id' => $student->id,
            'schedule_id' => $data['schedule_id'] ?? null,
            'checkup_date' => $data['checkup_date'],
            'checkup_type' => $data['checkup_type'],
            'doctor_name' => $data['doctor_name'] ?? ($data['examiner_name'] ?? null),
            'examiner_id' => $data['examiner_id'] ?? null,
            'findings' => $data['findings'] ?? null,
            'findings_level' => $data['findings_level'] ?? null,
            'recommendations' => $data['recommendations'] ?? null,
            'follow_up_date' => $data['follow_up_date'] ?? null,
            'referral_required' => (bool) ($data['referral_required'] ?? false),
            'report_url' => $data['report_url'] ?? null,
            'status' => $data['status'] ?? 'done',
            'status_reason' => $data['status_reason'] ?? null,
            'parent_notified' => false,
            'consent_required' => (bool) ($data['consent_required'] ?? false),
            'consent_given' => $consentGiven,
            'consent_by' => $data['consent_by'] ?? null,
            'consent_at' => $consentGiven ? now() : null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor?->id,
        ]);

        return $this->checkupPayload($checkup->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'schedule', 'examiner']));
    }

    public function showCheckup(string $tenantId, string $id): array
    {
        return $this->checkupPayload($this->findCheckup($tenantId, $id));
    }

    public function updateCheckup(string $tenantId, string $id, array $data, $actor): array
    {
        $checkup = $this->findCheckup($tenantId, $id);
        $this->validateCheckupReferences($tenantId, $data);
        $fields = [
            'schedule_id', 'checkup_date', 'checkup_type', 'doctor_name', 'examiner_id', 'findings',
            'findings_level', 'recommendations', 'follow_up_date', 'referral_required', 'report_url',
            'status', 'status_reason', 'consent_required', 'consent_given', 'consent_by', 'notes',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $checkup->{$field} = $data[$field];
            }
        }
        if (array_key_exists('examiner_name', $data) && ! array_key_exists('doctor_name', $data)) {
            $checkup->doctor_name = $data['examiner_name'];
        }
        if (array_key_exists('consent_given', $data)) {
            $checkup->consent_at = $data['consent_given'] ? now() : null;
        }
        $checkup->save();

        return $this->checkupPayload($checkup->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'schedule', 'examiner']));
    }

    public function deleteCheckup(string $tenantId, string $id): array
    {
        $checkup = $this->findCheckup($tenantId, $id);
        $payload = $this->checkupPayload($checkup);
        $checkup->delete();

        return ['deleted' => true, 'checkup' => $payload];
    }

    public function updateStatus(string $tenantId, string $id, array $data, $actor): array
    {
        $checkup = $this->findCheckup($tenantId, $id);
        $status = $data['status'];
        if (! array_key_exists($status, self::RECORD_STATUSES)) {
            $this->fail('status', 'Invalid checkup status.');
        }
        if (in_array($status, ['absent', 'deferred'], true) && empty($data['status_reason'])) {
            $this->fail('status_reason', 'Status reason is required for absent or deferred checkups.');
        }
        $checkup->status = $status;
        if (array_key_exists('status_reason', $data)) {
            $checkup->status_reason = $data['status_reason'];
        }
        foreach (['checkup_date', 'findings', 'findings_level', 'recommendations', 'follow_up_date', 'referral_required', 'report_url', 'consent_given', 'consent_by'] as $field) {
            if (array_key_exists($field, $data)) {
                $checkup->{$field} = $data[$field];
            }
        }
        if (array_key_exists('consent_given', $data)) {
            $checkup->consent_at = $data['consent_given'] ? now() : null;
        }
        $checkup->save();

        return $this->checkupPayload($checkup->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'schedule', 'examiner']));
    }

    public function notifyParent(string $tenantId, string $id, $actor): array
    {
        $checkup = $this->findCheckup($tenantId, $id);
        $checkup->loadMissing(['student', 'schedule']);
        if ($checkup->status !== 'done') {
            $this->fail('status', 'Parent notice can only be sent after the checkup is completed.');
        }
        $student = $checkup->student;
        if (! $student) {
            $this->fail('student', 'Student not found for this checkup.');
        }
        $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        $typeLabel = HealthCheckupSchedule::CHECKUP_TYPES[$checkup->checkup_type] ?? $checkup->checkup_type;
        $findingsLabel = self::FINDINGS_LEVELS[$checkup->findings_level] ?? null;
        $variables = $this->healthStudentNotificationVariables($student, [
            'checkup_type' => $typeLabel,
            'checkup_date' => $checkup->checkup_date?->format('d M Y') ?? now()->format('d M Y'),
            'findings_level' => $findingsLabel ?? 'Not specified',
            'findings' => Str::limit((string) ($checkup->findings ?? 'No detailed findings recorded.'), 240),
            'recommendations' => Str::limit((string) ($checkup->recommendations ?? ''), 240),
            'referral_required' => $checkup->referral_required ? 'Yes' : 'No',
            'follow_up_date' => $checkup->follow_up_date?->format('d M Y') ?? '',
            'examiner_name' => $checkup->doctor_name ?: $this->healthDisplayName($checkup->examiner),
            'message' => 'Health checkup completed. Please review the findings and recommendations.',
        ]);
        $result = $this->notifyStudentFamily($student, 'health.checkup.parent_notice', $variables, ['sms']);
        $checkup->parent_notified = true;
        $checkup->parent_notified_at = now();
        $checkup->notification_result = $result;
        $checkup->save();

        return [
            'checkup' => $this->checkupPayload($checkup->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'schedule', 'examiner'])),
            'notification' => $result,
        ];
    }

    public function summary(string $tenantId, array $filters = []): array
    {
        $query = HealthCheckup::where('tenant_id', $tenantId)
            ->with(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection']);
        if (! empty($filters['checkup_type'])) {
            $query->where('checkup_type', $filters['checkup_type']);
        }
        if (! empty($filters['schedule_id'])) {
            $query->where('schedule_id', $filters['schedule_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('checkup_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('checkup_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['class_id']) || ! empty($filters['section_id']) || ! empty($filters['gender']) || ! empty($filters['search']) || ! empty($filters['student_id'])) {
            $query->whereHas('student', function ($studentQuery) use ($filters) {
                $this->applyHealthStudentFilters($studentQuery, $filters);
            });
        }
        $checkups = $query->get();
        $statusCounts = ['done' => 0, 'pending' => 0, 'absent' => 0, 'deferred' => 0];
        $byClass = [];
        $commonFindings = [];
        $referralStatuses = ['done' => 0, 'pending' => 0, 'absent' => 0, 'deferred' => 0];
        $referralCount = 0;
        $followUpDue = 0;
        $typeCounts = [];
        foreach ($checkups as $checkup) {
            $status = $checkup->status ?: 'done';
            if (! isset($statusCounts[$status])) {
                $statusCounts[$status] = 0;
            }
            $statusCounts[$status]++;
            $student = $checkup->student;
            $className = $student?->currentAcademic?->schoolClass?->class_name ?: 'Unassigned';
            if (! isset($byClass[$className])) {
                $byClass[$className] = [
                    'class_name' => $className,
                    'total' => 0,
                    'done' => 0,
                    'pending' => 0,
                    'absent' => 0,
                    'deferred' => 0,
                    'referral_count' => 0,
                ];
            }
            $byClass[$className]['total']++;
            if (isset($byClass[$className][$status])) {
                $byClass[$className][$status]++;
            }
            if ($checkup->findings_level) {
                $label = self::FINDINGS_LEVELS[$checkup->findings_level] ?? $checkup->findings_level;
                if (! isset($commonFindings[$label])) {
                    $commonFindings[$label] = ['findings_level' => $checkup->findings_level, 'label' => $label, 'count' => 0];
                }
                $commonFindings[$label]['count']++;
            }
            $typeLabel = HealthCheckupSchedule::CHECKUP_TYPES[$checkup->checkup_type] ?? $checkup->checkup_type;
            if (! isset($typeCounts[$typeLabel])) {
                $typeCounts[$typeLabel] = ['checkup_type' => $checkup->checkup_type, 'label' => $typeLabel, 'count' => 0];
            }
            $typeCounts[$typeLabel]['count']++;
            if ($checkup->referral_required) {
                $referralCount++;
                $byClass[$className]['referral_count']++;
                if (isset($referralStatuses[$status])) {
                    $referralStatuses[$status]++;
                }
                if ($checkup->follow_up_date && $checkup->follow_up_date->lte(now()->startOfDay())) {
                    $followUpDue++;
                }
            }
        }
        foreach ($byClass as $class => $row) {
            $byClass[$class]['completion_rate'] = $row['total'] > 0 ? round(($row['done'] / $row['total']) * 100, 2) : 0.0;
        }
        usort($byClass, fn ($a, $b) => strcmp($a['class_name'], $b['class_name']));
        usort($commonFindings, fn ($a, $b) => $b['count'] <=> $a['count']);
        $total = $checkups->count();
        if ($commonFindings) {
            foreach ($commonFindings as $key => $finding) {
                $commonFindings[$key]['percent'] = $total > 0 ? round(($finding['count'] / $total) * 100, 2) : 0.0;
            }
        }

        $studentsQuery = Student::where('tenant_id', $tenantId);
        $this->applyHealthStudentFilters($studentsQuery, $filters);
        $studentIds = $studentsQuery->pluck('id');
        $profiles = StudentHealthProfile::where('tenant_id', $tenantId)->whereIn('student_id', $studentIds)->get();
        $healthStatusDistribution = [];
        foreach ($profiles->groupBy('health_category') as $category => $group) {
            $healthStatusDistribution[] = [
                'health_category' => $category ?: 'normal',
                'label' => StudentHealthProfile::HEALTH_CATEGORIES[$category ?: 'normal'] ?? $category,
                'count' => $group->count(),
                'percent' => $profiles->count() > 0 ? round(($group->count() / $profiles->count()) * 100, 2) : 0.0,
            ];
        }
        $generalStatusDistribution = [];
        foreach ($profiles->groupBy('general_health_status') as $status => $group) {
            $generalStatusDistribution[] = [
                'general_health_status' => $status ?: 'healthy',
                'label' => StudentHealthProfile::GENERAL_HEALTH_STATUSES[$status ?: 'healthy'] ?? $status,
                'count' => $group->count(),
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'filters' => $filters,
            'totals' => [
                'checkups' => $total,
                'done' => $statusCounts['done'] ?? 0,
                'pending' => $statusCounts['pending'] ?? 0,
                'absent' => $statusCounts['absent'] ?? 0,
                'deferred' => $statusCounts['deferred'] ?? 0,
                'referral_count' => $referralCount,
                'follow_up_due' => $followUpDue,
                'profiles' => $profiles->count(),
            ],
            'status_distribution' => $statusCounts,
            'class_wise_status' => $byClass,
            'health_status_distribution' => $healthStatusDistribution,
            'general_health_status_distribution' => $generalStatusDistribution,
            'common_findings' => $commonFindings,
            'checkup_type_distribution' => array_values($typeCounts),
            'referral_summary' => [
                'total' => $referralCount,
                'statuses' => $referralStatuses,
                'follow_up_due' => $followUpDue,
            ],
        ];
    }
}
