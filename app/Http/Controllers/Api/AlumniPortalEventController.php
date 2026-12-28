<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniEventService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 2: Alumni Portal Events - invited event list, event details with RSVP stats and RSVP submission (Yes / Maybe / No) with deadline and RSVP change support.', weight: 156)]
class AlumniPortalEventController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniEventService $events
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['status', 'event_type', 'rsvp_status', 'upcoming', 'past', 'search']);

        return $this->attempt(fn () => $this->events->portalIndex($account, $filters, $this->perPage($request)));
    }

    public function show(Request $request, string $event): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->events->portalShow($account, $event));
    }

    public function rsvp(Request $request, string $event): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->events->rsvp($account, $event, $request->all()),
            'RSVP recorded.'
        );
    }
}
