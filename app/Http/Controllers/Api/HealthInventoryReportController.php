<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthDispensing;
use App\Models\HealthMedicine;
use App\Models\HealthVisit;
use App\Services\Health\HealthInventoryReportService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 3: Medicine Inventory Reports - monthly stock statement (opening/purchases/dispensed/expired-wasted/closing), ABC analysis, consumption rate, dead stock, dispensing analytics (most dispensed, category, patient type, monthly trend, high consumption alerts) and dispensing reports (daily, monthly, per patient, per medicine, controlled medicine) with CSV/HTML export.')]
class HealthInventoryReportController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthInventoryReportService $reports
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access medicine inventory reports.', 403);
        }

        return null;
    }

    public function monthlyStatement(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        try {
            $data = $this->reports->monthlyStatement($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function monthlyStatementExport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        try {
            $data = $this->reports->exportMonthlyStatement($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function abcAnalysis(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'abc_class' => ['nullable', Rule::in(['A', 'B', 'C', 'a', 'b', 'c'])],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->abcAnalysis($request->user()->tenant_id, $validated),
        ]);
    }

    public function consumptionRate(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->consumptionRate($request->user()->tenant_id, $validated),
        ]);
    }

    public function deadStock(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->deadStock($request->user()->tenant_id, $validated),
        ]);
    }

    public function dispensingAnalytics(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'medicine_id' => ['nullable', 'uuid'],
            'category' => ['nullable', Rule::in(array_keys(HealthMedicine::CATEGORIES))],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->dispensingAnalytics($request->user()->tenant_id, $validated),
        ]);
    }

    public function highConsumption(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'multiplier' => ['nullable', 'numeric', 'min:0.1', 'max:100'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->highConsumptionAlerts($request->user()->tenant_id, $validated),
        ]);
    }

    public function dispensingDaily(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'medicine_id' => ['nullable', 'uuid'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'prescription_type' => ['nullable', Rule::in(array_keys(HealthDispensing::PRESCRIPTION_TYPES))],
            'is_controlled' => ['nullable', 'boolean'],
            'category' => ['nullable', Rule::in(array_keys(HealthMedicine::CATEGORIES))],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->dailyDispensingSummary($request->user()->tenant_id, $validated),
        ]);
    }

    public function dispensingMonthly(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'medicine_id' => ['nullable', 'uuid'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'prescription_type' => ['nullable', Rule::in(array_keys(HealthDispensing::PRESCRIPTION_TYPES))],
            'is_controlled' => ['nullable', 'boolean'],
            'category' => ['nullable', Rule::in(array_keys(HealthMedicine::CATEGORIES))],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->reports->monthlyDispensingReport($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function dispensingPerPatient(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'medicine_id' => ['nullable', 'uuid'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->perPatientReport($request->user()->tenant_id, $validated),
        ]);
    }

    public function dispensingPerMedicine(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'medicine_id' => ['nullable', 'uuid'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'category' => ['nullable', Rule::in(array_keys(HealthMedicine::CATEGORIES))],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->perMedicineReport($request->user()->tenant_id, $validated),
        ]);
    }

    public function dispensingControlled(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'medicine_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->reports->controlledMedicineReport($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function dispensingExport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'report_type' => ['nullable', Rule::in(['daily', 'monthly', 'per_patient', 'per_medicine', 'controlled'])],
            'date' => ['nullable', 'date'],
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'medicine_id' => ['nullable', 'uuid'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'prescription_type' => ['nullable', Rule::in(array_keys(HealthDispensing::PRESCRIPTION_TYPES))],
            'is_controlled' => ['nullable', 'boolean'],
            'category' => ['nullable', Rule::in(array_keys(HealthMedicine::CATEGORIES))],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->reports->exportDispensingReport($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }
}
