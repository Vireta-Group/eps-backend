<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateIntegrationSetting;
use App\Models\CertificateIntegrationSubmission;
use App\Services\Certificate\CertificateIntegrationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 4: External System Integration - University admission, Government portal, Professional body verification and HR system certificate submission/validation with API key management and retry support.', weight: 137)]
class CertificateIntegrationController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateIntegrationService $integrations
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->integrations->meta($request->user()->tenant_id));
    }

    public function settingsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->integrations->settingsIndex($request->user()->tenant_id));
    }

    public function settingsShow(Request $request, string $type): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->integrations->settingsShow($request->user()->tenant_id, $type));
    }

    public function settingsUpdate(Request $request, string $type): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only school administrators can update external integration settings.')) {
            return $denied;
        }
        $validated = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'is_enabled' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
            'endpoint_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'callback_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'auth_type' => ['sometimes', Rule::in(array_keys(CertificateIntegrationSetting::AUTH_TYPES))],
            'api_key' => ['sometimes', 'nullable', 'string', 'min:4', 'max:500'],
            'clear_api_key' => ['sometimes', 'boolean'],
            'settings' => ['sometimes', 'nullable', 'array'],
            'simulate_failure' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->integrations->settingsUpdate(
                $request->user()->tenant_id,
                $type,
                $validated,
                $request->user()
            ),
            'External integration settings updated.'
        );
    }

    public function submissionsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'integration_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIntegrationSetting::TYPES))],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIntegrationSubmission::STATUSES))],
            'certificate_issuance_id' => ['sometimes', 'nullable', 'uuid'],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return $this->attempt(fn () => $this->integrations->submissionsIndex(
            $request->user()->tenant_id,
            $validated,
            $perPage
        ));
    }

    public function submit(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'integration_type' => ['required', Rule::in(array_keys(CertificateIntegrationSetting::TYPES))],
            'certificate_issuance_id' => ['required', 'uuid'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->integrations->submit($request->user()->tenant_id, $validated, $request->user()),
            'Certificate submitted to external system.',
            201
        );
    }

    public function submissionShow(Request $request, string $submission): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->integrations->submissionShow(
            $request->user()->tenant_id,
            $submission
        ));
    }

    public function retry(Request $request, string $submission): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->integrations->retry(
                $request->user()->tenant_id,
                $submission,
                $validated,
                $request->user()
            ),
            'Submission retried.'
        );
    }

    public function professionalBodyVerify(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'certificate_number' => ['required', 'string', 'max:120'],
            'body_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'requested_by' => ['sometimes', 'nullable', 'string', 'max:150'],
        ]);

        return $this->attempt(
            fn () => $this->integrations->professionalBodyVerify(
                $request->user()->tenant_id,
                $validated,
                $request->user()
            ),
            'Professional body verification processed.'
        );
    }

    public function validateHrCertificate(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'certificate_number' => ['required', 'string', 'max:120'],
        ]);

        return $this->attempt(
            fn () => $this->integrations->validateHrCertificate(
                $request->user()->tenant_id,
                $validated,
                $request->user()
            ),
            'HR certificate validation completed.'
        );
    }
}
