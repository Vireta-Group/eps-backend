<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniPortalAuthService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 2: Alumni Portal Authentication (no login required) - activation, email/password login, mobile OTP login, optional social login, forgot password recovery, two-factor verification and account reactivation.', weight: 150)]
class PublicAlumniAuthController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniPortalAuthService $auth
    ) {
    }

    public function meta(): JsonResponse
    {
        return $this->success($this->auth->authMeta());
    }

    public function activationStatus(Request $request): JsonResponse
    {
        return $this->attempt(fn () => $this->auth->activationStatus(
            $request->only(['email', 'mobile', 'tenant', 'tenant_id'])
        ));
    }

    public function activate(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->activate($request->all()),
            'Alumni account activated successfully.'
        );
    }

    public function resendActivation(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->resendActivationByIdentifier($request->all()),
            'Activation details sent.'
        );
    }

    public function login(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->login($request->all(), $request),
            'Login successful.'
        );
    }

    public function requestLoginOtp(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->requestLoginOtp($request->all()),
            'Login OTP sent.'
        );
    }

    public function verifyLoginOtp(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->verifyLoginOtp($request->all(), $request),
            'Login successful.'
        );
    }

    public function verifyTwoFactor(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->verifyTwoFactor($request->all(), $request),
            'Login successful.'
        );
    }

    public function googleLogin(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->socialLogin($request->all(), 'google', $request),
            'Login successful.'
        );
    }

    public function facebookLogin(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->socialLogin($request->all(), 'facebook', $request),
            'Login successful.'
        );
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->forgotPassword($request->all()),
            'Password reset request processed.'
        );
    }

    public function resetPasswordStatus(Request $request): JsonResponse
    {
        return $this->attempt(fn () => $this->auth->passwordResetStatus(
            $request->only(['email', 'mobile', 'tenant', 'tenant_id'])
        ));
    }

    public function resetPassword(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->resetPassword($request->all()),
            'Password reset successfully.'
        );
    }

    public function reactivate(Request $request): JsonResponse
    {
        return $this->attempt(
            fn () => $this->auth->reactivate($request->all(), $request),
            'Account reactivated successfully.'
        );
    }
}
