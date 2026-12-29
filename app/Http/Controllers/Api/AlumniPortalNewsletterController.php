<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniNewsletterService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 4: Alumni Portal Newsletters - archive, newsletter viewing, preferences, open/click tracking, sharing and unsubscribe.', weight: 165)]
class AlumniPortalNewsletterController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniNewsletterService $newsletters
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->newsletters->meta());
    }

    public function archive(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['frequency', 'search']);

        return $this->attempt(fn () => $this->newsletters->publicArchive(
            $account->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function show(Request $request, string $newsletter): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->newsletters->publicShow($account->tenant_id, $newsletter));
    }

    public function trackOpen(Request $request, string $newsletter): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->newsletters->trackOpen($account->tenant_id, $newsletter, $request->all()),
            'Newsletter open tracked.'
        );
    }

    public function trackClick(Request $request, string $newsletter): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->newsletters->trackClick($account->tenant_id, $newsletter, $request->all()),
            'Newsletter click tracked.'
        );
    }

    public function shareLinks(Request $request, string $newsletter): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(function () use ($account, $request, $newsletter) {
            $model = $this->newsletters->findPublicNewsletter($account->tenant_id, $newsletter);

            return $this->newsletters->shareLinks($model, $request->input('message'));
        });
    }

    public function share(Request $request, string $newsletter): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->newsletters->share($account->tenant_id, $newsletter, $request->all(), $account),
            'Newsletter share recorded successfully.'
        );
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->newsletters->unsubscribe($account->tenant_id, $request->all()),
            'Newsletter subscription updated.'
        );
    }

    public function preferences(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->newsletters->preferences($account));
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->newsletters->updatePreferences($account, $request->all()),
            'Newsletter preferences updated successfully.'
        );
    }
}
