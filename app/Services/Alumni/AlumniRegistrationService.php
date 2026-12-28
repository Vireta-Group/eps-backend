<?php

namespace App\Services\Alumni;

use App\Models\AcademicYear;
use App\Models\Alumni;
use App\Models\AlumniBatch;
use App\Models\AlumniContact;
use App\Models\AlumniProfessionalProfile;
use App\Models\ExamResult;
use App\Models\Student;
use App\Models\StudentAcademicHistory;
use App\Models\StudentGuardian;
use App\Models\StudentParent;
use App\Models\StudentPhoto;
use App\Models\Tenant;
use App\Models\TransferCertificate;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Facades\DB;

class AlumniRegistrationService
{
    use AlumniHelpers;

    /**
     * Auto-register a graduate when a valid outgoing Transfer Certificate is issued.
     * Duplicate / received / cancelled TCs never trigger registration.
     */
    public function registerFromTransferCertificate(TransferCertificate $tc): ?Alumni
    {
        if (! $tc->tenant_id || ! $tc->student_id) {
            return null;
        }
        if ($tc->is_received || $tc->is_duplicate || $tc->original_tc_id || $tc->cancelled_at) {
            return null;
        }
        if (strtolower((string) $tc->status) === 'cancelled') {
            return null;
        }

        $student = Student::withTrashed()
            ->where('tenant_id', $tc->tenant_id)
            ->where('id', $tc->student_id)
            ->first();
        if (! $student) {
            return null;
        }

        $existing = Alumni::where('tenant_id', $tc->tenant_id)
            ->where('student_id', $student->id)
            ->first();
        if ($existing) {
            return $existing;
        }

        $issueYear = null;
        if ($tc->issue_date) {
            $issueYear = (int) date('Y', strtotime((string) $tc->issue_date));
        }

        [$alumni] = $this->registerStudent($student, [
            'source' => Alumni::SOURCE_TC,
            'transfer_certificate_id' => $tc->id,
            'graduation_year' => $issueYear,
        ]);

        return $alumni;
    }

    /**
     * Future-proof hook for graduation status updates on students.
     */
    public function syncFromStudentSaved(Student $student): ?Alumni
    {
        if (! $student->tenant_id) {
            return null;
        }
        if (! in_array(strtolower((string) $student->status), ['graduated', 'passed', 'completed'], true)) {
            return null;
        }

        $existing = Alumni::where('tenant_id', $student->tenant_id)
            ->where('student_id', $student->id)
            ->first();
        if ($existing) {
            return $existing;
        }

        [$alumni] = $this->registerStudent($student, [
            'source' => Alumni::SOURCE_GRADUATION,
            'graduation_year' => now()->year,
        ]);

        return $alumni;
    }

    /**
     * Graduate a student from the admin API: create alumni record + mark student inactive.
     *
     * @return array{alumni: Alumni, created: bool}
     */
    public function graduateStudent(string $tenantId, Student $student, array $data, User $actor): array
    {
        if ($student->tenant_id !== $tenantId) {
            abort(404);
        }

        $existing = Alumni::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->first();
        if ($existing) {
            $this->fail('This student is already registered in the alumni database.');
        }

        $year = isset($data['graduation_year']) ? (int) $data['graduation_year'] : now()->year;

        return DB::transaction(function () use ($tenantId, $student, $data, $actor, $year) {
            $options = [
                'source' => Alumni::SOURCE_GRADUATION,
                'graduation_year' => $year,
                'final_gpa' => $data['final_gpa'] ?? null,
                'final_grade' => $data['final_grade'] ?? null,
                'result_summary' => $data['result_summary'] ?? null,
                'awards_achievements' => $data['awards_achievements'] ?? null,
                'co_curricular_activities' => $data['co_curricular_activities'] ?? null,
            ];

            [$alumni, $created] = $this->registerStudent($student, $options, $actor);

            $student->update([
                'is_active' => false,
                'updated_by' => $actor->id,
            ]);

            return ['alumni' => $alumni, 'created' => $created];
        });
    }

    /**
     * Idempotent registration from a Student record.
     *
     * @return array{0: Alumni, 1: bool}
     */
    public function registerStudent(Student $student, array $options = [], ?User $actor = null): array
    {
        $tenantId = $student->tenant_id;
        $source = $options['source'] ?? Alumni::SOURCE_MANUAL;
        $graduationYear = $options['graduation_year'] ?? null;
        $graduationYear = $graduationYear ? (int) $graduationYear : now()->year;

        $result = DB::transaction(function () use ($tenantId, $student, $options, $source, $graduationYear, $actor) {
            // Serialize Alumni ID generation per tenant.
            Tenant::whereKey($tenantId)->lockForUpdate()->first();

            $existing = Alumni::where('tenant_id', $tenantId)
                ->where('student_id', $student->id)
                ->first();
            if ($existing) {
                return [$existing, false];
            }

            $batch = $this->ensureBatch($tenantId, $graduationYear, $actor);

            $academic = StudentAcademicHistory::where('tenant_id', $tenantId)
                ->where('student_id', $student->id)
                ->where('is_current', true)
                ->with(['schoolClass', 'schoolSection', 'academicYear'])
                ->first();
            if (! $academic) {
                $academic = StudentAcademicHistory::where('tenant_id', $tenantId)
                    ->where('student_id', $student->id)
                    ->orderByDesc('created_at')
                    ->with(['schoolClass', 'schoolSection', 'academicYear'])
                    ->first();
            }

            $examResult = ExamResult::where('tenant_id', $tenantId)
                ->where('student_id', $student->id)
                ->orderByDesc('published_at')
                ->orderByDesc('created_at')
                ->first();

            $photo = StudentPhoto::where('tenant_id', $tenantId)
                ->where('student_id', $student->id)
                ->where('is_current', true)
                ->value('photo_url');

            $guardians = StudentGuardian::where('tenant_id', $tenantId)
                ->where('student_id', $student->id)
                ->orderByDesc('is_primary')
                ->get();
            $parentLinks = StudentParent::where('student_id', $student->id)
                ->with('user')
                ->get();

            $parentReference = [
                'father_name' => $student->father_name,
                'mother_name' => $student->mother_name,
                'guardians' => $guardians->map(fn (StudentGuardian $guardian) => [
                    'guardian_type' => $guardian->guardian_type,
                    'name_en' => $guardian->name_en,
                    'name_bn' => $guardian->name_bn,
                    'occupation' => $guardian->occupation,
                    'mobile' => $guardian->mobile,
                    'email' => $guardian->email,
                    'nid_number' => $guardian->nid_number,
                    'address' => $guardian->address,
                    'is_primary' => (bool) $guardian->is_primary,
                ])->values()->all(),
                'parents' => $parentLinks->map(fn (StudentParent $link) => [
                    'user_id' => $link->user_id,
                    'name' => $link->user ? ($link->user->name_en ?: ($link->user->name_bn ?: $link->user->email)) : null,
                    'email' => $link->user?->email,
                    'phone' => $link->user?->phone,
                    'relationship' => $link->relationship,
                    'is_primary' => (bool) $link->is_primary,
                ])->values()->all(),
            ];

            $schoolRecord = [
                'student_id' => $student->id,
                'name_en' => $student->name_en,
                'name_bn' => $student->name_bn,
                'name_ar' => $student->name_ar,
                'father_name' => $student->father_name,
                'mother_name' => $student->mother_name,
                'date_of_birth' => $student->date_of_birth?->toDateString(),
                'gender' => $student->gender,
                'blood_group' => $student->blood_group,
                'religion' => $student->religion,
                'nationality' => $student->nationality,
                'birth_reg_no' => $student->birth_reg_no,
                'mobile' => $student->mobile,
                'email' => $student->email,
                'current_address' => $student->current_address,
                'permanent_address' => $student->permanent_address,
                'photo_url' => $photo ?: $student->photo_url,
                'admission_date' => $student->admission_date?->toDateString(),
                'student_type' => $student->student_type,
                'academic' => $academic ? [
                    'academic_year_id' => $academic->academic_year_id,
                    'academic_year_name' => $academic->academicYear?->year_name,
                    'school_class_id' => $academic->school_class_id,
                    'school_class_name' => $academic->schoolClass?->class_name,
                    'school_section_id' => $academic->school_section_id,
                    'school_section_name' => $academic->schoolSection?->section_name,
                    'roll_number' => $academic->roll_number,
                ] : null,
                'exam_result' => $examResult ? [
                    'id' => $examResult->id,
                    'exam_period' => $examResult->exam_period,
                    'total_gpa' => $examResult->total_gpa,
                    'final_grade' => $examResult->final_grade,
                    'result_status' => $examResult->result_status,
                    'published_at' => $examResult->published_at?->toIso8601String(),
                ] : null,
            ];

            $finalGpa = $options['final_gpa'] ?? $examResult?->total_gpa;
            $finalGrade = $options['final_grade'] ?? $examResult?->final_grade;
            $resultSummary = $options['result_summary'] ?? null;
            if ($resultSummary === null && $examResult) {
                $resultSummary = trim(implode(' | ', array_filter([
                    $examResult->exam_period,
                    $examResult->total_gpa !== null ? 'GPA '.$examResult->total_gpa : null,
                    $examResult->final_grade,
                    $examResult->result_status,
                ])));
            }

            $lastClassId = $academic?->school_class_id;
            $lastClassName = $academic?->schoolClass?->class_name;
            $lastSectionId = $academic?->school_section_id;
            $lastSectionName = $academic?->schoolSection?->section_name;

            $alumni = Alumni::create([
                'tenant_id' => $tenantId,
                'branch_id' => $student->branch_id,
                'student_id' => $student->id,
                'batch_id' => $batch->id,
                'transfer_certificate_id' => $options['transfer_certificate_id'] ?? null,
                'school_student_id' => $student->student_id,
                'alumni_id' => $this->generateAlumniId($tenantId, $graduationYear),
                'full_name_en' => $student->name_en,
                'full_name_bn' => $student->name_bn,
                'date_of_birth' => $student->date_of_birth?->toDateString(),
                'gender' => $student->gender,
                'blood_group' => $student->blood_group,
                'photo_url' => $photo ?: $student->photo_url,
                'admission_year' => $student->admission_date ? (int) $student->admission_date->format('Y') : null,
                'graduation_year' => $graduationYear,
                'last_class_id' => $lastClassId,
                'last_class_name' => $lastClassName,
                'last_section_id' => $lastSectionId,
                'last_section_name' => $lastSectionName,
                'final_gpa' => $finalGpa,
                'final_grade' => $finalGrade,
                'result_summary' => $resultSummary,
                'awards_achievements' => $options['awards_achievements'] ?? null,
                'co_curricular_activities' => $options['co_curricular_activities'] ?? null,
                'school_record' => $schoolRecord,
                'parent_reference' => $parentReference,
                'source' => $source,
                'status' => Alumni::STATUS_ACTIVE,
                'location_privacy' => Alumni::PRIVACY_ALUMNI_ONLY,
                'created_by' => $actor?->id,
                'updated_by' => $actor?->id,
            ]);

            AlumniContact::create([
                'tenant_id' => $tenantId,
                'alumni_id' => $alumni->id,
                'mobile_primary' => $student->mobile,
                'email_personal' => $student->email,
                'created_by' => $actor?->id,
                'updated_by' => $actor?->id,
            ]);

            AlumniProfessionalProfile::create([
                'tenant_id' => $tenantId,
                'alumni_id' => $alumni->id,
                'created_by' => $actor?->id,
                'updated_by' => $actor?->id,
            ]);

            $this->recalcProfileCompletion($alumni);

            $this->recordHistory(
                $alumni,
                'profile',
                [],
                [
                    'source' => $source,
                    'alumni_id' => $alumni->alumni_id,
                    'school_student_id' => $alumni->school_student_id,
                    'graduation_year' => $graduationYear,
                    'batch_id' => $batch->id,
                ],
                $actor,
                'system',
                'Initial data migrated from school student record.',
                true
            );

            return [$alumni->fresh(), true];
        });

        [$alumni, $created] = $result;

        if ($created) {
            $this->alumniLogAudit(
                $tenantId,
                $actor,
                $source === Alumni::SOURCE_GRADUATION ? 'alumni_graduated' : 'alumni_registered',
                'alumni',
                $alumni->id,
                null,
                [
                    'alumni_id' => $alumni->alumni_id,
                    'school_student_id' => $alumni->school_student_id,
                    'source' => $source,
                    'graduation_year' => $alumni->graduation_year,
                ]
            );

            try {
                app(NotificationEngine::class)->trigger($tenantId, 'alumni.registered', [
                    'alumni_name' => $alumni->full_name_en,
                    'alumni_id' => $alumni->alumni_id,
                    'school_student_id' => $alumni->school_student_id,
                    'graduation_year' => (string) $alumni->graduation_year,
                    'source' => $source,
                    'message' => 'New alumni registered: '.$alumni->full_name_en.' ('.$alumni->alumni_id.').',
                ]);
            } catch (\Throwable) {
                // Notification failure must never block registration.
            }

            try {
                app(AlumniPortalAuthService::class)->provisionAccount($alumni);
            } catch (\Throwable) {
                // Portal account provisioning must never block registration.
            }
        }

        return [$alumni->load(['batch', 'contact', 'professionalProfile']), $created];
    }

    public function ensureBatch(string $tenantId, int $graduationYear, ?User $actor = null): AlumniBatch
    {
        $batch = AlumniBatch::where('tenant_id', $tenantId)
            ->where('graduation_year', $graduationYear)
            ->first();

        if ($batch) {
            return $batch;
        }

        return AlumniBatch::create([
            'tenant_id' => $tenantId,
            'graduation_year' => $graduationYear,
            'name' => 'Class of '.$graduationYear,
            'name_format' => AlumniBatch::FORMAT_CLASS_OF,
            'metadata' => ['auto_created' => true],
            'created_by' => $actor?->id,
            'updated_by' => $actor?->id,
        ]);
    }

    public function generateAlumniId(string $tenantId, int $year): string
    {
        $prefix = 'ALU-'.$year.'-';
        $last = Alumni::where('tenant_id', $tenantId)
            ->where('alumni_id', 'like', $prefix.'%')
            ->orderByDesc('alumni_id')
            ->value('alumni_id');

        $next = 1;
        if ($last) {
            $seq = (int) substr($last, strlen($prefix));
            $next = $seq + 1;
        }

        $candidate = $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
        $guard = 0;
        while (Alumni::where('tenant_id', $tenantId)->where('alumni_id', $candidate)->exists() && $guard < 1000) {
            $next++;
            $guard++;
            $candidate = $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}
