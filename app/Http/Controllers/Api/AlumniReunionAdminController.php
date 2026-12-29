<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniReunionService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 4: Alumni Reunion Administration - reunion planning/lifecycle, event module linking, registrations, fees, photos, memories, batch coordinators and batch news.', weight: 162)]
class AlumniReunionAdminController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniReunionService $reunions
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reunions->meta());
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'reunion_type', 'batch_id', 'search', 'upcoming', 'past']);

        return $this->attempt(fn () => $this->reunions->index(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->store($request->user()->tenant_id, $request->all(), $request->user()),
            'Reunion created successfully.',
            201
        );
    }

    public function show(Request $request, string $reunion): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reunions->show($request->user()->tenant_id, $reunion));
    }

    public function update(Request $request, string $reunion): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->update($request->user()->tenant_id, $reunion, $request->all(), $request->user()),
            'Reunion updated successfully.'
        );
    }

    public function delete(Request $request, string $reunion): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->delete($request->user()->tenant_id, $reunion, $request->user()),
            'Reunion deleted successfully.'
        );
    }

    public function updateStatus(Request $request, string $reunion): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->updateStatus($request->user()->tenant_id, $reunion, $request->all(), $request->user()),
            'Reunion status updated successfully.'
        );
    }

    public function linkEvent(Request $request, string $reunion): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->linkEvent($request->user()->tenant_id, $reunion, $request->all(), $request->user()),
            'Reunion event linked successfully.',
            201
        );
    }

    public function registrations(Request $request, string $reunion): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'fee_status', 'search']);

        return $this->attempt(fn () => $this->reunions->registrations(
            $request->user()->tenant_id,
            $reunion,
            $filters,
            $this->perPage($request)
        ));
    }

    public function updateFee(Request $request, string $registration): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->updateFee($request->user()->tenant_id, $registration, $request->all(), $request->user()),
            'Reunion registration updated successfully.'
        );
    }

    public function photos(Request $request, string $reunion): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reunions->photos($request->user()->tenant_id, $reunion, false));
    }

    public function approvePhoto(Request $request, string $photo): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->approvePhoto($request->user()->tenant_id, $photo, $request->all(), $request->user()),
            'Reunion photo updated successfully.'
        );
    }

    public function deletePhoto(Request $request, string $photo): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->deletePhoto($request->user()->tenant_id, $photo, $request->user()),
            'Reunion photo deleted successfully.'
        );
    }

    public function memories(Request $request, string $reunion): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reunions->memories($request->user()->tenant_id, $reunion, false));
    }

    public function approveMemory(Request $request, string $memory): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->approveMemory($request->user()->tenant_id, $memory, $request->all(), $request->user()),
            'Reunion memory updated successfully.'
        );
    }

    public function deleteMemory(Request $request, string $memory): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->deleteMemory($request->user()->tenant_id, $memory, $request->user()),
            'Reunion memory deleted successfully.'
        );
    }

    public function coordinators(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->reunions->coordinators(
            $request->user()->tenant_id,
            $request->input('batch_id')
        ));
    }

    public function assignCoordinator(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->assignCoordinator($request->user()->tenant_id, $request->all(), $request->user()),
            'Batch coordinator assigned successfully.',
            201
        );
    }

    public function updateCoordinatorStatus(Request $request, string $coordinator): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->updateCoordinatorStatus($request->user()->tenant_id, $coordinator, $request->all(), $request->user()),
            'Coordinator status updated successfully.'
        );
    }

    public function batchNewsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['batch_id', 'is_published', 'search']);

        return $this->attempt(fn () => $this->reunions->batchNewsIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function createBatchNews(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->reunions->createBatchNews($request->user()->tenant_id, $request->all(), $request->user()),
            'Batch news published successfully.',
            201
        );
    }
}
