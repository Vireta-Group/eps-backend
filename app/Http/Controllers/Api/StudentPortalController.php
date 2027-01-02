<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithStudentPortal;
use App\Http\Controllers\Controller;
use App\Services\StudentPortal\StudentPortalService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Student Portal', description: 'Module 22 Phase 1: Academic Dashboard, Class Routine, Attendance, Upcoming Exam & Admit Card, and Homework Due with online submission.', weight: 200)]
class StudentPortalController extends Controller
{
    use InteractsWithStudentPortal;

    public function __construct(
        protected StudentPortalService $portal
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        return $this->portalAttempt(fn () => $this->portal->meta($student));
    }

    public function dashboard(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        return $this->portalAttempt(fn () => $this->portal->dashboard($student));
    }

    public function routineToday(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        return $this->portalAttempt(fn () => $this->portal->todayRoutine($student));
    }

    public function routineWeekly(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        $validated = $request->validate([
            'week_start' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        return $this->portalAttempt(fn () => $this->portal->weeklyRoutine(
            $student,
            $validated['week_start'] ?? null
        ));
    }

    public function routineChanges(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        $validated = $request->validate([
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->portalAttempt(fn () => $this->portal->routineChanges(
            $student,
            (int) ($validated['limit'] ?? 50)
        ));
    }

    public function attendance(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        $validated = $request->validate([
            'month' => ['sometimes', 'nullable', 'date_format:Y-m'],
        ]);

        return $this->portalAttempt(fn () => $this->portal->attendanceSummary(
            $student,
            $validated['month'] ?? null
        ));
    }

    public function attendanceCalendar(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        $validated = $request->validate([
            'month' => ['sometimes', 'nullable', 'date_format:Y-m'],
        ]);

        return $this->portalAttempt(fn () => $this->portal->attendanceCalendar(
            $student,
            $validated['month'] ?? null
        ));
    }

    public function attendanceTrend(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        $validated = $request->validate([
            'months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:24'],
        ]);

        return $this->portalAttempt(fn () => $this->portal->attendanceTrend(
            $student,
            (int) ($validated['months'] ?? 6)
        ));
    }

    public function examsUpcoming(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        return $this->portalAttempt(fn () => $this->portal->upcomingExams($student));
    }

    public function examsCalendar(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        $validated = $request->validate([
            'month' => ['sometimes', 'nullable', 'date_format:Y-m'],
        ]);

        return $this->portalAttempt(fn () => $this->portal->examCalendar(
            $student,
            $validated['month'] ?? null
        ));
    }

    public function admitCard(Request $request, string $schedule): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        return $this->portalAttempt(fn () => $this->portal->admitCard($student, $schedule));
    }

    public function homeworkIndex(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        $validated = $request->validate([
            'subject_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', Rule::in([
                'all', 'pending', 'due_today', 'not_started', 'draft_saved',
                'overdue', 'submitted', 'late_submitted', 'graded',
            ])],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'from_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'sort' => ['sometimes', 'nullable', Rule::in(['due_date', 'subject', 'assigned_date'])],
            'direction' => ['sometimes', 'nullable', Rule::in(['asc', 'desc'])],
        ]);

        return $this->portalAttempt(fn () => $this->portal->homeworkIndex(
            $student,
            $validated,
            $this->portalPerPage($request, 25, 100)
        ));
    }

    public function homeworkCalendar(Request $request): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        $validated = $request->validate([
            'month' => ['sometimes', 'nullable', 'date_format:Y-m'],
        ]);

        return $this->portalAttempt(fn () => $this->portal->homeworkCalendar(
            $student,
            $validated['month'] ?? null
        ));
    }

    public function homeworkShow(Request $request, string $homework): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        return $this->portalAttempt(fn () => $this->portal->homeworkShow($student, $homework));
    }

    public function homeworkSaveDraft(Request $request, string $homework): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        $validated = $request->validate([
            'submission_text' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'files' => ['sometimes', 'nullable', 'array', 'max:10'],
            'files.*' => ['string', 'max:500'],
        ]);

        return $this->portalAttempt(fn () => $this->portal->saveHomeworkDraft(
            $student,
            $homework,
            $validated,
            (int) $request->user()->id
        ), 'Homework draft saved successfully.');
    }

    public function homeworkSubmit(Request $request, string $homework): JsonResponse
    {
        $student = $this->resolveStudentOrError($request);
        if ($student instanceof JsonResponse) {
            return $student;
        }

        $validated = $request->validate([
            'submission_text' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'files' => ['sometimes', 'nullable', 'array', 'max:10'],
            'files.*' => ['string', 'max:500'],
        ]);

        return $this->portalAttempt(fn () => $this->portal->submitHomework(
            $student,
            $homework,
            $validated,
            (int) $request->user()->id
        ), 'Homework submitted successfully.');
    }
}
