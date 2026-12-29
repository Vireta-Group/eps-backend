<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniMentorshipService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 4: Alumni Portal Mentorship - programs, mentor registration/profile, public mentor directory, mentee applications with suggested mentors, mentor selection, mentorship approval/decline, session logging/feedback and ratings.', weight: 167)]
class AlumniPortalMentorshipController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniMentorshipService $mentorships
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->mentorships->meta());
    }

    // ===== Programs =====

    public function programs(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['program_type', 'search']);

        return $this->attempt(fn () => $this->mentorships->publicPrograms(
            $account->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function programShow(Request $request, string $program): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->mentorships->showProgram($account->tenant_id, $program));
    }

    // ===== Mentor Registration =====

    public function mentorProfile(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->mentorships->mentorProfile($account));
    }

    public function mentorApply(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->mentorships->mentorApply($account, $request->all()),
            'Mentor application submitted successfully.',
            201
        );
    }

    public function mentors(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['program_id', 'industry', 'preferred_mentee', 'communication_preference', 'search']);

        return $this->attempt(fn () => $this->mentorships->publicMentors(
            $account->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function mentorShow(Request $request, string $mentor): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->mentorships->publicMentorShow($account->tenant_id, $mentor));
    }

    // ===== Mentee Applications =====

    public function applications(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['status']);

        return $this->attempt(fn () => $this->mentorships->applicationsIndex(
            $account,
            $filters,
            $this->perPage($request)
        ));
    }

    public function submitApplication(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->mentorships->submitApplication($account, $request->all()),
            'Mentorship application submitted successfully.',
            201
        );
    }

    public function applicationShow(Request $request, string $application): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->mentorships->applicationShow(
            $account->tenant_id,
            $application,
            $account
        ));
    }

    public function suggestions(Request $request, string $application): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $limit = max(1, min(20, (int) $request->input('limit', 5)));

        return $this->attempt(fn () => $this->mentorships->suggestions(
            $account->tenant_id,
            $application,
            $limit
        ));
    }

    public function selectMentor(Request $request, string $application): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->mentorships->selectMentor($account, $application, $request->all()),
            'Mentor selected and request sent.',
            201
        );
    }

    // ===== Mentorships & Sessions =====

    public function mentorships(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['status', 'program_id']);

        return $this->attempt(fn () => $this->mentorships->mentorshipsIndex(
            $account,
            $filters,
            $this->perPage($request)
        ));
    }

    public function mentorshipShow(Request $request, string $mentorship): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->mentorships->mentorshipShow(
            $account->tenant_id,
            $mentorship,
            $account
        ));
    }

    public function approveMentorship(Request $request, string $mentorship): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->mentorships->approveMentorship($account->tenant_id, $mentorship, $request->all(), $account),
            'Mentorship approved and started.'
        );
    }

    public function declineMentorship(Request $request, string $mentorship): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->mentorships->declineMentorship($account->tenant_id, $mentorship, $request->all(), $account),
            'Mentorship declined.'
        );
    }

    public function logSession(Request $request, string $mentorship): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->mentorships->logSession($account->tenant_id, $mentorship, $request->all(), $account),
            'Mentorship session logged successfully.',
            201
        );
    }

    public function completeSession(Request $request, string $mentorship, string $session): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->mentorships->completeSession($account->tenant_id, $mentorship, $session, $request->all(), $account),
            'Mentorship session marked complete.'
        );
    }

    public function completeMentorship(Request $request, string $mentorship): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->mentorships->completeMentorship($account->tenant_id, $mentorship, $request->all(), $account),
            'Mentorship marked complete.'
        );
    }

    public function sessionFeedback(Request $request, string $session): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->mentorships->sessionFeedback($account, $session, $request->all()),
            'Session feedback submitted successfully.'
        );
    }

    public function rateMentorship(Request $request, string $mentorship): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->mentorships->rateMentorship($account, $mentorship, $request->all()),
            'Mentorship rated successfully.'
        );
    }
}
