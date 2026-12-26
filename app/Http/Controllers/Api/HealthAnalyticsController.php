<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthCampaign;
use App\Services\Health\HealthAnalyticsService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 4: Health Analytics & Reporting - real-time health dashboard (today medical room visits, current rest room patients, medicine low stock alerts, upcoming campaigns, pending follow-ups, vaccination due this week, open growth alerts), monthly summary, morbidity report with monthly illness pattern/age-class-gender analysis/seasonal variation/outbreak detection alerts, medicine report (monthly stock statement, consumption, expired medicine, cost analysis), campaign coverage/outcome/follow-up report, annual health report with growth/nutrition/vaccination/common issues/recommendations and authority submission format with CSV/HTML export.')]
class HealthAnalyticsController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthAnalyticsService $analytics
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access health analytics and reports.', 403);
        }

        return null;
    }

    protected function success(mixed $data, ?string $message = null, int $status = 200): JsonResponse
    {
        $payload = ['status' => 'success', 'data' => $data];
        if ($message !== null) {
            $payload['message'] = $message;
        }

        return response()->json($payload, $status);
    }

    protected function attempt(callable $callback, ?string $message = null): JsonResponse
    {
        try {
            $data = $callback();
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return $this->success($data, $message);
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->success($this->analytics->meta());
    }

    public function dashboard(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->analytics->dashboard($request->user()->tenant_id));
    }

    public function monthlySummary(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        return $this->attempt(fn () => $this->analytics->monthlySummary($request->user()->tenant_id, $validated));
    }

    public function morbidityReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'class_id' => ['nullable', 'uuid'],
            'school_class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'school_section_id' => ['nullable', 'uuid'],
            'gender' => ['nullable', 'string', 'max:20'],
            'patient_gender' => ['nullable', 'string', 'max:20'],
            'patient_type' => ['nullable', 'string', 'max:30'],
        ]);

        return $this->attempt(fn () => $this->analytics->morbidityReport($request->user()->tenant_id, $validated));
    }

    public function medicineReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'days' => ['nullable', 'integer', 'min:1', 'max:730'],
        ]);

        return $this->attempt(fn () => $this->analytics->medicineReport($request->user()->tenant_id, $validated));
    }

    public function campaignReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'campaign_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(array_keys(HealthCampaign::STATUSES))],
            'campaign_type' => ['nullable', Rule::in(array_keys(HealthCampaign::CAMPAIGN_TYPES))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->analytics->campaignReport($request->user()->tenant_id, $validated));
    }

    public function annualReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $this->annualFilters($request);

        return $this->attempt(fn () => $this->analytics->annualReport(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ));
    }

    public function annualExport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $this->annualFilters($request);

        return $this->attempt(fn () => $this->analytics->exportAnnualReport(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ));
    }

    protected function annualFilters(Request $request): array
    {
        return $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'academic_year' => ['nullable', 'string', 'max:20'],
            'prepared_by' => ['nullable', 'string', 'max:150'],
            'designation' => ['nullable', 'string', 'max:150'],
            'place' => ['nullable', 'string', 'max:150'],
        ]);
    }
}
