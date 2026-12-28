<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Models\Alumni;
use App\Models\AlumniVerificationCampaign;
use App\Models\AlumniVerificationRequest;
use App\Services\Alumni\AlumniContactService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Alumni Management', description: 'Module 19 Phase 1: Alumni Contact Information & Verification - contact update history, email verification link, mobile OTP verification, verified marks, unverified warnings and annual verification campaigns.', weight: 144)]
class AlumniContactController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniContactService $contacts
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->contacts->meta($request->user()->tenant_id));
    }

    public function show(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->contacts->show($request->user()->tenant_id, $alumni));
    }

    public function update(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'mobile_primary' => ['sometimes', 'nullable', 'string', 'max:50'],
            'mobile_secondary' => ['sometimes', 'nullable', 'string', 'max:50'],
            'email_personal' => ['sometimes', 'nullable', 'email', 'max:150'],
            'email_professional' => ['sometimes', 'nullable', 'email', 'max:150'],
            'whatsapp_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'facebook_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'linkedin_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'twitter_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'instagram_handle' => ['sometimes', 'nullable', 'string', 'max:150'],
            'website_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'emergency_contact_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'emergency_contact_relationship' => ['sometimes', 'nullable', 'string', 'max:80'],
            'emergency_contact_mobile' => ['sometimes', 'nullable', 'string', 'max:50'],
            'emergency_contact_email' => ['sometimes', 'nullable', 'email', 'max:150'],
        ]);

        return $this->attempt(fn () => $this->contacts->update(
            $request->user()->tenant_id,
            $alumni,
            $validated,
            $request->user()
        ));
    }

    public function requestVerification(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'channel' => ['required', Rule::in(array_keys(AlumniVerificationRequest::CHANNELS))],
            'purpose' => ['sometimes', Rule::in(array_keys(AlumniVerificationRequest::PURPOSES))],
            'target' => ['sometimes', 'nullable', 'string', 'max:200'],
            'campaign_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        return $this->attempt(fn () => $this->contacts->requestVerification(
            $request->user()->tenant_id,
            $alumni,
            $validated,
            $request->user()
        ), 'Verification request created successfully.');
    }

    public function verifyRequest(Request $request, string $alumni, string $verification): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'token' => ['sometimes', 'nullable', 'string', 'max:128'],
            'otp' => ['sometimes', 'nullable', 'string', 'max:12'],
        ]);

        return $this->attempt(fn () => $this->contacts->verifyRequest(
            $request->user()->tenant_id,
            $verification,
            $validated,
            $request->user(),
            $alumni
        ), 'Contact verified successfully.');
    }

    public function annualCampaignMeta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->contacts->meta($request->user()->tenant_id));
    }

    public function annualCampaignIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->contacts->annualCampaignIndex(
            $request->user()->tenant_id,
            $request->only(['campaign_year', 'status', 'batch_id']),
            $this->perPage($request)
        ));
    }

    public function annualCampaignStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'campaign_year' => ['sometimes', 'nullable', 'integer', 'between:1900,2200'],
            'campaign_type' => ['sometimes', Rule::in(array_keys(AlumniVerificationCampaign::TYPES))],
            'batch_id' => ['sometimes', 'nullable', 'uuid'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        return $this->attempt(fn () => $this->contacts->annualCampaignStore(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Annual verification campaign created.');
    }

    public function annualCampaignShow(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->contacts->annualCampaignShow(
            $request->user()->tenant_id,
            $campaign
        ));
    }

    public function annualCampaignUpdate(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'campaign_year' => ['sometimes', 'integer', 'between:1900,2200'],
            'campaign_type' => ['sometimes', Rule::in(array_keys(AlumniVerificationCampaign::TYPES))],
            'batch_id' => ['sometimes', 'nullable', 'uuid'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        return $this->attempt(fn () => $this->contacts->annualCampaignUpdate(
            $request->user()->tenant_id,
            $campaign,
            $validated,
            $request->user()
        ));
    }

    public function annualCampaignStart(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->contacts->annualCampaignStart(
            $request->user()->tenant_id,
            $campaign,
            $request->user()
        ), 'Annual verification campaign started.');
    }

    public function annualCampaignSend(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'channel' => ['sometimes', Rule::in(['auto', 'email', 'mobile'])],
        ]);

        return $this->attempt(fn () => $this->contacts->annualCampaignSend(
            $request->user()->tenant_id,
            $campaign,
            $validated,
            $request->user()
        ));
    }

    public function annualCampaignComplete(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->contacts->annualCampaignComplete(
            $request->user()->tenant_id,
            $campaign,
            $request->user()
        ), 'Annual verification campaign completed.');
    }

    public function annualCampaignCancel(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->contacts->annualCampaignCancel(
            $request->user()->tenant_id,
            $campaign,
            $request->user()
        ), 'Annual verification campaign cancelled.');
    }
}
