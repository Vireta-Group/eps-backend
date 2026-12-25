<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthDisposal;
use App\Models\HealthInventorySetting;
use App\Models\HealthMedicineBatch;
use App\Models\HealthStockEntry;
use App\Services\Health\HealthInventoryService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 3: Medicine Inventory - inventory settings, medicine suppliers, stock entry with approval threshold, current stock view & export, stock history ledger, FEFO/FIFO batch suggestion with confirmation, expiry tracking alerts (90/60/30/15 days + expired), near-expiry management actions, disposal with accounts write-off record, low stock alerts (yellow/orange/red) and weekly principal stock summary.')]
class HealthInventoryController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthInventoryService $inventory
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access medicine inventory management.', 403);
        }

        return null;
    }

    protected function denyUnlessHealthAdmin(Request $request, string $message): ?JsonResponse
    {
        if (! $this->isHealthAdmin($request->user())) {
            return $this->healthError($message, 403);
        }

        return null;
    }

    // ===== Meta & Settings =====

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->meta($request->user()->tenant_id),
        ]);
    }

    public function settingsShow(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->showSettings($request->user()->tenant_id),
        ]);
    }

    public function settingsUpdate(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }
        if ($denied = $this->denyUnlessHealthAdmin($request, 'Only school administrators can update inventory settings.')) {
            return $denied;
        }

        $validated = $request->validate([
            'stock_entry_approval_threshold' => ['sometimes', 'numeric', 'min:0', 'max:99999999'],
            'rotation_method' => ['sometimes', Rule::in(array_keys(HealthInventorySetting::ROTATION_METHODS))],
            'expiry_alert_days' => ['sometimes', 'array'],
            'expiry_alert_days.first_warning' => ['nullable', 'integer', 'min:1', 'max:365'],
            'expiry_alert_days.second_warning' => ['nullable', 'integer', 'min:1', 'max:365'],
            'expiry_alert_days.critical' => ['nullable', 'integer', 'min:1', 'max:365'],
            'expiry_alert_days.urgent' => ['nullable', 'integer', 'min:1', 'max:365'],
            'low_stock_yellow_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'low_stock_red_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'dead_stock_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
            'high_consumption_multiplier' => ['sometimes', 'numeric', 'min:0.1', 'max:100'],
            'auto_flag_expired' => ['sometimes', 'boolean'],
            'notify_roles' => ['sometimes', 'array'],
            'notify_roles.*' => ['string', 'max:60'],
            'weekly_summary_day' => ['sometimes', 'string', 'in:monday,tuesday,wednesday,thursday,friday,saturday,sunday'],
        ]);

        try {
            $data = $this->inventory->updateSettings($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Inventory settings updated.',
        ]);
    }

    // ===== Suppliers =====

    protected function supplierRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:150'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function suppliersIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->listSuppliers($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function suppliersStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->supplierRules(true));

        try {
            $data = $this->inventory->createSupplier($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Supplier registered.',
        ], 201);
    }

    public function suppliersShow(Request $request, string $supplier): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->showSupplier($request->user()->tenant_id, $supplier),
        ]);
    }

    public function suppliersUpdate(Request $request, string $supplier): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->supplierRules(false));

        try {
            $data = $this->inventory->updateSupplier($request->user()->tenant_id, $supplier, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Supplier updated.',
        ]);
    }

    public function suppliersDestroy(Request $request, string $supplier): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->inventory->deleteSupplier($request->user()->tenant_id, $supplier);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Supplier deleted.',
        ]);
    }

    // ===== Stock Entries =====

    public function stockEntriesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(HealthStockEntry::STATUSES))],
            'medicine_id' => ['nullable', 'uuid'],
            'supplier_id' => ['nullable', 'uuid'],
            'quality_check' => ['nullable', Rule::in(array_keys(HealthMedicineBatch::QUALITY_CHECKS))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->listStockEntries($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function stockEntriesStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'medicine_id' => ['required', 'uuid'],
            'supplier_id' => ['nullable', 'uuid'],
            'supplier_name' => ['nullable', 'string', 'max:150'],
            'purchase_date' => ['nullable', 'date'],
            'received_quantity' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'total_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'batch_number' => ['required', 'string', 'max:80'],
            'manufacturing_date' => ['nullable', 'date'],
            'expiry_date' => ['required', 'date'],
            'invoice_number' => ['nullable', 'string', 'max:80'],
            'invoice_url' => ['nullable', 'string'],
            'received_by' => ['nullable', 'uuid'],
            'quality_check' => ['nullable', Rule::in(array_keys(HealthMedicineBatch::QUALITY_CHECKS))],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->inventory->createStockEntry($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => ! empty($data['requires_approval'])
                ? 'Stock entry submitted and awaiting approval.'
                : 'Stock entry recorded and batch added to inventory.',
        ], 201);
    }

    public function stockEntriesShow(Request $request, string $entry): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->showStockEntry($request->user()->tenant_id, $entry),
        ]);
    }

    public function stockEntriesApprove(Request $request, string $entry): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthAdmin($request, 'Only school administrators can approve stock entries.')) {
            return $denied;
        }

        try {
            $data = $this->inventory->approveStockEntry($request->user()->tenant_id, $entry, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Stock entry approved and batch added to inventory.',
        ]);
    }

    public function stockEntriesReject(Request $request, string $entry): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthAdmin($request, 'Only school administrators can reject stock entries.')) {
            return $denied;
        }

        $validated = $request->validate([
            'rejection_reason' => ['required_without:reason', 'nullable', 'string', 'max:500'],
            'reason' => ['required_without:rejection_reason', 'nullable', 'string', 'max:500'],
        ]);

        try {
            $data = $this->inventory->rejectStockEntry($request->user()->tenant_id, $entry, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Stock entry rejected.',
        ]);
    }

    // ===== Current Stock & Movements =====

    public function currentStock(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'category' => ['nullable', Rule::in(array_keys(\App\Models\HealthMedicine::CATEGORIES))],
            'dosage_form' => ['nullable', Rule::in(array_keys(\App\Models\HealthMedicine::DOSAGE_FORMS))],
            'storage_requirement' => ['nullable', Rule::in(array_keys(\App\Models\HealthMedicine::STORAGE_REQUIREMENTS))],
            'medicine_id' => ['nullable', 'uuid'],
            'is_active' => ['nullable', 'boolean'],
            'is_critical' => ['nullable', 'boolean'],
            'stock_level' => ['nullable', Rule::in(['ok', 'low', 'critical', 'expired', 'out_of_stock'])],
            'low_stock_level' => ['nullable', Rule::in(['yellow', 'orange', 'red'])],
            'expiry_status' => ['nullable', Rule::in(['expired', 'expiring_90', 'expiring_30'])],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->currentStock($request->user()->tenant_id, $validated),
        ]);
    }

    public function currentStockExport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'category' => ['nullable', 'string', 'max:60'],
            'stock_level' => ['nullable', Rule::in(['ok', 'low', 'critical', 'expired', 'out_of_stock'])],
            'low_stock_level' => ['nullable', Rule::in(['yellow', 'orange', 'red'])],
            'expiry_status' => ['nullable', Rule::in(['expired', 'expiring_90', 'expiring_30'])],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->exportCurrentStock($request->user()->tenant_id, $validated),
        ]);
    }

    public function movementsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'medicine_id' => ['nullable', 'uuid'],
            'batch_id' => ['nullable', 'uuid'],
            'movement_type' => ['nullable', Rule::in(array_keys(\App\Models\HealthStockMovement::MOVEMENT_TYPES))],
            'reference_type' => ['nullable', 'string', 'max:40'],
            'reference_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->listMovements($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    // ===== FEFO / FIFO Batch Suggestion =====

    public function batchSuggest(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'medicine_id' => ['required', 'string', 'max:150'],
            'quantity' => ['required', 'numeric', 'min:0.01', 'max:999999'],
        ]);

        try {
            $data = $this->inventory->suggestBatches(
                $request->user()->tenant_id,
                (string) $validated['medicine_id'],
                (float) $validated['quantity']
            );
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function batchConfirmSuggestion(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'medicine_id' => ['required', 'uuid'],
            'quantity' => ['required', 'numeric', 'min:0.01', 'max:999999'],
        ]);

        try {
            $data = $this->inventory->confirmBatchSuggestion($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Batch allocation suggestion confirmed.',
        ]);
    }

    // ===== Expiry Tracking =====

    public function nearExpiry(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'medicine_id' => ['nullable', 'uuid'],
            'category' => ['nullable', 'string', 'max:60'],
            'expiry_status' => ['nullable', Rule::in(['first_warning', 'second_warning', 'critical', 'urgent'])],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->nearExpiry($request->user()->tenant_id, $validated),
        ]);
    }

    public function nearExpiryAction(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(array_keys(HealthInventoryService::NEAR_EXPIRY_ACTIONS))],
            'quantity' => ['nullable', 'numeric', 'min:0.01', 'max:999999'],
            'disposal_method' => ['nullable', Rule::in(array_keys(HealthDisposal::METHODS))],
            'disposal_date' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:500'],
            'witness_name' => ['nullable', 'string', 'max:150'],
            'authorization_by' => ['nullable', 'string', 'max:150'],
            'authorization_note' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->inventory->nearExpiryAction($request->user()->tenant_id, $batch, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Near expiry action recorded.',
        ]);
    }

    public function expiredBatches(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'medicine_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->expiredBatches($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function expiryAlertsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'alert_level' => ['nullable', Rule::in(array_keys(\App\Models\HealthExpiryAlert::ALERT_LEVELS))],
            'status' => ['nullable', 'string', 'max:20'],
            'medicine_id' => ['nullable', 'uuid'],
            'batch_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->listExpiryAlerts($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function expiryAlertsRun(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $data = $this->inventory->runExpiryAlerts($request->user()->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Expiry monitoring completed.',
        ]);
    }

    // ===== Disposal & Accounts Write-off =====

    public function disposalsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'medicine_id' => ['nullable', 'uuid'],
            'batch_id' => ['nullable', 'uuid'],
            'disposal_method' => ['nullable', Rule::in(array_keys(HealthDisposal::METHODS))],
            'accounts_write_off_status' => ['nullable', Rule::in(array_keys(HealthDisposal::ACCOUNTS_STATUSES))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->listDisposals($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function disposalsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'medicine_id' => ['required', 'uuid'],
            'batch_id' => ['required', 'uuid'],
            'disposal_method' => ['required', Rule::in(array_keys(HealthDisposal::METHODS))],
            'quantity_disposed' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'disposal_date' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:500'],
            'witness_name' => ['nullable', 'string', 'max:150'],
            'authorization_by' => ['nullable', 'string', 'max:150'],
            'authorization_note' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->inventory->createDisposal($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Disposal recorded and stock deducted.',
        ], 201);
    }

    public function disposalsShow(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->showDisposal($request->user()->tenant_id, $disposal),
        ]);
    }

    public function disposalsRecordWriteOff(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthAdmin($request, 'Only school administrators can record accounts write-off entries.')) {
            return $denied;
        }

        $validated = $request->validate([
            'reference' => ['nullable', 'string', 'max:80'],
            'accounts_write_off_reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->inventory->recordAccountsWriteOff($request->user()->tenant_id, $disposal, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Accounts write-off entry recorded.',
        ]);
    }

    // ===== Low Stock Alerts & Weekly Summary =====

    public function lowStockDashboard(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->lowStockDashboard($request->user()->tenant_id),
        ]);
    }

    public function lowStockAlertsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'alert_level' => ['nullable', Rule::in(['yellow', 'orange', 'red'])],
            'status' => ['nullable', Rule::in(array_keys(\App\Models\HealthLowStockAlert::STATUSES))],
            'medicine_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->listLowStockAlerts($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function lowStockAlertsRun(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $data = $this->inventory->runLowStockAlerts($request->user()->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Low stock monitoring completed.',
        ]);
    }

    public function weeklySummarySend(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthAdmin($request, 'Only school administrators can send the weekly stock summary.')) {
            return $denied;
        }

        $data = $this->inventory->sendWeeklySummaries($request->user()->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Weekly stock summary sent to principal.',
        ]);
    }
}
