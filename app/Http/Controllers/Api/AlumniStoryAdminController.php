<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniStoryService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 4: Alumni Success Story Administration - story submission with alumni permission, review queue, approval/rejection/revision, featuring, deletion and engagement overview.', weight: 164)]
class AlumniStoryAdminController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniStoryService $stories
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->stories->meta());
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only([
            'status', 'is_featured', 'industry', 'achievement_type', 'batch_year',
            'country', 'submitter_type', 'search',
        ]);

        return $this->attempt(fn () => $this->stories->adminIndex(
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
            fn () => $this->stories->submit($request->user()->tenant_id, $request->all(), $request->user()),
            'Success story submitted for review.',
            201
        );
    }

    public function show(Request $request, string $story): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->stories->adminShow($request->user()->tenant_id, $story));
    }

    public function update(Request $request, string $story): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->stories->update($request->user()->tenant_id, $story, $request->all(), $request->user()),
            'Success story updated successfully.'
        );
    }

    public function approve(Request $request, string $story): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->stories->approve($request->user()->tenant_id, $story, $request->all(), $request->user()),
            'Success story published successfully.'
        );
    }

    public function reject(Request $request, string $story): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->stories->reject($request->user()->tenant_id, $story, $request->all(), $request->user()),
            'Success story rejected.'
        );
    }

    public function requestRevision(Request $request, string $story): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->stories->requestRevision($request->user()->tenant_id, $story, $request->all(), $request->user()),
            'Revision requested for success story.'
        );
    }

    public function feature(Request $request, string $story): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->stories->feature($request->user()->tenant_id, $story, $request->all(), $request->user()),
            'Success story feature status updated.'
        );
    }

    public function delete(Request $request, string $story): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->stories->delete($request->user()->tenant_id, $story, $request->user()),
            'Success story deleted successfully.'
        );
    }

    public function engagement(Request $request, string $story): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->stories->storyEngagement(
            $request->user()->tenant_id,
            $story
        ));
    }

    public function deleteComment(Request $request, string $comment): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->stories->deleteComment($request->user()->tenant_id, $comment, $request->user()),
            'Story comment hidden successfully.'
        );
    }
}
