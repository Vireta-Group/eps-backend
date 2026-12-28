<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniEventService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 2: Alumni Event Invitation Administration - create/update school events for alumni, target all/batch/location/industry, send email + app invitations, RSVP reminders, invitee tracking and complete/cancel.', weight: 159)]
class AlumniPortalEventAdminController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniEventService $events
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->events->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'event_type', 'target_type', 'search', 'upcoming', 'past']);

        return $this->attempt(fn () => $this->events->index(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function show(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->events->show($request->user()->tenant_id, $event));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->events->store($request->user()->tenant_id, $request->all(), $request->user()),
            'Event created successfully.',
            201
        );
    }

    public function update(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->events->update($request->user()->tenant_id, $event, $request->all(), $request->user()),
            'Event updated successfully.'
        );
    }

    public function sendInvitations(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->events->sendInvitations($request->user()->tenant_id, $event, $request->all(), $request->user()),
            'Event invitations processed.'
        );
    }

    public function sendReminders(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->events->sendReminders($request->user()->tenant_id, $event, $request->all(), $request->user()),
            'RSVP reminders processed.'
        );
    }

    public function complete(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->events->complete($request->user()->tenant_id, $event, $request->all(), $request->user()),
            'Event marked as completed.'
        );
    }

    public function cancel(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->events->cancel($request->user()->tenant_id, $event, $request->all(), $request->user()),
            'Event cancelled.'
        );
    }

    public function invitees(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['rsvp_status', 'invitation_status', 'search']);

        return $this->attempt(fn () => $this->events->invitees(
            $request->user()->tenant_id,
            $event,
            $filters,
            $this->perPage($request)
        ));
    }
}
