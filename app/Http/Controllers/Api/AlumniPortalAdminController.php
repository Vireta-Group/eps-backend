<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniBadgeService;
use App\Services\Alumni\AlumniPortalService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 2: Alumni Portal Administration - portal accounts, activation resend, account deletion request review, news & updates management and badge awards/revocations.', weight: 158)]
class AlumniPortalAdminController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniPortalService $portal,
        protected AlumniBadgeService $badges
    ) {
    }

    public function accountsMeta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->portal->adminDeletionMeta($request->user()->tenant_id));
    }

    public function accounts(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'two_factor', 'pending_deletion', 'search']);

        return $this->attempt(fn () => $this->portal->adminAccounts(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function accountShow(Request $request, string $account): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->portal->adminAccountShow($request->user()->tenant_id, $account));
    }

    public function resendActivation(Request $request, string $account): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->portal->adminResendActivation($request->user()->tenant_id, $account, $request->user()),
            'Activation processed.'
        );
    }

    public function deletionRequests(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'pending_only', 'search']);

        return $this->attempt(fn () => $this->portal->deletionRequests(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function reviewDeletion(Request $request, string $account): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->portal->reviewDeletion(
                $request->user()->tenant_id,
                $account,
                $request->all(),
                $request->user()
            ),
            'Deletion request reviewed.'
        );
    }

    public function newsMeta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->portal->adminNewsMeta($request->user()->tenant_id));
    }

    public function newsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['category', 'is_published', 'is_pinned', 'search']);

        return $this->attempt(fn () => $this->portal->adminNewsIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function newsShow(Request $request, string $news): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->portal->adminNewsShow($request->user()->tenant_id, $news));
    }

    public function newsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->portal->adminNewsStore($request->user()->tenant_id, $request->all(), $request->user()),
            'News/update created successfully.',
            201
        );
    }

    public function newsUpdate(Request $request, string $news): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->portal->adminNewsUpdate($request->user()->tenant_id, $news, $request->all(), $request->user()),
            'News/update updated successfully.'
        );
    }

    public function newsDelete(Request $request, string $news): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->portal->adminNewsDelete($request->user()->tenant_id, $news, $request->user()),
            'News/update deleted successfully.'
        );
    }

    public function badgesMeta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->badges->meta($request->user()->tenant_id) + [
            'definitions' => $this->badges->definitionsPayload(),
        ]);
    }

    public function badgeIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['badge_type', 'status', 'search']);

        return $this->attempt(fn () => $this->badges->adminIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function badgeAward(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->badges->award(
                $request->user()->tenant_id,
                $alumni,
                $request->all(),
                $request->user()
            ),
            'Badge awarded successfully.',
            201
        );
    }

    public function badgeRevoke(Request $request, string $badge): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->badges->revoke(
                $request->user()->tenant_id,
                $badge,
                $request->all(),
                $request->user()
            ),
            'Badge revoked successfully.'
        );
    }
}
