<?php

namespace App\Services\Health\Concerns;

use App\Models\Allergy;
use App\Models\HealthAppointment;
use App\Models\HealthDoctor;
use App\Models\HealthDoctorSchedule;
use App\Models\HealthDispensing;
use App\Models\HealthMedicine;
use App\Models\HealthMedicineBatch;
use App\Models\HealthPrescription;
use App\Models\HealthReferral;
use App\Models\HealthReferralFollowup;
use App\Models\HealthRestBed;
use App\Models\HealthRestRecord;
use App\Models\HealthVisit;
use App\Models\HealthVisitQueue;
use App\Models\MedicalCondition;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Visitor;
use App\Services\Security\Concerns\SecurityGateHelpers;
use Carbon\Carbon;
use Illuminate\Support\Str;

trait HealthHelpers
{
    use SecurityGateHelpers;

    protected function healthSchoolName(string $tenantId): string
    {
        $tenant = Tenant::find($tenantId);

        return (string) ($tenant?->name_en ?: $tenant?->name_bn ?: '');
    }

    protected function healthDisplayName(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        return $user->name_en ?: ($user->name_bn ?: $user->email);
    }

    protected function healthRoleSlugs(User $user): array
    {
        try {
            return $user->roles()->pluck('roles.slug')->filter()->values()->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    protected function normalizeHealthTime($value): ?string
    {
        $time = $this->formatTimeValue($value);
        if ($time === null) {
            return null;
        }

        return strlen($time) >= 5 ? substr($time, 0, 5) : $time;
    }

    protected function healthMinutesBetween(?string $start, ?string $end): ?int
    {
        if ($start === null || $end === null || $start === '' || $end === '') {
            return null;
        }

        return $this->timeToMinutes($end) - $this->timeToMinutes($start);
    }

    protected function assertPatientType(string $patientType): void
    {
        if (! array_key_exists($patientType, HealthVisit::PATIENT_TYPES)) {
            $this->fail('patient_type', 'Invalid patient type selected.');
        }
    }

    protected function emptyNotificationResult(): array
    {
        return [
            'targeted' => 0,
            'rules' => 0,
            'recipients' => 0,
            'queued' => 0,
            'skipped_unsubscribed' => 0,
            'skipped_cooldown' => 0,
            'skipped_no_channel' => 0,
        ];
    }

    /**
     * Resolve a patient (student/teacher/staff/visitor) and build the auto-fill
     * snapshot used by visit registration, prescriptions and referrals.
     */
    public function patientSnapshot(string $tenantId, string $patientType, ?string $identifier): array
    {
        $this->assertPatientType($patientType);
        $identifier = trim((string) $identifier);
        if ($identifier === '') {
            $this->fail('patient_id', 'Patient is required.');
        }

        if ($patientType === 'student') {
            $student = $this->resolveStudent($tenantId, $identifier);
            $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
            $allergies = Allergy::where('tenant_id', $tenantId)
                ->where('student_id', $student->id)
                ->where('is_active', true)
                ->get()
                ->map(fn (Allergy $allergy) => [
                    'allergy_name' => $allergy->allergy_name,
                    'allergy_type' => $allergy->allergy_type,
                    'severity' => $allergy->severity,
                    'reaction' => $allergy->reaction,
                ])
                ->all();
            $conditions = MedicalCondition::where('tenant_id', $tenantId)
                ->where('student_id', $student->id)
                ->where('is_active', true)
                ->get()
                ->map(fn (MedicalCondition $condition) => [
                    'condition_name' => $condition->condition_name,
                    'condition_type' => $condition->condition_type,
                    'description' => $condition->description,
                    'medication' => $condition->medication,
                ])
                ->all();
            $guardian = $this->primaryGuardian($student);
            $academic = $student->currentAcademic;

            return [
                'patient_type' => 'student',
                'patient_id' => $student->id,
                'patient_code' => $student->student_id,
                'patient_name' => $student->name_en ?: ($student->name_bn ?: $student->student_id),
                'patient_photo_url' => $student->photo_url,
                'patient_gender' => $student->gender,
                'patient_dob' => $student->date_of_birth?->format('Y-m-d'),
                'blood_group' => $student->blood_group,
                'known_allergies' => $allergies,
                'chronic_conditions' => $conditions,
                'school_class_id' => $academic?->school_class_id,
                'class_name' => $academic?->schoolClass?->class_name,
                'school_section_id' => $academic?->school_section_id,
                'section_name' => $academic?->schoolSection?->section_name,
                'department' => null,
                'designation' => null,
                'mobile' => $student->mobile,
                'email' => $student->email,
                'guardian_name' => $guardian?->name_en ?: $guardian?->name_bn,
                'guardian_mobile' => $guardian?->mobile,
                'guardian_email' => $guardian?->email,
                'guardian_relation' => $guardian?->guardian_type,
            ];
        }

        if ($patientType === 'teacher' || $patientType === 'staff') {
            $staffType = $patientType === 'teacher' ? 'teacher' : 'employee';
            $staff = $this->resolveStaff($tenantId, [
                'staff_type' => $staffType,
                'staff_id' => $identifier,
            ]);
            $user = $staff['user'];

            return [
                'patient_type' => $patientType,
                'patient_id' => $staff['staff_id'],
                'patient_code' => $staff['staff_code'],
                'patient_name' => $staff['staff_name'],
                'patient_photo_url' => $staff['photo_url'] ?? null,
                'patient_gender' => null,
                'patient_dob' => null,
                'blood_group' => null,
                'known_allergies' => [],
                'chronic_conditions' => [],
                'school_class_id' => null,
                'class_name' => null,
                'school_section_id' => null,
                'section_name' => null,
                'department' => $staff['department'] ?? null,
                'designation' => $staff['designation'] ?? null,
                'mobile' => $user?->phone,
                'email' => $user?->email,
                'guardian_name' => null,
                'guardian_mobile' => null,
                'guardian_email' => null,
                'guardian_relation' => null,
            ];
        }

        // Visitor
        $visitor = Visitor::where('tenant_id', $tenantId)
            ->where(function ($query) use ($identifier) {
                if (Str::isUuid($identifier)) {
                    $query->orWhere('id', $identifier);
                }
                $query->orWhere('visitor_code', $identifier)->orWhere('mobile', $identifier);
            })
            ->first();
        if (! $visitor) {
            $this->fail('patient_id', 'Visitor not found.');
        }

        return [
            'patient_type' => 'visitor',
            'patient_id' => $visitor->id,
            'patient_code' => $visitor->visitor_code,
            'patient_name' => $visitor->name_en ?: ($visitor->name_bn ?: $visitor->visitor_code),
            'patient_photo_url' => $visitor->photo_url,
            'patient_gender' => null,
            'patient_dob' => null,
            'blood_group' => null,
            'known_allergies' => [],
            'chronic_conditions' => [],
            'school_class_id' => null,
            'class_name' => null,
            'school_section_id' => null,
            'section_name' => null,
            'department' => $visitor->organization,
            'designation' => null,
            'mobile' => $visitor->mobile,
            'email' => null,
            'guardian_name' => null,
            'guardian_mobile' => null,
            'guardian_email' => null,
            'guardian_relation' => null,
        ];
    }

    protected function visitPatientArray(HealthVisit $visit): array
    {
        return [
            'patient_type' => $visit->patient_type,
            'patient_id' => $visit->patient_id,
            'patient_code' => $visit->patient_code,
            'patient_name' => $visit->patient_name,
            'patient_photo_url' => $visit->patient_photo_url,
            'patient_gender' => $visit->patient_gender,
            'patient_dob' => $visit->patient_dob?->format('Y-m-d'),
            'blood_group' => $visit->blood_group,
            'known_allergies' => (array) ($visit->known_allergies ?? []),
            'chronic_conditions' => (array) ($visit->chronic_conditions ?? []),
            'school_class_id' => $visit->school_class_id,
            'class_name' => $visit->class_name,
            'school_section_id' => $visit->school_section_id,
            'section_name' => $visit->section_name,
            'department' => $visit->department,
            'designation' => $visit->designation,
        ];
    }

    /**
     * Notify a student's linked parent users; when no parent app user exists,
     * fall back to direct SMS/email to the primary guardian contact.
     */
    protected function notifyStudentFamily(Student $student, string $eventKey, array $variables, array $directChannels = ['sms']): array
    {
        $tenantId = $student->tenant_id;
        $parentIds = $this->studentParentUserIds($student);
        $engineResult = $this->notifyHealthUsers($tenantId, $eventKey, $variables, $parentIds);
        $directQueued = 0;

        if (! $parentIds) {
            $guardian = $this->primaryGuardian($student);
            if ($guardian) {
                $directQueued = $this->queueGuardianContact($guardian, $tenantId, $eventKey, $variables, $directChannels);
            }
        }

        return [
            'parent_user_ids' => $parentIds,
            'engine' => $engineResult,
            'direct_queued' => $directQueued,
            'queued' => ((int) ($engineResult['queued'] ?? 0)) + $directQueued,
        ];
    }

    protected function queueGuardianContact(StudentGuardian $guardian, string $tenantId, string $eventKey, array $variables, array $channels): int
    {
        $queued = 0;
        $phone = trim((string) $guardian->mobile);
        $email = trim((string) $guardian->email);

        foreach ($channels as $channel) {
            try {
                if ($channel === 'sms' && $phone !== '') {
                    $notification = $this->dispatcher->queue($tenantId, $eventKey, 'sms', $variables, null, 'guardian', $phone, null);
                    if ($notification !== null) {
                        $queued++;
                    }
                } elseif ($channel === 'email' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $notification = $this->dispatcher->queue($tenantId, $eventKey, 'email', $variables, null, 'guardian', null, $email);
                    if ($notification !== null) {
                        $queued++;
                    }
                }
            } catch (\Throwable $e) {
                // Keep clinical operations running even if notification queueing fails.
            }
        }

        return $queued;
    }

    protected function notifyStudentFamilyById(string $tenantId, ?string $patientType, ?string $patientId, string $eventKey, array $variables, array $directChannels = ['sms']): array
    {
        if ($patientType !== 'student' || ! $patientId || ! Str::isUuid($patientId)) {
            return [
                'parent_user_ids' => [],
                'engine' => $this->emptyNotificationResult(),
                'direct_queued' => 0,
                'queued' => 0,
            ];
        }
        $student = Student::where('tenant_id', $tenantId)->find($patientId);
        if (! $student) {
            return [
                'parent_user_ids' => [],
                'engine' => $this->emptyNotificationResult(),
                'direct_queued' => 0,
                'queued' => 0,
            ];
        }

        return $this->notifyStudentFamily($student, $eventKey, $variables, $directChannels);
    }

    protected function notifyClassTeacher(Student $student, string $eventKey, array $variables): array
    {
        $teacherUserIds = $this->classTeacherUserIds($student);

        return $this->notifyHealthUsers($student->tenant_id, $eventKey, $variables, $teacherUserIds) + [
            'teacher_user_ids' => $teacherUserIds,
        ];
    }

    protected function notifyHealthUsers(string $tenantId, string $eventKey, array $variables, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if (! $userIds) {
            return $this->emptyNotificationResult();
        }

        try {
            $result = $this->engine->trigger($tenantId, $eventKey, $variables, ['user_ids' => $userIds]);
        } catch (\Throwable $e) {
            return $this->emptyNotificationResult() + ['targeted' => count($userIds), 'error' => $e->getMessage()];
        }

        return $result + ['targeted' => count($userIds)];
    }

    protected function notifyHealthRoles(string $tenantId, string $eventKey, array $variables, array $roleSlugs = [], array $userTypes = []): array
    {
        $userIds = $this->usersForRoles($tenantId, $roleSlugs, $userTypes);

        return $this->notifyHealthUsers($tenantId, $eventKey, $variables, $userIds);
    }

    protected function notifyDoctorDirect(HealthDoctor $doctor, string $eventKey, array $variables, array $channels = ['sms', 'email']): int
    {
        $queued = 0;
        $mobile = trim((string) $doctor->mobile);
        $email = trim((string) $doctor->email);

        foreach ($channels as $channel) {
            try {
                if ($channel === 'sms' && $mobile !== '') {
                    $notification = $this->dispatcher->queue($doctor->tenant_id, $eventKey, 'sms', $variables, null, 'doctor', $mobile, null);
                    if ($notification !== null) {
                        $queued++;
                    }
                } elseif ($channel === 'email' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $notification = $this->dispatcher->queue($doctor->tenant_id, $eventKey, 'email', $variables, null, 'doctor', null, $email);
                    if ($notification !== null) {
                        $queued++;
                    }
                }
            } catch (\Throwable $e) {
                // Keep scheduling operations running even if notification queueing fails.
            }
        }

        return $queued;
    }

    protected function findHealthVisit(string $tenantId, string $id): HealthVisit
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $visit = HealthVisit::where('tenant_id', $tenantId)->find($id);
        if (! $visit) {
            abort(404);
        }

        return $visit;
    }

    protected function findHealthQueue(string $tenantId, string $id): HealthVisitQueue
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $queue = HealthVisitQueue::where('tenant_id', $tenantId)->find($id);
        if (! $queue) {
            abort(404);
        }

        return $queue;
    }

    protected function findHealthBed(string $tenantId, string $id): HealthRestBed
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $bed = HealthRestBed::where('tenant_id', $tenantId)->find($id);
        if (! $bed) {
            abort(404);
        }

        return $bed;
    }

    protected function findHealthRestRecord(string $tenantId, string $id): HealthRestRecord
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $record = HealthRestRecord::where('tenant_id', $tenantId)->find($id);
        if (! $record) {
            abort(404);
        }

        return $record;
    }

    protected function findHealthReferral(string $tenantId, string $id): HealthReferral
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $referral = HealthReferral::where('tenant_id', $tenantId)->find($id);
        if (! $referral) {
            abort(404);
        }

        return $referral;
    }

    protected function findHealthFollowup(string $tenantId, string $id): HealthReferralFollowup
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $followup = HealthReferralFollowup::where('tenant_id', $tenantId)->find($id);
        if (! $followup) {
            abort(404);
        }

        return $followup;
    }

    protected function findHealthDoctor(string $tenantId, string $id): HealthDoctor
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $doctor = HealthDoctor::where('tenant_id', $tenantId)->find($id);
        if (! $doctor) {
            abort(404);
        }

        return $doctor;
    }

    protected function findHealthSchedule(string $tenantId, string $id): HealthDoctorSchedule
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $schedule = HealthDoctorSchedule::where('tenant_id', $tenantId)->find($id);
        if (! $schedule) {
            abort(404);
        }

        return $schedule;
    }

    protected function findHealthAppointment(string $tenantId, string $id): HealthAppointment
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $appointment = HealthAppointment::where('tenant_id', $tenantId)->find($id);
        if (! $appointment) {
            abort(404);
        }

        return $appointment;
    }

    protected function findHealthMedicine(string $tenantId, string $id): HealthMedicine
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $medicine = HealthMedicine::where('tenant_id', $tenantId)->find($id);
        if (! $medicine) {
            abort(404);
        }

        return $medicine;
    }

    protected function findHealthBatch(string $tenantId, string $id): HealthMedicineBatch
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $batch = HealthMedicineBatch::where('tenant_id', $tenantId)->find($id);
        if (! $batch) {
            abort(404);
        }

        return $batch;
    }

    protected function findHealthPrescription(string $tenantId, string $id): HealthPrescription
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $prescription = HealthPrescription::where('tenant_id', $tenantId)->find($id);
        if (! $prescription) {
            abort(404);
        }

        return $prescription;
    }

    protected function findHealthDispensing(string $tenantId, string $id): HealthDispensing
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $dispensing = HealthDispensing::where('tenant_id', $tenantId)->find($id);
        if (! $dispensing) {
            abort(404);
        }

        return $dispensing;
    }

    protected function findTenantUser(string $tenantId, ?string $userId, string $field = 'user_id', bool $activeOnly = false): ?User
    {
        if ($userId === null || $userId === '') {
            return null;
        }
        if (! Str::isUuid($userId)) {
            $this->fail($field, 'Invalid user reference.');
        }
        $user = User::where('tenant_id', $tenantId)->find($userId);
        if (! $user) {
            $this->fail($field, 'Selected user does not exist.');
        }
        if ($activeOnly && $user->user_status !== 'active') {
            $this->fail($field, 'Selected user is not active.');
        }

        return $user;
    }

    protected function parseHealthDate($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof Carbon ? $value->copy() : Carbon::parse($value);
    }
}
