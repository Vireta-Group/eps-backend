<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniPortalService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 2: Alumni Portal Dashboard, News & Updates and Portal Notifications.', weight: 151)]
class AlumniPortalController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniPortalService $portal
    ) {
    }

    public function dashboard(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->portal->dashboard($account));
    }

    public function newsMeta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->portal->newsMeta($account));
    }

    public function newsIndex(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['category', 'search']);

        return $this->attempt(fn () => $this->portal->newsIndex($account, $filters, $this->perPage($request, 15)));
    }

    public function newsShow(Request $request, string $news): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->portal->newsShow($account, $news));
    }

    public function notifications(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['is_read', 'unread_only', 'notification_type', 'event_key']);

        return $this->attempt(fn () => $this->portal->notifications($account, $filters, $this->perPage($request, 20)));
    }

    public function notificationSummary(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->portal->notificationSummary($account));
    }

    public function readNotification(Request $request, string $notification): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->portal->readNotification($account, $notification));
    }

    public function readAllNotifications(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->portal->readAllNotifications($account),
            'All notifications marked as read.'
        );
    }
}
