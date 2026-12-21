<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingBudget;
use App\Models\AccountingBudgetException;
use App\Models\AccountingBudgetItem;
use App\Models\AccountingBudgetRevision;
use App\Services\Accounting\AccountingBudgetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Budget management: annual budget preparation (incremental & zero based), department/cost center budgets, monthly allocations (equal, seasonal, manual), consolidation & approval workflow, mid-year revisions, exceptions, carry forward, budget vs actual and 80/90/100% alerts.', weight: 108)]
class AccountingBudgetController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingBudgetService $budgets
    ) {
    }

    private function itemFields(): array
    {
        return [
            'items.*.line_type' => ['required', Rule::in(AccountingBudgetItem::LINES)],
            'items.*.account_id' => ['required', 'uuid'],
            'items.*.annual_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.previous_year_actual' => ['nullable', 'numeric', 'min:0'],
            'items.*.growth_rate' => ['nullable', 'numeric'],
            'items.*.zero_based' => ['nullable', 'boolean'],
            'items.*.justification' => ['nullable', 'string', 'max:2000'],
            'items.*.allocation_method' => ['nullable', Rule::in(AccountingBudgetItem::ALLOCATION_METHODS)],
            'items.*.seasonal_weights' => ['nullable', 'array'],
            'items.*.seasonal_weights.*' => ['numeric', 'min:0'],
            'items.*.manual_allocations' => ['nullable', 'array'],
            'items.*.manual_allocations.*' => ['numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function budgetRules(bool $creating): array
    {
        $rules = [
            'fiscal_year' => [$creating ? 'required' : 'sometimes', 'integer', 'min:2000', 'max:2100'],
            'title' => ['nullable', 'string', 'max:200'],
            'department_id' => ['nullable', 'uuid'],
            'department_name' => ['nullable', 'string', 'max:150'],
            'cost_center' => ['nullable', 'string', 'max:100'],
            'budget_method' => ['nullable', Rule::in(AccountingBudget::METHODS)],
            'carry_forward_rule' => ['nullable', Rule::in(AccountingBudget::CARRY_FORWARD_RULES)],
            'carry_forward_note' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => $creating ? ['required', 'array', 'min:1'] : ['sometimes', 'array', 'min:1'],
        ];

        return array_merge($rules, $this->itemFields());
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view budgets.', 403);
        }

        $validated = $request->validate([
            'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'status' => ['nullable', Rule::in(AccountingBudget::STATUSES)],
            'department_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingBudget::where('tenant_id', $request->user()->tenant_id)
            ->with([
                'department:id,name_en,name_bn',
                'items.account:id,code,name_en,account_group',
                'items.allocations',
            ])
            ->withCount(['items', 'revisions', 'exceptions']);

        if (isset($validated['fiscal_year'])) {
            $query->where('fiscal_year', $validated['fiscal_year']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['department_id'])) {
            $query->where('department_id', $validated['department_id']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', '%'.$search.'%')
                    ->orWhere('department_name', 'like', '%'.$search.'%')
                    ->orWhere('cost_center', 'like', '%'.$search.'%');
            });
        }

        $budgets = $query->orderByDesc('fiscal_year')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $budgets]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create budgets.', 403);
        }

        $validated = $request->validate($this->budgetRules(true));

        try {
            $budget = $this->budgets->createBudget($request->user()->tenant_id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget created successfully.',
            'data' => $budget,
        ], 201);
    }

    public function summary(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view budget summary.', 403);
        }

        $validated = $request->validate([
            'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $summary = $this->budgets->summary(
            $request->user()->tenant_id,
            isset($validated['fiscal_year']) ? (int) $validated['fiscal_year'] : null
        );

        return response()->json(['status' => 'success', 'data' => $summary]);
    }

    public function calendar(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the budget calendar.', 403);
        }

        $validated = $request->validate([
            'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'department_id' => ['nullable', 'uuid'],
        ]);
        $year = (int) ($validated['fiscal_year'] ?? now()->year);

        $calendar = $this->budgets->monthlyCalendar(
            $request->user()->tenant_id,
            $year,
            $validated['department_id'] ?? null
        );

        return response()->json(['status' => 'success', 'data' => $calendar]);
    }

    public function budgetVsActual(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view budget vs actual.', 403);
        }

        $validated = $request->validate([
            'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'budget_id' => ['nullable', 'uuid'],
            'department_id' => ['nullable', 'uuid'],
            'account_id' => ['nullable', 'uuid'],
        ]);

        $report = $this->budgets->budgetVsActual($request->user()->tenant_id, $validated);

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function checkAlerts(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to check budget alerts.', 403);
        }

        $validated = $request->validate([
            'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $result = $this->budgets->checkBudgetAlerts(
            $request->user()->tenant_id,
            (int) ($validated['fiscal_year'] ?? now()->year),
            (int) ($validated['month'] ?? now()->month)
        );

        return response()->json(['status' => 'success', 'data' => $result]);
    }

    public function revisions(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view budget revisions.', 403);
        }

        $validated = $request->validate([
            'budget_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in([
                AccountingBudgetRevision::STATUS_PENDING,
                AccountingBudgetRevision::STATUS_APPROVED,
                AccountingBudgetRevision::STATUS_REJECTED,
            ])],
        ]);

        $revisions = $this->budgets->listRevisions(
            $request->user()->tenant_id,
            $validated['budget_id'] ?? null,
            $validated['status'] ?? null
        );

        return response()->json(['status' => 'success', 'data' => $revisions]);
    }

    public function exceptions(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view budget exceptions.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in([
                AccountingBudgetException::STATUS_PENDING,
                AccountingBudgetException::STATUS_APPROVED,
                AccountingBudgetException::STATUS_REJECTED,
            ])],
            'budget_id' => ['nullable', 'uuid'],
            'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingBudgetException::where('tenant_id', $request->user()->tenant_id)
            ->with(['budget:id,title,fiscal_year,status,department_name', 'account:id,code,name_en', 'expense:id,expense_number,amount,status']);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['budget_id'])) {
            $query->where('budget_id', $validated['budget_id']);
        }
        if (isset($validated['fiscal_year'])) {
            $query->where('fiscal_year', $validated['fiscal_year']);
        }

        $exceptions = $query->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $exceptions]);
    }

    public function show(Request $request, AccountingBudget $budget): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view budgets.', 403);
        }
        $this->ensureAccountingTenant($request, $budget->tenant_id);

        return response()->json(['status' => 'success', 'data' => $this->budgets->loadBudget($budget)]);
    }

    public function update(Request $request, AccountingBudget $budget): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update budgets.', 403);
        }
        $this->ensureAccountingTenant($request, $budget->tenant_id);

        $validated = $request->validate($this->budgetRules(false));

        try {
            $updated = $this->budgets->updateBudget($budget, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget updated successfully.',
            'data' => $updated,
        ]);
    }

    public function destroy(Request $request, AccountingBudget $budget): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to delete budgets.', 403);
        }
        $this->ensureAccountingTenant($request, $budget->tenant_id);

        try {
            $this->budgets->deleteBudget($budget);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget deleted successfully.',
        ]);
    }

    public function consolidate(Request $request, AccountingBudget $budget): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to consolidate budgets.', 403);
        }
        $this->ensureAccountingTenant($request, $budget->tenant_id);

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->budgets->consolidateBudget($budget, $request->user()->id, $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget consolidated successfully.',
            'data' => $updated,
        ]);
    }

    public function approve(Request $request, AccountingBudget $budget): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can approve budgets.', 403);
        }
        $this->ensureAccountingTenant($request, $budget->tenant_id);

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->budgets->approveBudget($budget, $request->user()->id, $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget approved and locked successfully.',
            'data' => $updated,
        ]);
    }

    public function reject(Request $request, AccountingBudget $budget): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can reject budgets.', 403);
        }
        $this->ensureAccountingTenant($request, $budget->tenant_id);

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->budgets->rejectBudget($budget, $request->user()->id, $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget rejected.',
            'data' => $updated,
        ]);
    }

    public function snapshot(Request $request, AccountingBudget $budget): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the budget snapshot.', 403);
        }
        $this->ensureAccountingTenant($request, $budget->tenant_id);

        return response()->json(['status' => 'success', 'data' => $this->budgets->snapshotBudget($budget)]);
    }

    public function budgetCalendar(Request $request, AccountingBudget $budget): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the budget calendar.', 403);
        }
        $this->ensureAccountingTenant($request, $budget->tenant_id);

        return response()->json(['status' => 'success', 'data' => $this->budgets->budgetCalendar($budget)]);
    }

    public function requestRevision(Request $request, AccountingBudget $budget): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to request a budget revision.', 403);
        }
        $this->ensureAccountingTenant($request, $budget->tenant_id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'changes' => ['required', 'array', 'min:1'],
            'changes.*.budget_item_id' => ['required', 'uuid'],
            'changes.*.annual_amount' => ['nullable', 'numeric', 'min:0'],
            'changes.*.allocation_method' => ['nullable', Rule::in(AccountingBudgetItem::ALLOCATION_METHODS)],
            'changes.*.seasonal_weights' => ['nullable', 'array'],
            'changes.*.seasonal_weights.*' => ['numeric', 'min:0'],
            'changes.*.manual_allocations' => ['nullable', 'array'],
            'changes.*.manual_allocations.*' => ['numeric', 'min:0'],
            'changes.*.notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $revision = $this->budgets->requestRevision($budget, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget revision requested successfully.',
            'data' => $revision,
        ], 201);
    }

    public function approveRevision(Request $request, AccountingBudgetRevision $revision): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can approve budget revisions.', 403);
        }
        $this->ensureAccountingTenant($request, $revision->tenant_id);

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->budgets->approveRevision($revision, $request->user()->id, $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget revision approved successfully.',
            'data' => $updated,
        ]);
    }

    public function rejectRevision(Request $request, AccountingBudgetRevision $revision): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can reject budget revisions.', 403);
        }
        $this->ensureAccountingTenant($request, $revision->tenant_id);

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->budgets->rejectRevision($revision, $request->user()->id, $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget revision rejected.',
            'data' => $updated,
        ]);
    }

    public function storeException(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to request budget exceptions.', 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'amount' => ['required', 'numeric', 'min:0'],
            'budget_id' => ['nullable', 'uuid'],
            'account_id' => ['nullable', 'uuid'],
            'expense_id' => ['nullable', 'uuid'],
            'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'document_path' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $exception = $this->budgets->requestException($request->user()->tenant_id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget exception requested successfully.',
            'data' => $exception,
        ], 201);
    }

    public function approveException(Request $request, AccountingBudgetException $exception): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can approve budget exceptions.', 403);
        }
        $this->ensureAccountingTenant($request, $exception->tenant_id);

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->budgets->approveException($exception, $request->user()->id, $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget exception approved successfully.',
            'data' => $updated,
        ]);
    }

    public function rejectException(Request $request, AccountingBudgetException $exception): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can reject budget exceptions.', 403);
        }
        $this->ensureAccountingTenant($request, $exception->tenant_id);

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->budgets->rejectException($exception, $request->user()->id, $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget exception rejected.',
            'data' => $updated,
        ]);
    }
}
