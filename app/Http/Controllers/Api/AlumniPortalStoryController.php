<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniStoryService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 4: Alumni Portal Success Stories - browse/filter published stories, submit/edit own story, react, comment, share and send connection requests.', weight: 168)]
class AlumniPortalStoryController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniStoryService $stories
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->stories->meta());
    }

    public function index(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['industry', 'achievement_type', 'batch_year', 'country', 'is_featured', 'search']);

        return $this->attempt(fn () => $this->stories->portalIndex(
            $account,
            $filters,
            $this->perPage($request)
        ));
    }

    public function show(Request $request, string $story): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->stories->portalShow($account, $story));
    }

    public function store(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->stories->submit($account->tenant_id, $request->all(), $account),
            'Success story submitted for review.',
            201
        );
    }

    public function update(Request $request, string $story): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->stories->update($account->tenant_id, $story, $request->all(), $account),
            'Success story updated and submitted for review.'
        );
    }

    public function react(Request $request, string $story): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->stories->react($account->tenant_id, $story, $request->all(), $account),
            'Story reaction updated.'
        );
    }

    public function comments(Request $request, string $story): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->stories->comments(
            $account->tenant_id,
            $story,
            $this->perPage($request),
            $account
        ));
    }

    public function comment(Request $request, string $story): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->stories->comment($account->tenant_id, $story, $request->all(), $account),
            'Comment posted successfully.',
            201
        );
    }

    public function deleteComment(Request $request, string $comment): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->stories->deleteComment($account->tenant_id, $comment, $account),
            'Comment hidden successfully.'
        );
    }

    public function shareLinks(Request $request, string $story): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(function () use ($account, $request, $story) {
            $model = $this->stories->findPublishedStory($account->tenant_id, $story, true);

            return $this->stories->shareLinks($model, $request->input('message'));
        });
    }

    public function share(Request $request, string $story): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->stories->share($account->tenant_id, $story, $request->all(), $account),
            'Story share recorded successfully.'
        );
    }

    public function connect(Request $request, string $story): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->stories->connectRequest($account, $story, $request->all()),
            'Connection request sent.',
            201
        );
    }
}
