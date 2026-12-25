<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthGrowthAlert;
use App\Models\HealthGrowthReport;
use App\Models\StudentHealthProfile;
use App\Services\Health\HealthGrowthService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 2: Growth Monitoring - height/weight/BMI measurement recording with auto BMI, bulk measurement entry, growth chart data with WHO percentile comparison, WHO-based percentile alerts (stunting, underweight, obesity, sudden weight change, height stagnation), growth report to parents, and class/gender/year/national growth analytics.', weight: 126)]
class HealthGrowthController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthGrowthService $growth
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access growth monitoring.', 403);
        }

        return null;
    }

    protected function measurementValidationRules(bool $creating = false): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'record_date' => ['nullable', 'date'],
            'height_cm' => ['nullable', 'numeric', 'min:30', 'max:250'],
            'weight_kg' => ['nullable', 'numeric', 'min:1', 'max:300'],
            'bmi' => ['nullable', 'numeric', 'min:5', 'max:80'],
            'notes' => ['nullable', 'string'],
            'measured_by_name' => ['nullable', 'string', 'max:150'],
            'measurement_frequency' => ['nullable', Rule::in(array_keys(HealthGrowthService::MEASUREMENT_FREQUENCIES))],
        ];
    }

    protected function analyticsFilters(Request $request): array
    {
        return $request->validate([
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'search' => ['nullable', 'string', 'max:150'],
            'student_id' => ['nullable', 'string', 'max:64'],
        ]);
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->growth->meta(),
        ]);
    }

    public function measurementsIndex(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'measurement_frequency' => ['nullable', Rule::in(array_keys(HealthGrowthService::MEASUREMENT_FREQUENCIES))],
        ]);

        try {
            $data = $this->growth->listMeasurements($request->user()->tenant_id, $student, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function measurementStore(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate(array_merge($this->measurementValidationRules(true), [
            'height_cm' => ['nullable', 'numeric', 'min:30', 'max:250', 'required_without:weight_kg'],
            'weight_kg' => ['nullable', 'numeric', 'min:1', 'max:300', 'required_without:height_cm'],
        ]));

        try {
            $data = $this->growth->storeMeasurement($request->user()->tenant_id, $student, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => $data['created'] ? 'Growth measurement recorded successfully.' : 'Growth measurement updated successfully.',
            'data' => $data,
        ], $data['created'] ? 201 : 200);
    }

    public function measurementsBulkStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'measurements' => ['required', 'array', 'min:1'],
            'measurements.*.student_id' => ['nullable', 'string', 'max:64'],
            'measurements.*.record_date' => ['nullable', 'date'],
            'measurements.*.height_cm' => ['nullable', 'numeric', 'min:30', 'max:250'],
            'measurements.*.weight_kg' => ['nullable', 'numeric', 'min:1', 'max:300'],
            'measurements.*.bmi' => ['nullable', 'numeric', 'min:5', 'max:80'],
            'measurements.*.notes' => ['nullable', 'string'],
            'measurements.*.measured_by_name' => ['nullable', 'string', 'max:150'],
            'measurements.*.measurement_frequency' => ['nullable', Rule::in(array_keys(HealthGrowthService::MEASUREMENT_FREQUENCIES))],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Bulk growth measurement processing completed.',
            'data' => $this->growth->bulkStoreMeasurements($request->user()->tenant_id, $validated, $request->user()),
        ]);
    }

    public function measurementShow(Request $request, string $measurement): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->growth->showMeasurement($request->user()->tenant_id, $measurement),
        ]);
    }

    public function measurementUpdate(Request $request, string $measurement): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->measurementValidationRules());

        try {
            $data = $this->growth->updateMeasurement($request->user()->tenant_id, $measurement, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Growth measurement updated successfully.',
            'data' => $data,
        ]);
    }

    public function measurementDestroy(Request $request, string $measurement): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Growth measurement deleted successfully.',
            'data' => $this->growth->deleteMeasurement($request->user()->tenant_id, $measurement),
        ]);
    }

    public function growthChart(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        try {
            $data = $this->growth->growthChart($request->user()->tenant_id, $student, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function sendReport(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'report_type' => ['nullable', Rule::in(array_keys(HealthGrowthReport::REPORT_TYPES))],
            'period_from' => ['nullable', 'date'],
            'period_to' => ['nullable', 'date'],
        ]);

        try {
            $data = $this->growth->sendGrowthReport($request->user()->tenant_id, $student, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Growth report generated and sent to guardian.',
            'data' => $data,
        ], 201);
    }

    public function alertsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(HealthGrowthAlert::STATUSES))],
            'alert_type' => ['nullable', Rule::in(array_keys(HealthGrowthAlert::ALERT_TYPES))],
            'severity' => ['nullable', Rule::in(array_keys(HealthGrowthAlert::SEVERITIES))],
            'student_id' => ['nullable', 'string', 'max:64'],
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'search' => ['nullable', 'string', 'max:150'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        try {
            $data = $this->growth->listAlerts($request->user()->tenant_id, $validated, $perPage);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function alertResolve(Request $request, string $alert): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['resolved', 'dismissed', 'acknowledged'])],
            'resolution_notes' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->growth->resolveAlert($request->user()->tenant_id, $alert, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Growth alert updated successfully.',
            'data' => $data,
        ]);
    }

    public function classAnalytics(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->growth->classAnalytics($request->user()->tenant_id, $this->analyticsFilters($request)),
        ]);
    }

    public function genderAnalytics(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->growth->genderAnalytics($request->user()->tenant_id, $this->analyticsFilters($request)),
        ]);
    }

    public function yearAnalytics(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate(array_merge([
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'search' => ['nullable', 'string', 'max:150'],
            'student_id' => ['nullable', 'string', 'max:64'],
            'year_from' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'year_to' => ['nullable', 'integer', 'min:2000', 'max:2100', 'gte:year_from'],
        ]));

        return response()->json([
            'status' => 'success',
            'data' => $this->growth->yearAnalytics($request->user()->tenant_id, $validated),
        ]);
    }

    public function nationalAnalytics(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->growth->nationalComparison($request->user()->tenant_id, $this->analyticsFilters($request)),
        ]);
    }
}
