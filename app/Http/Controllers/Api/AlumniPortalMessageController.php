<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniMessagingService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 2: Alumni Messaging - direct messages between connected alumni, message requests for non-connected alumni, file attachment metadata, batch group chat threads, read tracking and unread counts.', weight: 155)]
class AlumniPortalMessageController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniMessagingService $messages
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->messages->meta($account));
    }

    public function index(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['thread_type', 'request_status', 'search', 'include_declined']);

        return $this->attempt(fn () => $this->messages->threads($account, $filters, $this->perPage($request)));
    }

    public function show(Request $request, string $thread): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->messages->show($account, $thread, $this->perPage($request, 50)));
    }

    public function startDirect(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->messages->startDirect($account, $request->all()),
            'Message thread ready.',
            201
        );
    }

    public function startBatch(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->messages->startBatch($account, $request->all()),
            'Batch group chat ready.',
            201
        );
    }

    public function sendMessage(Request $request, string $thread): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->messages->sendMessage($account, $thread, $request->all()),
            'Message sent.',
            201
        );
    }

    public function markRead(Request $request, string $thread): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->messages->markRead($account, $thread),
            'Thread marked as read.'
        );
    }

    public function acceptRequest(Request $request, string $thread): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->messages->acceptRequest($account, $thread),
            'Message request accepted.'
        );
    }

    public function declineRequest(Request $request, string $thread): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->messages->declineRequest($account, $thread),
            'Message request declined.'
        );
    }

    public function unread(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->messages->unreadSummary($account));
    }
}
