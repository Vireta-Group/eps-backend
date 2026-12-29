<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniMentorshipService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 4: Alumni Mentorship Administration - program setup, mentor review/approval with badges, mentee applications and matching suggestions, mentorship approval/decline, session logging, completion, ratings, dashboard and analytics.', weight: 163)]
class AlumniMentorshipAdminController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniMentorshipService $mentorships
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->mentorships->meta());
    }

    public function dashboard(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->mentorships->dashboard($request->user()->tenant_id));
    }

    public function analytics(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->mentorships->analytics($request->user()->tenant_id));
    }

    // ===== Programs =====

    public function programsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'program_type', 'search']);

        return $this->attempt(fn () => $this->mentorships->programs(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function programsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->mentorships->storeProgram($request->user()->tenant_id, $request->all(), $request->user()),
            'Mentorship program created successfully.',
            201
        );
    }

    public function programsShow(Request $request, string $program): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->mentorships->showProgram($request->user()->tenant_id, $program));
    }

    public function programsUpdate(Request $request, string $program): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->mentorships->updateProgram($request->user()->tenant_id, $program, $request->all(), $request->user()),
            'Mentorship program updated successfully.'
        );
    }

    public function programsDelete(Request $request, string $program): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->mentorships->deleteProgram($request->user()->tenant_id, $program, $request->user()),
            'Mentorship program deleted successfully.'
        );
    }

    // ===== Mentors =====

    public function mentorsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['program_id', 'status', 'industry', 'preferred_mentee', 'is_public', 'search']);

        return $this->attempt(fn () => $this->mentorships->mentorsIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function mentorShow(Request $request, string $mentor): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->mentorships->mentorShow($request->user()->tenant_id, $mentor));
    }

    public function approveMentor(Request $request, string $mentor): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->mentorships->approveMentor($request->user()->tenant_id, $mentor, $request->all(), $request->user()),
            'Mentor approved successfully.'
        );
    }

    public function rejectMentor(Request $request, string $mentor): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->mentorships->rejectMentor($request->user()->tenant_id, $mentor, $request->all(), $request->user()),
            'Mentor application rejected.'
        );
    }

    // ===== Mentee Applications =====

    public function applicationsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'program_id', 'applicant_type', 'preferred_mentor_industry', 'search']);

        return $this->attempt(fn () => $this->mentorships->applicationsAdminIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function applicationShow(Request $request, string $application): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->mentorships->applicationShow(
            $request->user()->tenant_id,
            $application
        ));
    }

    public function suggestions(Request $request, string $application): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $limit = max(1, min(20, (int) $request->input('limit', 5)));

        return $this->attempt(fn () => $this->mentorships->suggestions(
            $request->user()->tenant_id,
            $application,
            $limit
        ));
    }

    // ===== Mentorships & Sessions =====

    public function mentorshipsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'program_id', 'mentor_id', 'search']);

        return $this->attempt(fn () => $this->mentorships->mentorshipsAdminIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function mentorshipShow(Request $request, string $mentorship): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->mentorships->mentorshipShow(
            $request->user()->tenant_id,
            $mentorship
        ));
    }

    public function approveMentorship(Request $request, string $mentorship): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->mentorships->approveMentorship($request->user()->tenant_id, $mentorship, $request->all(), $request->user()),
            'Mentorship approved and started.'
        );
    }

    public function declineMentorship(Request $request, string $mentorship): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->mentorships->declineMentorship($request->user()->tenant_id, $mentorship, $request->all(), $request->user()),
            'Mentorship declined.'
        );
    }

    public function logSession(Request $request, string $mentorship): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->mentorships->logSession($request->user()->tenant_id, $mentorship, $request->all(), $request->user()),
            'Mentorship session logged successfully.',
            201
        );
    }

    public function completeSession(Request $request, string $mentorship, string $session): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->mentorships->completeSession($request->user()->tenant_id, $mentorship, $session, $request->all(), $request->user()),
            'Mentorship session marked complete.'
        );
    }

    public function completeMentorship(Request $request, string $mentorship): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->mentorships->completeMentorship($request->user()->tenant_id, $mentorship, $request->all(), $request->user()),
            'Mentorship marked complete.'
        );
    }
}
