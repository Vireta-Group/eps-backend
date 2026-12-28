<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniPortalProfileService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 2: Alumni Portal Profile - personal info, photo crop, name update reason, DOB verification, contact, professional, skills, career, education, location, bio/interests and field-level privacy settings.', weight: 153)]
class AlumniPortalProfileController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniPortalProfileService $profiles
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->profiles->meta($account));
    }

    public function profile(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->profiles->profile($account));
    }

    public function updatePersonal(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->updatePersonal($account, $request->all()),
            'Personal information updated successfully.'
        );
    }

    public function updatePhoto(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->updatePhoto($account, $request->all()),
            'Profile photo updated successfully.'
        );
    }

    public function updateBio(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->updateBio($account, $request->all()),
            'Bio and interests updated successfully.'
        );
    }

    public function requestDobVerification(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->requestDobVerification($account, $request->all()),
            'Date of birth verification code sent.'
        );
    }

    public function verifyDob(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->verifyDob($account, $request->all()),
            'Date of birth verified successfully.'
        );
    }

    public function updateContact(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->updateContact($account, $request->all()),
            'Contact information updated successfully.'
        );
    }

    public function updateProfessional(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->updateProfessional($account, $request->all()),
            'Professional information updated successfully.'
        );
    }

    public function updateSkills(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->updateSkills($account, $request->all()),
            'Skills updated successfully.'
        );
    }

    public function careerIndex(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->profiles->careerIndex($account));
    }

    public function careerStore(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->careerStore($account, $request->all()),
            'Career history added successfully.',
            201
        );
    }

    public function careerUpdate(Request $request, string $career): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->careerUpdate($account, $career, $request->all()),
            'Career history updated successfully.'
        );
    }

    public function careerDelete(Request $request, string $career): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->careerDelete($account, $career),
            'Career history deleted successfully.'
        );
    }

    public function educationIndex(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->profiles->educationIndex($account));
    }

    public function educationStore(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->educationStore($account, $request->all()),
            'Education history added successfully.',
            201
        );
    }

    public function educationUpdate(Request $request, string $education): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->educationUpdate($account, $education, $request->all()),
            'Education history updated successfully.'
        );
    }

    public function educationDelete(Request $request, string $education): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->educationDelete($account, $education),
            'Education history deleted successfully.'
        );
    }

    public function updateLocation(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->updateLocation($account, $request->all()),
            'Location updated successfully.'
        );
    }

    public function privacySettings(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->profiles->privacySettings($account));
    }

    public function updatePrivacy(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->profiles->updatePrivacy($account, $request->all()),
            'Privacy settings updated successfully.'
        );
    }
}
