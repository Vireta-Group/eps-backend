<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniBadgeService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 2: Alumni Portal Badges - badge dashboard, earned/available badges (Profile Complete, Verified Contact, Early Adopter, Active Member, Donor, Mentor, Event Attendee, Custom) and LinkedIn sharing.', weight: 157)]
class AlumniPortalBadgeController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniBadgeService $badges
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->badges->meta($account->tenant_id) + [
            'definitions' => $this->badges->definitionsPayload(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->badges->index($account));
    }

    public function share(Request $request, string $badge): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->badges->share($account, $badge),
            'Badge share link generated.'
        );
    }
}
