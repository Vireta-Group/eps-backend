<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Models\Alumni;
use App\Models\AlumniCampaignRecipient;
use App\Models\AlumniMassUpdateCampaign;
use App\Services\Alumni\AlumniCampaignService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Alumni Management', description: 'Module 19 Phase 1: Alumni Mass Update Request - letter/email campaigns targeted by batch, status, incomplete profile or unverified contact, with recipient tracking and printable letters.', weight: 146)]
class AlumniCampaignController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniCampaignService $campaigns
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->campaigns->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->campaigns->index(
            $request->user()->tenant_id,
            $request->only(['search', 'status', 'channel', 'target_scope', 'batch_id']),
            $this->perPage($request)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:250'],
            'message' => ['required', 'string'],
            'channel' => ['required', Rule::in(array_keys(AlumniMassUpdateCampaign::CHANNELS))],
            'target_scope' => ['required', Rule::in(array_keys(AlumniMassUpdateCampaign::SCOPES))],
            'batch_id' => ['sometimes', 'nullable', 'uuid'],
            'status_filter' => ['sometimes', 'nullable', Rule::in(array_keys(Alumni::STATUSES))],
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->campaigns->store(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Mass update campaign created successfully.');
    }

    public function show(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->campaigns->show($request->user()->tenant_id, $campaign));
    }

    public function update(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:250'],
            'message' => ['sometimes', 'required', 'string'],
            'channel' => ['sometimes', Rule::in(array_keys(AlumniMassUpdateCampaign::CHANNELS))],
            'target_scope' => ['sometimes', Rule::in(array_keys(AlumniMassUpdateCampaign::SCOPES))],
            'batch_id' => ['sometimes', 'nullable', 'uuid'],
            'status_filter' => ['sometimes', 'nullable', Rule::in(array_keys(Alumni::STATUSES))],
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->campaigns->update(
            $request->user()->tenant_id,
            $campaign,
            $validated,
            $request->user()
        ));
    }

    public function send(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->campaigns->send(
            $request->user()->tenant_id,
            $campaign,
            $request->user()
        ), 'Mass update campaign sent.');
    }

    public function cancel(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->campaigns->cancel(
            $request->user()->tenant_id,
            $campaign,
            $request->user()
        ), 'Mass update campaign cancelled.');
    }

    public function recipients(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(array_keys(AlumniCampaignRecipient::STATUSES))],
        ]);

        return $this->attempt(fn () => $this->campaigns->recipients(
            $request->user()->tenant_id,
            $campaign,
            $validated + $request->only(['search']),
            $this->perPage($request)
        ));
    }

    public function letterPrint(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->campaigns->letterPrint(
            $request->user()->tenant_id,
            $campaign
        ));
    }
}
