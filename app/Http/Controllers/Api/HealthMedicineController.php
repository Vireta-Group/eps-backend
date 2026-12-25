<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthDispensing;
use App\Models\HealthMedicine;
use App\Models\HealthMedicineBatch;
use App\Models\HealthPrescription;
use App\Models\HealthPrescriptionItem;
use App\Models\HealthVisit;
use App\Services\Health\HealthMedicineService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 1: Medicine Stock, Prescription & Dispensing - medicine registration for the medical room, stock batch entry with expiry/quality checks, current stock view, prescription creation from visits with known-allergy red alert and confirmation, FEFO batch auto-splitting dispensing with expired/insufficient stock block, controlled medicine double verification and detailed logs with monthly usage report, and serious-medicine parent notification.', weight: 121)]
class HealthMedicineController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthMedicineService $medicine
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access medicine inventory management.', 403);
        }

        return null;
    }

    protected function medicineValidationRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:150'],
            'generic_name' => ['nullable', 'string', 'max:150'],
            'brand_name' => ['nullable', 'string', 'max:150'],
            'category' => [$required, Rule::in(array_keys(HealthMedicine::CATEGORIES))],
            'dosage_form' => [$required, Rule::in(array_keys(HealthMedicine::DOSAGE_FORMS))],
            'strength' => ['nullable', 'string', 'max:100'],
            'unit' => ['nullable', 'string', 'max:30'],
            'min_stock_level' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'max_stock_level' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'reorder_quantity' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'storage_requirement' => ['nullable', Rule::in(array_keys(HealthMedicine::STORAGE_REQUIREMENTS))],
            'prescription_required' => ['nullable', 'boolean'],
            'is_controlled' => ['nullable', 'boolean'],
            'is_critical' => ['nullable', 'boolean'],
            'preferred_supplier_id' => ['nullable', 'uuid'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ];
    }

    // ===== Meta =====

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->medicine->meta(),
        ]);
    }

    // ===== Medicines =====

    public function medicinesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'category' => ['nullable', Rule::in(array_keys(HealthMedicine::CATEGORIES))],
            'dosage_form' => ['nullable', Rule::in(array_keys(HealthMedicine::DOSAGE_FORMS))],
            'storage_requirement' => ['nullable', Rule::in(array_keys(HealthMedicine::STORAGE_REQUIREMENTS))],
            'is_active' => ['nullable', 'boolean'],
            'is_controlled' => ['nullable', 'boolean'],
            'is_critical' => ['nullable', 'boolean'],
            'prescription_required' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->medicine->listMedicines($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function medicinesStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->medicineValidationRules(true));

        try {
            $data = $this->medicine->createMedicine($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Medicine registered.',
        ], 201);
    }

    public function medicinesShow(Request $request, string $medicine): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->medicine->showMedicine($request->user()->tenant_id, $medicine),
        ]);
    }

    public function medicinesUpdate(Request $request, string $medicine): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->medicineValidationRules(false));

        try {
            $data = $this->medicine->updateMedicine($request->user()->tenant_id, $medicine, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Medicine updated.',
        ]);
    }

    public function medicinesDestroy(Request $request, string $medicine): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->medicine->deleteMedicine($request->user()->tenant_id, $medicine);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Medicine deleted.',
        ]);
    }

    // ===== Stock Batches & Summary =====

    public function batchesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'medicine_id' => ['nullable', 'uuid'],
            'quality_check' => ['nullable', Rule::in(array_keys(HealthMedicineBatch::QUALITY_CHECKS))],
            'expiry_status' => ['nullable', Rule::in(['expired', 'urgent', 'critical', 'warning', 'ok'])],
            'expiring_within_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'in_stock' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->medicine->listBatches($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function batchesStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'medicine_id' => ['required', 'uuid'],
            'batch_number' => ['required', 'string', 'max:80'],
            'supplier_name' => ['nullable', 'string', 'max:150'],
            'purchase_date' => ['nullable', 'date'],
            'manufacturing_date' => ['nullable', 'date'],
            'expiry_date' => ['required', 'date'],
            'received_quantity' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'total_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'invoice_number' => ['nullable', 'string', 'max:80'],
            'invoice_url' => ['nullable', 'string'],
            'received_by' => ['nullable', 'uuid'],
            'quality_check' => ['nullable', Rule::in(array_keys(HealthMedicineBatch::QUALITY_CHECKS))],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->medicine->storeBatch($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Medicine stock batch received.',
        ], 201);
    }

    public function stockSummary(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'category' => ['nullable', Rule::in(array_keys(HealthMedicine::CATEGORIES))],
            'stock_status' => ['nullable', Rule::in(array_keys(HealthMedicineService::STOCK_STATUSES))],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->medicine->stockSummary($request->user()->tenant_id, $validated),
        ]);
    }

    // ===== Prescriptions =====

    public function visitPrescriptions(Request $request, string $visit): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(HealthPrescription::STATUSES))],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->medicine->listPrescriptions(
                $request->user()->tenant_id,
                ['visit_id' => $visit] + $validated,
                $perPage
            ),
        ]);
    }

    public function prescriptionsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'visit_id' => ['required', 'uuid'],
            'confirm_allergy' => ['nullable', 'boolean'],
            'allergy_check_notes' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.medicine_id' => ['nullable', 'uuid'],
            'items.*.medicine_code' => ['nullable', 'string', 'max:50'],
            'items.*.medicine_name' => ['nullable', 'string', 'max:200'],
            'items.*.dosage' => ['required', 'string', 'max:100'],
            'items.*.frequency' => ['required', 'string', 'max:100'],
            'items.*.duration' => ['required', 'string', 'max:100'],
            'items.*.route' => ['nullable', Rule::in(array_keys(HealthPrescriptionItem::ROUTES))],
            'items.*.special_instructions' => ['nullable', 'string'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'items.*.is_otc' => ['nullable', 'boolean'],
            'items.*.is_controlled' => ['nullable', 'boolean'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->medicine->createPrescription($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Prescription created.',
        ], 201);
    }

    public function prescriptionsShow(Request $request, string $prescription): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->medicine->showPrescription($request->user()->tenant_id, $prescription),
        ]);
    }

    public function prescriptionsCancel(Request $request, string $prescription): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->medicine->cancelPrescription($request->user()->tenant_id, $prescription, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Prescription cancelled.',
        ]);
    }

    // ===== Dispensings =====

    public function dispensingsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'visit_id' => ['nullable', 'uuid'],
            'prescription_id' => ['nullable', 'uuid'],
            'prescription_item_id' => ['nullable', 'uuid'],
            'medicine_id' => ['nullable', 'uuid'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'prescription_type' => ['nullable', Rule::in(array_keys(HealthDispensing::PRESCRIPTION_TYPES))],
            'is_controlled' => ['nullable', 'boolean'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->medicine->listDispensings($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function dispensingsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'prescription_id' => ['nullable', 'uuid'],
            'prescription_item_id' => ['nullable', 'uuid'],
            'visit_id' => ['nullable', 'uuid'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'patient_code' => ['nullable', 'string', 'max:50'],
            'patient_name' => ['nullable', 'string', 'max:150'],
            'medicine_id' => ['nullable', 'uuid'],
            'batch_id' => ['nullable', 'uuid'],
            'quantity_dispensed' => ['nullable', 'numeric', 'min:0.01', 'max:999999'],
            'dosage_instructions' => ['nullable', 'string'],
            'patient_acknowledgement' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
            'verified_by' => ['nullable', 'uuid'],
            'witness_name' => ['nullable', 'string', 'max:150'],
            'indication' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->medicine->createDispensing($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Medicine dispensed and stock deducted.',
        ], 201);
    }

    public function dispensingsShow(Request $request, string $dispensing): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->medicine->showDispensing($request->user()->tenant_id, $dispensing),
        ]);
    }

    // ===== Controlled Medicine Logs =====

    public function controlledLogsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'medicine_id' => ['nullable', 'uuid'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'dispensed_by' => ['nullable', 'uuid'],
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        try {
            $data = $this->medicine->listControlledLogs($request->user()->tenant_id, $validated, $perPage);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function controlledLogsMonthly(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        try {
            $data = $this->medicine->controlledMonthlyReport($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }
}
