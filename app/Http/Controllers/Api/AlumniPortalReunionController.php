<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniReunionService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 4: Alumni Portal Reunions - reunion listing/details, registration with guests/meal/T-shirt/accommodation, fee view/cancellation, photo uploads, memories and batch coordinator dashboard with member list, contact info and communication tools.', weight: 166)]
class AlumniPortalReunionController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniReunionService $reunions
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->reunions->meta());
    }

    // ===== Reunions =====

    public function index(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['reunion_type', 'batch_id', 'search', 'upcoming', 'past']);

        return $this->attempt(fn () => $this->reunions->publicIndex(
            $account->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function show(Request $request, string $reunion): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->reunions->publicShow($account->tenant_id, $reunion));
    }

    public function register(Request $request, string $reunion): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->reunions->register($account->tenant_id, $account, $reunion, $request->all()),
            'Reunion registration submitted successfully.',
            201
        );
    }

    public function myRegistration(Request $request, string $reunion): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->reunions->myRegistration($account, $reunion));
    }

    public function cancelRegistration(Request $request, string $registration): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->reunions->cancelRegistration($account, $registration),
            'Reunion registration cancelled.'
        );
    }

    public function photos(Request $request, string $reunion): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->reunions->photos($account->tenant_id, $reunion, true));
    }

    public function uploadPhoto(Request $request, string $reunion): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->reunions->uploadPhoto($account->tenant_id, $account, $reunion, $request->all()),
            'Reunion photo uploaded and awaiting approval.',
            201
        );
    }

    public function memories(Request $request, string $reunion): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->reunions->memories($account->tenant_id, $reunion, true));
    }

    public function addMemory(Request $request, string $reunion): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->reunions->addMemory($account->tenant_id, $account, $reunion, $request->all()),
            'Reunion memory added and awaiting approval.',
            201
        );
    }

    // ===== Batch Reunion Coordinator Dashboard =====

    public function coordinatorBatches(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->reunions->coordinatorBatches($account));
    }

    public function coordinatorDashboard(Request $request, string $batch): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['search', 'status', 'location', 'industry']);

        return $this->attempt(fn () => $this->reunions->coordinatorDashboard(
            $account,
            $batch,
            $filters,
            $this->perPage($request)
        ));
    }

    public function coordinatorMembers(Request $request, string $batch): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['search', 'status', 'location', 'industry']);

        return $this->attempt(fn () => $this->reunions->coordinatorMembers(
            $account,
            $batch,
            $filters,
            $this->perPage($request)
        ));
    }

    public function coordinatorCommunications(Request $request, string $batch): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->reunions->coordinatorCommunications(
            $account,
            $batch,
            $this->perPage($request)
        ));
    }

    public function coordinatorSendCommunication(Request $request, string $batch): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->reunions->coordinatorSendCommunication($account, $batch, $request->all()),
            'Batch communication sent successfully.',
            201
        );
    }

    public function coordinatorBatchNews(Request $request, string $batch): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->reunions->coordinatorBatchNews(
            $account,
            $batch,
            $this->perPage($request)
        ));
    }

    public function coordinatorCreateBatchNews(Request $request, string $batch): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->reunions->coordinatorCreateBatchNews($account, $batch, $request->all()),
            'Batch news shared successfully.',
            201
        );
    }

    public function coordinatorReunions(Request $request, string $batch): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->reunions->coordinatorReunions($account, $batch));
    }

    public function coordinatorOrganizeReunion(Request $request, string $batch): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->reunions->coordinatorOrganizeReunion($account, $batch, $request->all()),
            'Batch reunion created successfully.',
            201
        );
    }
}
