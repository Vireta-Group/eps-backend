<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Models\Alumni;
use App\Models\AlumniBatch;
use App\Models\Student;
use App\Services\Alumni\AlumniProfileService;
use App\Services\Alumni\AlumniRegistrationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

#[Group('Alumni Management', description: 'Module 19 Phase 1: Alumni Database - auto registration from graduation / TC, eligible students and manual synchronization.', weight: 141)]
class AlumniRegistrationController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniRegistrationService $registration,
        protected AlumniProfileService $profiles
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $tenantId = $request->user()->tenant_id;
        $graduatedIds = Alumni::where('tenant_id', $tenantId)
            ->whereNotNull('student_id')
            ->pluck('student_id')
            ->all();

        return $this->success([
            'feature' => 'Alumni Auto Registration',
            'sources' => collect(Alumni::SOURCES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'statuses' => collect(Alumni::STATUSES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'registration_rules' => [
                'auto_registration' => 'Student graduation or outgoing Transfer Certificate issue adds the student to the alumni database automatically.',
                'alumni_id_format' => 'ALU-{graduation_year}-{sequence}',
                'lifetime_unique' => true,
                'school_student_id_preserved' => true,
            ],
            'stats' => [
                'active_students' => Student::where('tenant_id', $tenantId)->where('is_active', true)->count(),
                'eligible_students' => Student::where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->when($graduatedIds !== [], fn ($q) => $q->whereNotIn('id', $graduatedIds))
                    ->count(),
                'graduated_alumni' => Alumni::where('tenant_id', $tenantId)->where('source', Alumni::SOURCE_GRADUATION)->count(),
                'tc_alumni' => Alumni::where('tenant_id', $tenantId)->where('source', Alumni::SOURCE_TC)->count(),
                'manual_alumni' => Alumni::where('tenant_id', $tenantId)->where('source', Alumni::SOURCE_MANUAL)->count(),
                'total_alumni' => Alumni::where('tenant_id', $tenantId)->count(),
                'total_batches' => AlumniBatch::where('tenant_id', $tenantId)->count(),
            ],
        ]);
    }

    public function eligibleStudents(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $tenantId = $request->user()->tenant_id;
        $graduatedIds = Alumni::where('tenant_id', $tenantId)
            ->whereNotNull('student_id')
            ->pluck('student_id')
            ->all();

        $query = Student::query()
            ->where('students.tenant_id', $tenantId)
            ->where('students.is_active', true)
            ->when($graduatedIds !== [], fn ($q) => $q->whereNotIn('students.id', $graduatedIds))
            ->with(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('students.name_en', 'ilike', "%{$search}%")
                    ->orWhere('students.name_bn', 'ilike', "%{$search}%")
                    ->orWhere('students.student_id', 'ilike', "%{$search}%");
            });
        }

        $paginator = $query->orderBy('students.name_en')
            ->paginate($this->perPage($request))
            ->through(function (Student $student) {
                $academic = $student->currentAcademic;

                return [
                    'id' => $student->id,
                    'student_id' => $student->student_id,
                    'name_en' => $student->name_en,
                    'name_bn' => $student->name_bn,
                    'date_of_birth' => $student->date_of_birth?->toDateString(),
                    'gender' => $student->gender,
                    'blood_group' => $student->blood_group,
                    'photo_url' => $student->photo_url,
                    'admission_date' => $student->admission_date?->toDateString(),
                    'admission_year' => $student->admission_date?->format('Y'),
                    'last_class_id' => $academic?->school_class_id,
                    'last_class_name' => $academic?->schoolClass?->class_name,
                    'last_section_id' => $academic?->school_section_id,
                    'last_section_name' => $academic?->schoolSection?->section_name,
                ];
            });

        return $this->success($paginator);
    }

    public function graduate(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'student_id' => ['required', 'string'],
            'graduation_year' => ['sometimes', 'nullable', 'integer', 'between:1900,2200'],
            'final_gpa' => ['sometimes', 'nullable', 'numeric'],
            'final_grade' => ['sometimes', 'nullable', 'string', 'max:30'],
            'result_summary' => ['sometimes', 'nullable', 'string'],
            'awards_achievements' => ['sometimes', 'nullable', 'string'],
            'co_curricular_activities' => ['sometimes', 'nullable', 'string'],
        ]);

        $tenantId = $request->user()->tenant_id;
        $student = $this->resolveStudent($tenantId, (string) $validated['student_id']);
        if (! $student) {
            abort(404);
        }

        return $this->attempt(function () use ($tenantId, $student, $validated, $request) {
            $result = $this->registration->graduateStudent($tenantId, $student, $validated, $request->user());

            return [
                'created' => $result['created'],
                'graduated_student_id' => $student->student_id,
                'student_marked_inactive' => ! $student->fresh()->is_active,
                'alumni' => $this->profiles->show($tenantId, $result['alumni']->id),
            ];
        }, 'Student graduated and registered in the alumni database.');
    }

    public function registerFromStudent(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'graduation_year' => ['sometimes', 'nullable', 'integer', 'between:1900,2200'],
            'final_gpa' => ['sometimes', 'nullable', 'numeric'],
            'final_grade' => ['sometimes', 'nullable', 'string', 'max:30'],
            'result_summary' => ['sometimes', 'nullable', 'string'],
            'awards_achievements' => ['sometimes', 'nullable', 'string'],
            'co_curricular_activities' => ['sometimes', 'nullable', 'string'],
        ]);

        $tenantId = $request->user()->tenant_id;
        $record = $this->resolveStudent($tenantId, $student);
        if (! $record) {
            abort(404);
        }

        return $this->attempt(function () use ($tenantId, $record, $validated, $request) {
            $options = [
                'source' => Alumni::SOURCE_MANUAL,
                'graduation_year' => $validated['graduation_year'] ?? now()->year,
                'final_gpa' => $validated['final_gpa'] ?? null,
                'final_grade' => $validated['final_grade'] ?? null,
                'result_summary' => $validated['result_summary'] ?? null,
                'awards_achievements' => $validated['awards_achievements'] ?? null,
                'co_curricular_activities' => $validated['co_curricular_activities'] ?? null,
            ];
            [$alumni, $created] = $this->registration->registerStudent($record, $options, $request->user());

            return [
                'created' => $created,
                'alumni' => $this->profiles->show($tenantId, $alumni->id),
            ];
        }, 'Student registered in the alumni database.');
    }

    protected function resolveStudent(string $tenantId, string $identifier): ?Student
    {
        $query = Student::where('tenant_id', $tenantId);

        if (Str::isUuid($identifier)) {
            $student = (clone $query)->where('id', $identifier)->first();
            if ($student) {
                return $student;
            }
        }

        return $query->where('student_id', $identifier)->first();
    }
}
