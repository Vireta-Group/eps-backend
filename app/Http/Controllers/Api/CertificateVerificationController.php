<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateFakeAttempt;
use App\Models\CertificateHolderAlert;
use App\Models\CertificateSuspiciousReport;
use App\Models\CertificateVerificationLog;
use App\Models\CertificateVerificationSetting;
use App\Services\Certificate\CertificateVerificationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 3: Digital Verification - verification settings, immutable hash-chained verification logs, fake attempt monitoring, suspicious report investigation, verification analytics, third-party API usage and certificate holder dashboard/alerts.', weight: 127)]
class CertificateVerificationController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateVerificationService $verifications
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->verifications->meta($request->user()->tenant_id));
    }

    public function settingsShow(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->verifications->settingsShow($request->user()->tenant_id));
    }

    public function settingsUpdate(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'You are not allowed to update verification settings.')) {
            return $denied;
        }
        $validated = $request->validate([
            'portal_enabled' => ['sometimes', 'boolean'],
            'public_verification_enabled' => ['sometimes', 'boolean'],
            'require_name_match' => ['sometimes', 'boolean'],
            'allow_offline_verification' => ['sometimes', 'boolean'],
            'offline_cache_hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'api_enabled' => ['sometimes', 'boolean'],
            'api_rate_limit_per_min' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'fake_attempt_threshold' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'fake_attempt_window_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'notify_admin_fake_attempts' => ['sometimes', 'boolean'],
            'notify_holder_new_location' => ['sometimes', 'boolean'],
            'notify_holder_on_revocation' => ['sometimes', 'boolean'],
            'qr_error_correction' => ['sometimes', Rule::in(array_keys(CertificateVerificationSetting::ERROR_CORRECTION_LEVELS))],
            'qr_size' => ['sometimes', 'integer', 'min:64', 'max:2048'],
            'qr_foreground_color' => ['sometimes', 'string', 'max:20', 'regex:/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,20})$/'],
            'qr_background_color' => ['sometimes', 'string', 'max:20', 'regex:/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,20})$/'],
            'qr_quiet_zone' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'qr_border_width' => ['sometimes', 'integer', 'min:0', 'max:10'],
            'qr_logo_enabled' => ['sometimes', 'boolean'],
            'qr_logo_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'verification_page_title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'verification_page_message' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'revocation_policy' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(
            fn () => $this->verifications->settingsUpdate($request->user()->tenant_id, $validated, $request->user()),
            'Verification settings updated.'
        );
    }

    protected function logFilters(Request $request): array
    {
        return $request->validate([
            'result' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateVerificationLog::RESULTS))],
            'method' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateVerificationLog::METHODS))],
            'source' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateVerificationLog::SOURCES))],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'country' => ['sometimes', 'nullable', 'string', 'max:100'],
            'suspicious' => ['sometimes', 'nullable', 'boolean'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
    }

    public function logsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $this->logFilters($request);

        return $this->attempt(fn () => $this->verifications->logsIndex(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function logShow(Request $request, string $log): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->verifications->logShow($request->user()->tenant_id, $log));
    }

    public function logVerify(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->verifications->logVerify($request->user()->tenant_id));
    }

    public function fakeAttempts(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'attempt_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateFakeAttempt::TYPES))],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'ip_address' => ['sometimes', 'nullable', 'string', 'max:45'],
            'repeated' => ['sometimes', 'nullable', 'boolean'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->attempt(fn () => $this->verifications->fakeAttempts(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function suspiciousReports(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateSuspiciousReport::STATUSES))],
            'reason' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateSuspiciousReport::REASONS))],
            'outcome' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateSuspiciousReport::OUTCOMES))],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->attempt(fn () => $this->verifications->suspiciousReports(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function suspiciousReportShow(Request $request, string $report): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->verifications->suspiciousReportShow($request->user()->tenant_id, $report));
    }

    public function suspiciousReportInvestigate(Request $request, string $report): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'investigation_notes' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:4000'],
        ]);

        return $this->attempt(
            fn () => $this->verifications->suspiciousReportInvestigate($request->user()->tenant_id, $report, $validated, $request->user()),
            'Investigation updated.'
        );
    }

    public function suspiciousReportResolve(Request $request, string $report): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'You are not allowed to resolve suspicious reports.')) {
            return $denied;
        }
        $validated = $request->validate([
            'outcome' => ['required', Rule::in(array_keys(CertificateSuspiciousReport::OUTCOMES))],
            'investigation_notes' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'resolution_notes' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'reopen' => ['sometimes', 'boolean'],
        ]);

        return $this->attempt(
            fn () => $this->verifications->suspiciousReportResolve($request->user()->tenant_id, $report, $validated, $request->user()),
            'Report resolved.'
        );
    }

    public function analytics(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->verifications->analytics($request->user()->tenant_id, $validated));
    }

    public function apiUsage(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->attempt(fn () => $this->verifications->apiUsage(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function holderDashboard(Request $request): JsonResponse
    {
        return $this->attempt(fn () => $this->verifications->holderDashboard($request->user()));
    }

    public function holderAlerts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'alert_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateHolderAlert::TYPES))],
            'is_read' => ['sometimes', 'nullable', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->attempt(fn () => $this->verifications->holderAlerts(
            $request->user(),
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function holderAlertRead(Request $request, string $alert): JsonResponse
    {
        return $this->attempt(
            fn () => $this->verifications->holderAlertRead($request->user(), $alert),
            'Alert marked as read.'
        );
    }
}
