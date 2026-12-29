<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniNewsletterService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 4: Alumni Newsletter Administration - newsletter CRUD, articles, distribution to alumni, recipient tracking, subscriptions, analytics and sharing.', weight: 161)]
class AlumniNewsletterAdminController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniNewsletterService $newsletters
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->newsletters->meta());
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'frequency', 'search']);

        return $this->attempt(fn () => $this->newsletters->index(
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
            fn () => $this->newsletters->store($request->user()->tenant_id, $request->all(), $request->user()),
            'Newsletter created successfully.',
            201
        );
    }

    public function show(Request $request, string $newsletter): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->newsletters->show($request->user()->tenant_id, $newsletter));
    }

    public function update(Request $request, string $newsletter): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->newsletters->update($request->user()->tenant_id, $newsletter, $request->all(), $request->user()),
            'Newsletter updated successfully.'
        );
    }

    public function delete(Request $request, string $newsletter): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->newsletters->delete($request->user()->tenant_id, $newsletter, $request->user()),
            'Newsletter deleted successfully.'
        );
    }

    public function articles(Request $request, string $newsletter): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->newsletters->articles($request->user()->tenant_id, $newsletter));
    }

    public function storeArticle(Request $request, string $newsletter): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->newsletters->storeArticle($request->user()->tenant_id, $newsletter, $request->all(), $request->user()),
            'Newsletter article added successfully.',
            201
        );
    }

    public function updateArticle(Request $request, string $newsletter, string $article): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->newsletters->updateArticle($request->user()->tenant_id, $newsletter, $article, $request->all(), $request->user()),
            'Newsletter article updated successfully.'
        );
    }

    public function deleteArticle(Request $request, string $newsletter, string $article): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->newsletters->deleteArticle($request->user()->tenant_id, $newsletter, $article, $request->user()),
            'Newsletter article deleted successfully.'
        );
    }

    public function send(Request $request, string $newsletter): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->newsletters->send($request->user()->tenant_id, $newsletter, $request->user()),
            'Newsletter distribution processed.'
        );
    }

    public function recipients(Request $request, string $newsletter): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'search']);

        return $this->attempt(fn () => $this->newsletters->recipients(
            $request->user()->tenant_id,
            $newsletter,
            $filters,
            $this->perPage($request)
        ));
    }

    public function analyticsOverview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->newsletters->analyticsOverview($request->user()->tenant_id));
    }

    public function newsletterAnalytics(Request $request, string $newsletter): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->newsletters->newsletterAnalytics(
            $request->user()->tenant_id,
            $newsletter
        ));
    }

    public function shareLinks(Request $request, string $newsletter): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(function () use ($request, $newsletter) {
            $model = $this->newsletters->findNewsletter($request->user()->tenant_id, $newsletter);

            return $this->newsletters->shareLinks($model, $request->input('message'));
        });
    }

    public function share(Request $request, string $newsletter): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->newsletters->share($request->user()->tenant_id, $newsletter, $request->all(), $request->user()),
            'Newsletter share recorded successfully.'
        );
    }

    public function subscriptions(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['is_subscribed', 'search']);

        return $this->attempt(fn () => $this->newsletters->subscriptions(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }
}
