<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventExpense;
use App\Models\EventOtherIncome;
use App\Models\EventPettyCash;
use App\Models\EventVarianceAnalysis;
use App\Models\EventVendor;
use App\Models\EventVendorDispute;
use App\Models\EventVendorPayment;
use App\Services\Event\EventBudgetService;
use App\Services\Event\EventExpenseService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event expense management: budget vs actual real-time tracking with color coding, over-budget alerts, variance analysis, vendors with agreements/payment terms/blacklist, vendor payment request-approve-pay workflow with receipt, vendor disputes with resolution/rating, expense entries with approval, petty cash fund/replenishment/close/reconciliation, expense timeline phases, other income and event P&L report with financial summary and cost efficiency.', weight: 115)]
class EventExpenseController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventExpenseService $expenses
    ) {
    }

    private function ensureExpense(Event $event, EventExpense $expense): void
    {
        if ($expense->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensurePettyCash(Event $event, EventPettyCash $pettyCash): void
    {
        if ($pettyCash->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureVendor(Event $event, EventVendor $vendor): void
    {
        if ($vendor->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensurePayment(Event $event, EventVendorPayment $payment): void
    {
        if ($payment->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureDispute(Event $event, EventVendorDispute $dispute): void
    {
        if ($dispute->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureIncome(Event $event, EventOtherIncome $income): void
    {
        if ($income->event_id !== $event->id) {
            abort(404);
        }
    }

    // ===== Budget vs Actual & Variance =====

    public function budgetVsActual(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event expenses.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->budgetVsActual($event),
        ]);
    }

    public function varianceReport(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event variance analysis.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->varianceReport($event),
        ]);
    }

    public function saveVariance(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to record variance analysis.', 403);
        }
        $validated = $request->validate([
            'category' => ['required_without:budget_item_id', 'nullable', Rule::in(array_keys(EventBudgetService::DEFAULT_STRUCTURE))],
            'budget_item_id' => ['nullable', 'uuid'],
            'variance_reason' => ['nullable', 'string', 'max:2000'],
            'lesson_learned' => ['nullable', 'string', 'max:2000'],
            'action_plan' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $analysis = $this->expenses->saveVariance($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Variance analysis saved.',
            'data' => $this->expenses->variancePayload($analysis),
        ], 201);
    }

    public function deleteVariance(Request $request, Event $event, EventVarianceAnalysis $analysis): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($analysis->event_id !== $event->id) {
            abort(404);
        }
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete variance analysis.', 403);
        }
        $this->expenses->deleteVariance($analysis);

        return response()->json([
            'status' => 'success',
            'message' => 'Variance analysis deleted.',
        ]);
    }

    // ===== Expenses =====

    public function expensesIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event expenses.', 403);
        }
        $validated = $request->validate([
            'approval_status' => ['nullable', Rule::in(EventExpense::STATUSES)],
            'category' => ['nullable', Rule::in(array_keys(EventBudgetService::DEFAULT_STRUCTURE))],
            'payment_method' => ['nullable', Rule::in(array_keys(EventExpense::PAYMENT_METHODS))],
            'expense_phase' => ['nullable', Rule::in(array_keys(EventExpense::PHASES))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'is_petty_cash' => ['nullable', 'boolean'],
            'petty_cash_id' => ['nullable', 'uuid'],
            'vendor_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);
        if (array_key_exists('is_petty_cash', $validated) && $validated['is_petty_cash'] !== null) {
            $validated['is_petty_cash'] = (bool) $validated['is_petty_cash'];
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->listExpenses($event, $validated, $perPage),
        ]);
    }

    public function expenseStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create event expenses.', 403);
        }
        $validated = $request->validate($this->expenseRules(true));

        try {
            $expense = $this->expenses->createExpense($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense recorded and submitted for approval.',
            'data' => $this->expenses->expensePayload($expense),
        ], 201);
    }

    private function expenseRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return [
            'expense_date' => [$req, 'date'],
            'category' => [$req, Rule::in(array_keys(EventBudgetService::DEFAULT_STRUCTURE))],
            'sub_category' => ['nullable', 'string', 'max:150'],
            'description' => [$req, 'string', 'max:2000'],
            'amount' => [$req, 'numeric', 'min:0.01'],
            'payment_method' => ['nullable', Rule::in(array_keys(EventExpense::PAYMENT_METHODS))],
            'paid_to' => ['nullable', 'string', 'max:200'],
            'payee_type' => ['nullable', Rule::in(EventExpense::PAYEE_TYPES)],
            'budget_item_id' => ['nullable', 'uuid'],
            'vendor_id' => ['nullable', 'uuid'],
            'petty_cash_id' => ['nullable', 'uuid'],
            'is_petty_cash' => ['nullable', 'boolean'],
            'invoice_receipt_path' => [$req, 'string', 'max:500'],
            'invoice_number' => ['nullable', 'string', 'max:100'],
            'paid_by' => ['nullable', 'string', 'max:150'],
            'expense_phase' => ['nullable', Rule::in(array_keys(EventExpense::PHASES))],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function expenseShow(Request $request, Event $event, EventExpense $expense): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureExpense($event, $expense);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event expenses.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->expensePayload($expense),
        ]);
    }

    public function expenseUpdate(Request $request, Event $event, EventExpense $expense): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureExpense($event, $expense);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update event expenses.', 403);
        }
        $validated = $request->validate($this->expenseRules(false));

        try {
            $updated = $this->expenses->updateExpense($event, $expense, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense updated.',
            'data' => $this->expenses->expensePayload($updated),
        ]);
    }

    public function expenseDelete(Request $request, Event $event, EventExpense $expense): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureExpense($event, $expense);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete event expenses.', 403);
        }

        try {
            $this->expenses->deleteExpense($expense);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense deleted.',
        ]);
    }

    public function expenseApprove(Request $request, Event $event, EventExpense $expense): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureExpense($event, $expense);
        if (! $this->isEventAdmin($request->user())) {
            return $this->eventError('Only admin can approve event expenses.', 403);
        }

        try {
            $result = $this->expenses->approveExpense($event, $expense, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => [
                'expense' => $result['expense'],
                'budget_vs_actual' => $result['budget_vs_actual'],
            ],
        ]);
    }

    public function expenseReject(Request $request, Event $event, EventExpense $expense): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureExpense($event, $expense);
        if (! $this->isEventAdmin($request->user())) {
            return $this->eventError('Only admin can reject event expenses.', 403);
        }
        $validated = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->expenses->rejectExpense($expense, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense rejected.',
            'data' => $this->expenses->expensePayload($updated),
        ]);
    }

    public function expenseTimeline(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view expense timeline.', 403);
        }
        $validated = $request->validate([
            'approval_status' => ['nullable', Rule::in(EventExpense::STATUSES)],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->expenseTimeline($event, $validated),
        ]);
    }

    // ===== Petty Cash =====

    public function pettyCashIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view petty cash.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->listPettyCashes($event),
        ]);
    }

    public function pettyCashStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to allocate petty cash.', 403);
        }
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:150'],
            'fund_amount' => ['required', 'numeric', 'min:0.01'],
            'custodian_id' => ['nullable', 'uuid'],
            'custodian_name' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $pettyCash = $this->expenses->createPettyCash($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash fund allocated.',
            'data' => $this->expenses->pettyCashPayload($pettyCash->fresh(), true),
        ], 201);
    }

    public function pettyCashShow(Request $request, Event $event, EventPettyCash $pettyCash): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePettyCash($event, $pettyCash);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view petty cash.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->pettyCashPayload($pettyCash, true),
        ]);
    }

    public function pettyCashReplenish(Request $request, Event $event, EventPettyCash $pettyCash): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePettyCash($event, $pettyCash);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to replenish petty cash.', 403);
        }
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'transaction_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $updated = $this->expenses->replenishPettyCash($event, $pettyCash, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash fund replenished.',
            'data' => $this->expenses->pettyCashPayload($updated, true),
        ]);
    }

    public function pettyCashClose(Request $request, Event $event, EventPettyCash $pettyCash): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePettyCash($event, $pettyCash);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to close petty cash.', 403);
        }
        $validated = $request->validate([
            'return_amount' => ['nullable', 'numeric', 'min:0'],
            'transaction_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $closed = $this->expenses->closePettyCash($event, $pettyCash, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash fund closed.',
            'data' => $this->expenses->pettyCashPayload($closed, true),
        ]);
    }

    public function pettyCashReconcile(Request $request, Event $event, EventPettyCash $pettyCash): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePettyCash($event, $pettyCash);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to reconcile petty cash.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->reconcilePettyCash($pettyCash),
        ]);
    }

    // ===== Vendors =====

    public function vendorsIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event vendors.', 403);
        }
        $validated = $request->validate([
            'category' => ['nullable', Rule::in(array_keys(EventVendor::CATEGORIES))],
            'is_blacklisted' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->listVendors($event, $validated),
        ]);
    }

    private function vendorRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return [
            'name' => [$req, 'string', 'max:200'],
            'category' => ['nullable', Rule::in(array_keys(EventVendor::CATEGORIES))],
            'contact_person' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'agreement_path' => ['nullable', 'string', 'max:500'],
            'payment_terms' => ['nullable', Rule::in(array_keys(EventVendor::PAYMENT_TERMS))],
            'advance_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'contract_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function vendorStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event vendors.', 403);
        }
        $validated = $request->validate($this->vendorRules(true));
        $vendor = $this->expenses->createVendor($event, $validated, $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor added.',
            'data' => $this->expenses->vendorPayload($vendor, true),
        ], 201);
    }

    public function vendorShow(Request $request, Event $event, EventVendor $vendor): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureVendor($event, $vendor);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event vendors.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->vendorPayload($vendor, true),
        ]);
    }

    public function vendorUpdate(Request $request, Event $event, EventVendor $vendor): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureVendor($event, $vendor);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event vendors.', 403);
        }
        $validated = $request->validate(array_merge($this->vendorRules(false), [
            'is_blacklisted' => ['nullable', 'boolean'],
            'blacklist_reason' => ['nullable', 'string', 'max:1000'],
        ]));
        $updated = $this->expenses->updateVendor($vendor, $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor updated.',
            'data' => $this->expenses->vendorPayload($updated, true),
        ]);
    }

    public function vendorDelete(Request $request, Event $event, EventVendor $vendor): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureVendor($event, $vendor);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event vendors.', 403);
        }

        try {
            $this->expenses->deleteVendor($vendor);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor deleted.',
        ]);
    }

    public function vendorBlacklist(Request $request, Event $event, EventVendor $vendor): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureVendor($event, $vendor);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to blacklist event vendors.', 403);
        }
        $validated = $request->validate([
            'is_blacklisted' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'blacklist_reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $updated = $this->expenses->blacklistVendor($vendor, $validated);

        return response()->json([
            'status' => 'success',
            'message' => $updated->is_blacklisted ? 'Vendor blacklisted.' : 'Vendor removed from blacklist.',
            'data' => $this->expenses->vendorPayload($updated, true),
        ]);
    }

    // ===== Vendor Payments =====

    public function vendorPaymentsIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view vendor payments.', 403);
        }
        $validated = $request->validate([
            'approval_status' => ['nullable', Rule::in(EventVendorPayment::STATUSES)],
            'payment_type' => ['nullable', Rule::in(EventVendorPayment::PAYMENT_TYPES)],
            'vendor_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->listVendorPayments($event, $validated, $perPage),
        ]);
    }

    public function vendorPaymentStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to request vendor payments.', 403);
        }
        $validated = $request->validate([
            'vendor_id' => ['required', 'uuid'],
            'service_description' => ['required', 'string', 'max:2000'],
            'invoice_number' => ['nullable', 'string', 'max:100'],
            'invoice_amount' => ['required', 'numeric', 'min:0.01'],
            'invoice_path' => ['nullable', 'string', 'max:500'],
            'payment_type' => ['nullable', Rule::in(EventVendorPayment::PAYMENT_TYPES)],
            'payment_method' => ['nullable', Rule::in(EventVendorPayment::PAYMENT_METHODS)],
            'budget_category' => ['nullable', Rule::in(array_keys(EventBudgetService::DEFAULT_STRUCTURE))],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $payment = $this->expenses->createVendorPayment($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor payment request submitted for admin approval.',
            'data' => $this->expenses->paymentPayload($payment),
        ], 201);
    }

    public function vendorPaymentShow(Request $request, Event $event, EventVendorPayment $vendorPayment): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePayment($event, $vendorPayment);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view vendor payments.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->paymentPayload($vendorPayment),
        ]);
    }

    public function vendorPaymentApprove(Request $request, Event $event, EventVendorPayment $vendorPayment): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePayment($event, $vendorPayment);
        if (! $this->isEventAdmin($request->user())) {
            return $this->eventError('Only admin can approve vendor payments.', 403);
        }
        $validated = $request->validate([
            'approval_notes' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->expenses->approveVendorPayment($vendorPayment, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor payment approved. Accountant can now record payment.',
            'data' => $this->expenses->paymentPayload($updated),
        ]);
    }

    public function vendorPaymentReject(Request $request, Event $event, EventVendorPayment $vendorPayment): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePayment($event, $vendorPayment);
        if (! $this->isEventAdmin($request->user())) {
            return $this->eventError('Only admin can reject vendor payments.', 403);
        }
        $validated = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->expenses->rejectVendorPayment($vendorPayment, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor payment rejected.',
            'data' => $this->expenses->paymentPayload($updated),
        ]);
    }

    public function vendorPaymentPay(Request $request, Event $event, EventVendorPayment $vendorPayment): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePayment($event, $vendorPayment);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to record vendor payments.', 403);
        }
        $validated = $request->validate([
            'payment_date' => ['nullable', 'date'],
            'payment_method' => ['nullable', Rule::in(EventVendorPayment::PAYMENT_METHODS)],
            'transaction_id' => ['nullable', 'string', 'max:120'],
            'budget_item_id' => ['nullable', 'uuid'],
            'sub_category' => ['nullable', 'string', 'max:150'],
            'notify_vendor' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->expenses->recordVendorPayment($event, $vendorPayment, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => [
                'payment' => $result['payment'],
                'receipt' => $result['receipt'],
                'vendor_notified' => $result['vendor_notified'] ?? false,
                'budget_vs_actual' => $this->expenses->budgetVsActual($event->fresh()),
            ],
        ]);
    }

    public function vendorPaymentReceipt(Request $request, Event $event, EventVendorPayment $vendorPayment): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePayment($event, $vendorPayment);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view vendor payment receipts.', 403);
        }
        if (! $vendorPayment->receipt_number) {
            return $this->eventError('Receipt is available only after the payment is recorded.', 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => array_merge(
                $this->expenses->paymentPayload($vendorPayment),
                $this->expenses->receiptPayload($vendorPayment->fresh())
            ),
        ]);
    }

    // ===== Vendor Disputes =====

    public function disputesIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view vendor disputes.', 403);
        }
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EventVendorDispute::STATUSES)],
            'vendor_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->listDisputes($event, $validated, $perPage),
        ]);
    }

    public function disputeStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to record vendor disputes.', 403);
        }
        $validated = $request->validate([
            'vendor_id' => ['required', 'uuid'],
            'vendor_payment_id' => ['nullable', 'uuid'],
            'issue_description' => ['required', 'string', 'max:4000'],
            'issue_documents' => ['nullable', 'array'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $dispute = $this->expenses->createDispute($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor dispute recorded.',
            'data' => $this->expenses->disputePayload($dispute->fresh()),
        ], 201);
    }

    public function disputeShow(Request $request, Event $event, EventVendorDispute $dispute): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureDispute($event, $dispute);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view vendor disputes.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->disputePayload($dispute),
        ]);
    }

    public function disputeRespond(Request $request, Event $event, EventVendorDispute $dispute): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureDispute($event, $dispute);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update vendor disputes.', 403);
        }
        $validated = $request->validate([
            'vendor_response' => ['required', 'string', 'max:4000'],
        ]);

        try {
            $updated = $this->expenses->respondDispute($dispute, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor response recorded.',
            'data' => $this->expenses->disputePayload($updated),
        ]);
    }

    public function disputeResolve(Request $request, Event $event, EventVendorDispute $dispute): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureDispute($event, $dispute);
        if (! $this->isEventAdmin($request->user())) {
            return $this->eventError('Only admin can resolve vendor disputes.', 403);
        }
        $validated = $request->validate([
            'final_decision' => ['required', 'string', 'max:4000'],
            'blacklist_vendor' => ['nullable', 'boolean'],
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->expenses->resolveDispute($dispute, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor dispute resolved.',
            'data' => $this->expenses->disputePayload($updated),
        ]);
    }

    // ===== Other Income =====

    public function incomesIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event income.', 403);
        }
        $validated = $request->validate([
            'income_type' => ['nullable', Rule::in(array_keys(EventOtherIncome::TYPES))],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->listIncomes($event, $validated),
        ]);
    }

    public function incomeStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to record event income.', 403);
        }
        $validated = $request->validate([
            'income_type' => ['required', Rule::in(array_keys(EventOtherIncome::TYPES))],
            'source_name' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'received_date' => ['required', 'date'],
            'payment_method' => ['nullable', Rule::in(EventOtherIncome::PAYMENT_METHODS)],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'receipt_path' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $income = $this->expenses->createIncome($event, $validated, $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Other income recorded.',
            'data' => $this->expenses->incomePayload($income),
        ], 201);
    }

    public function incomeUpdate(Request $request, Event $event, EventOtherIncome $income): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureIncome($event, $income);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update event income.', 403);
        }
        $validated = $request->validate([
            'income_type' => ['sometimes', Rule::in(array_keys(EventOtherIncome::TYPES))],
            'source_name' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'amount' => ['sometimes', 'numeric', 'min:0.01'],
            'received_date' => ['sometimes', 'date'],
            'payment_method' => ['nullable', Rule::in(EventOtherIncome::PAYMENT_METHODS)],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'receipt_path' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $updated = $this->expenses->updateIncome($income, $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Other income updated.',
            'data' => $this->expenses->incomePayload($updated),
        ]);
    }

    public function incomeDelete(Request $request, Event $event, EventOtherIncome $income): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureIncome($event, $income);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete event income.', 403);
        }
        $this->expenses->deleteIncome($income);

        return response()->json([
            'status' => 'success',
            'message' => 'Other income deleted.',
        ]);
    }

    // ===== P&L =====

    public function pnl(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event P&L.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->pnl($event),
        ]);
    }

    public function financialSummary(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event financial summary.', 403);
        }
        $pnl = $this->expenses->pnl($event);

        return response()->json([
            'status' => 'success',
            'data' => [
                'event' => $pnl['event'],
                'financial_summary' => $pnl['financial_summary'],
                'income' => $pnl['income'],
                'expenses' => $pnl['expenses'],
                'net_surplus_deficit' => $pnl['net_surplus_deficit'],
                'pl_margin_percent' => $pnl['pl_margin_percent'],
            ],
        ]);
    }
}
