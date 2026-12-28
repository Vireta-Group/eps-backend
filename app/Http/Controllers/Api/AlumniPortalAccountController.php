<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniPortalAuthService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 2: Alumni Portal Account & Security - account overview, password change, two-factor authentication, login history, suspicious login alerts, deactivate, GDPR data export and account delete request.', weight: 152)]
class AlumniPortalAccountController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniPortalAuthService $auth
    ) {
    }

    public function account(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => [
            'account' => $this->auth->accountPayload($account),
            'security' => $this->auth->securityOverview($account),
        ]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->auth->changePassword($account, $request->all()),
            'Password changed successfully.'
        );
    }

    public function enableTwoFactor(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->auth->enableTwoFactor($account, $request->all()),
            'Two-factor authentication enabled.'
        );
    }

    public function disableTwoFactor(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->auth->disableTwoFactor($account, $request->all()),
            'Two-factor authentication disabled.'
        );
    }

    public function loginHistory(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->auth->loginHistory($account, $this->perPage($request, 25, 100)));
    }

    public function securityOverview(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->auth->securityOverview($account));
    }

    public function deactivate(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->auth->deactivate($account, $request->all()),
            'Account deactivated.'
        );
    }

    public function requestDeletion(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->auth->requestDeletion($account, $request->all()),
            'Account deletion request submitted.'
        );
    }

    public function dataExport(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->auth->dataExport($account));
    }

    public function logout(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->auth->logout($account, $request),
            'Logged out successfully.'
        );
    }
}
