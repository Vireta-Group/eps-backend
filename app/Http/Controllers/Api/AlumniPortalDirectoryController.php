<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniConnectionService;
use App\Services\Alumni\AlumniDirectoryService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 2: Alumni Network Directory & Connections - privacy-aware searchable directory, advanced filters, connect/accept/ignore/cancel/remove requests and mutual connections.', weight: 154)]
class AlumniPortalDirectoryController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniDirectoryService $directory,
        protected AlumniConnectionService $connections
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->directory->meta($account->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->except(['page', 'per_page']);

        return $this->attempt(fn () => $this->directory->index($account, $filters, $this->perPage($request)));
    }

    public function show(Request $request, string $alumni): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->directory->show($account, $alumni));
    }

    public function connectionStatus(Request $request, string $alumni): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->connections->status($account, $alumni));
    }

    public function connectionMeta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->connections->meta($account));
    }

    public function connections(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->except(['page', 'per_page']);

        return $this->attempt(fn () => $this->connections->index($account, $filters, $this->perPage($request)));
    }

    public function pendingReceived(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->connections->pendingReceived($account, $this->perPage($request)));
    }

    public function pendingSent(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->connections->pendingSent($account, $this->perPage($request)));
    }

    public function connect(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->connections->request($account, $request->all()),
            'Connection request sent successfully.',
            201
        );
    }

    public function accept(Request $request, string $connection): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->connections->accept($account, $connection, $request->all()),
            'Connection request accepted.'
        );
    }

    public function ignore(Request $request, string $connection): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->connections->ignore($account, $connection),
            'Connection request ignored.'
        );
    }

    public function cancel(Request $request, string $connection): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->connections->cancel($account, $connection),
            'Connection request cancelled.'
        );
    }

    public function remove(Request $request, string $connection): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->connections->remove($account, $connection),
            'Connection removed.'
        );
    }

    public function mutual(Request $request, string $alumni): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->connections->mutual($account, $alumni));
    }
}
