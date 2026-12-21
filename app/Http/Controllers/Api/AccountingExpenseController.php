<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingExpense;
use App\Models\AccountingRecurringExpense;
use App\Models\AccountingWarrantyClaim;
use App\Services\Accounting\AccountingExpenseService;
use Carbon\Carbon;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Expense management: salary auto-posting, utility bills & trend, maintenance, approval workflow, petty cash, recurring expenses, warranty claims and expense reports.', weight: 98)]
class AccountingExpenseController extends Controller
{
    use InteractsWithAccounting;

    private const PAYMENT_METHODS = ['cash', 'cheque', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'card'];

    public function __construct(
        protected AccountingExpenseService $expenses
    ) {
    }

    // ── Expenses ────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view expenses.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'expense_type' => ['nullable', Rule::in(AccountingExpense::TYPES)],
            'status' => ['nullable', Rule::in(AccountingExpense::STATUSES)],
            'category' => ['nullable', 'string', 'max:80'],
            'vendor_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingExpense::where('tenant_id', $tenant->id)
            ->with([
                'vendor:id,code,name',
                'account:id,code,name_en',
                'liabilityAccount:id,code,name_en',
                'approvalLevel:id,level_order,min_amount,max_amount,approver_role,approver_user_id,sla_days',
                'approver:id,name_bn,name_en',
                'creator:id,name_bn,name_en',
            ]);

        if ($validated['expense_type'] ?? null) {
            $query->where('expense_type', $validated['expense_type']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['category'] ?? null) {
            $query->where('category', $validated['category']);
        }
        if ($validated['vendor_id'] ?? null) {
            $query->where('vendor_id', $validated['vendor_id']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('expense_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('expense_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('expense_number', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%')
                    ->orWhere('provider_name', 'like', '%'.$search.'%')
                    ->orWhere('vendor_name', 'like', '%'.$search.'%')
                    ->orWhere('reference_number', 'like', '%'.$search.'%');
            });
        }

        $expenses = $query
            ->orderByDesc('expense_date')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $expenses,
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view expense reports.', 403);
        }

        $tenant = $request->user()->tenant;

        $filters = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'expense_type' => ['nullable', Rule::in(AccountingExpense::TYPES)],
            'status' => ['nullable', Rule::in(AccountingExpense::STATUSES)],
            'category' => ['nullable', 'string', 'max:80'],
            'vendor_id' => ['nullable', 'uuid'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->expenseSummary($tenant->id, array_filter($filters, fn ($v) => $v !== null && $v !== '')),
        ]);
    }

    public function show(Request $request, AccountingExpense $expense): JsonResponse
    {
        $this->ensureAccountingTenant($request, $expense->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view this expense.', 403);
        }

        $expense->load([
            'vendor:id,code,name,vendor_type,phone,email',
            'account:id,code,name_en,account_group',
            'liabilityAccount:id,code,name_en,account_group',
            'approvalLevel:id,level_order,min_amount,max_amount,approver_role,approver_user_id,sla_days',
            'approver:id,name_bn,name_en,phone,email',
            'recurringExpense:id,name,frequency,amount_type,amount',
            'pettyCashFund:id,name,imprest_amount,current_balance',
            'voucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
            'voucher.entries.account:id,code,name_en',
            'paymentVoucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
            'paymentVoucher.entries.account:id,code,name_en',
            'creator:id,name_bn,name_en',
            'approverUser:id,name_bn,name_en',
            'paidBy:id,name_bn,name_en',
            'approvals.byUser:id,name_bn,name_en',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $expense,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to record expenses.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'expense_type' => ['required', Rule::in(AccountingExpense::TYPES)],
            'category' => ['nullable', 'string', 'max:80'],
            'maintenance_type' => ['nullable', Rule::in(AccountingExpense::MAINTENANCE_TYPES)],
            'expense_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'description' => ['nullable', 'string', 'max:2000'],
            'payment_method' => ['nullable', Rule::in(self::PAYMENT_METHODS)],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'invoice_path' => ['nullable', 'string', 'max:500'],
            'provider_name' => ['nullable', 'string', 'max:200'],
            'bill_month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'units_consumed' => ['nullable', 'numeric', 'min:0'],
            'cost_center' => ['nullable', 'string', 'max:150'],
            'vendor_id' => ['nullable', 'uuid'],
            'vendor_name' => ['nullable', 'string', 'max:200'],
            'account_id' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $expense = $this->expenses->createExpense($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense submitted for approval.',
            'data' => $expense,
        ], 201);
    }

    public function update(Request $request, AccountingExpense $expense): JsonResponse
    {
        $this->ensureAccountingTenant($request, $expense->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update this expense.', 403);
        }

        $validated = $request->validate([
            'expense_type' => ['sometimes', 'required', Rule::in(AccountingExpense::TYPES)],
            'category' => ['sometimes', 'nullable', 'string', 'max:80'],
            'maintenance_type' => ['sometimes', 'nullable', Rule::in(AccountingExpense::MAINTENANCE_TYPES)],
            'expense_date' => ['sometimes', 'nullable', 'date'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'amount' => ['sometimes', 'required', 'numeric', 'min:0.01'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'payment_method' => ['sometimes', 'nullable', Rule::in(self::PAYMENT_METHODS)],
            'reference_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'invoice_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'provider_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'bill_month' => ['sometimes', 'nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'units_consumed' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'cost_center' => ['sometimes', 'nullable', 'string', 'max:150'],
            'vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'vendor_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'account_id' => ['sometimes', 'nullable', 'uuid'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->expenses->updateExpense($expense, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense updated.',
            'data' => $updated,
        ]);
    }

    public function submit(Request $request, AccountingExpense $expense): JsonResponse
    {
        $this->ensureAccountingTenant($request, $expense->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to submit this expense.', 403);
        }

        try {
            $updated = $this->expenses->submitExpense($expense, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense resubmitted for approval.',
            'data' => $updated,
        ]);
    }

    public function approve(Request $request, AccountingExpense $expense): JsonResponse
    {
        $this->ensureAccountingTenant($request, $expense->tenant_id);

        if (! $this->expenses->canApproveExpense($request->user(), $expense)) {
            return $this->accountingError('You are not allowed to approve this expense.', 403);
        }

        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $updated = $this->expenses->approveExpense($expense, $request->user()->id, $validated['remarks'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense approved and posted to the ledger.',
            'data' => $updated,
        ]);
    }

    public function reject(Request $request, AccountingExpense $expense): JsonResponse
    {
        $this->ensureAccountingTenant($request, $expense->tenant_id);

        if (! $this->expenses->canApproveExpense($request->user(), $expense)) {
            return $this->accountingError('You are not allowed to reject this expense.', 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $updated = $this->expenses->rejectExpense($expense, $request->user()->id, $validated['reason']);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense rejected.',
            'data' => $updated,
        ]);
    }

    public function sendBack(Request $request, AccountingExpense $expense): JsonResponse
    {
        $this->ensureAccountingTenant($request, $expense->tenant_id);

        if (! $this->expenses->canApproveExpense($request->user(), $expense)) {
            return $this->accountingError('You are not allowed to send back this expense.', 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $updated = $this->expenses->sendBackExpense($expense, $request->user()->id, $validated['reason']);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense sent back for revision.',
            'data' => $updated,
        ]);
    }

    public function pay(Request $request, AccountingExpense $expense): JsonResponse
    {
        $this->ensureAccountingTenant($request, $expense->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to pay this expense.', 403);
        }

        $validated = $request->validate([
            'payment_method' => ['required', Rule::in(self::PAYMENT_METHODS)],
            'payment_date' => ['nullable', 'date'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->expenses->payExpense($expense, $request->user()->id, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Expense paid.',
            'data' => $updated,
        ]);
    }

    public function checkSlaOverdue(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to run SLA checks.', 403);
        }

        $tenant = $request->user()->tenant;
        $result = $this->expenses->notifyExpenseApprovalOverdue($tenant->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Expense approval SLA check completed.',
            'data' => $result,
        ]);
    }

    // ── Reports ─────────────────────────────────────────────────────

    public function utilityTrend(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view utility reports.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'category' => ['nullable', Rule::in(AccountingExpense::UTILITY_CATEGORIES)],
            'months' => ['nullable', 'integer', 'min:1', 'max:24'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->utilityTrend(
                $tenant->id,
                $validated['category'] ?? null,
                (int) ($validated['months'] ?? 6)
            ),
        ]);
    }

    public function salaryAllocation(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view salary allocation reports.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->salaryAllocationReport(
                $tenant->id,
                $validated['date_from'] ?? null,
                $validated['date_to'] ?? null
            ),
        ]);
    }

    // ── Approval Levels ─────────────────────────────────────────────

    public function indexApprovalLevels(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view approval levels.', 403);
        }

        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->listApprovalLevels($tenant->id),
        ]);
    }

    public function syncApprovalLevels(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to configure approval levels.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'levels' => ['required', 'array', 'min:1'],
            'levels.*.level_order' => ['nullable', 'integer', 'min:1'],
            'levels.*.min_amount' => ['required', 'numeric', 'min:0'],
            'levels.*.max_amount' => ['nullable', 'numeric', 'min:0'],
            'levels.*.approver_role' => ['nullable', 'string', 'max:50'],
            'levels.*.approver_user_id' => ['nullable', 'uuid'],
            'levels.*.sla_days' => ['nullable', 'integer', 'min:1', 'max:60'],
            'levels.*.is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $levels = $this->expenses->syncApprovalLevels($tenant->id, $validated['levels']);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Approval levels updated.',
            'data' => $levels,
        ]);
    }

    // ── Warranty Claims ─────────────────────────────────────────────

    public function indexWarrantyClaims(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view warranty claims.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(AccountingWarrantyClaim::STATUSES)],
            'vendor_id' => ['nullable', 'uuid'],
            'expense_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingWarrantyClaim::where('tenant_id', $tenant->id)
            ->with([
                'expense:id,expense_number,expense_type,category,amount,expense_date',
                'vendor:id,code,name,phone,email',
                'creator:id,name_bn,name_en',
            ]);

        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['vendor_id'] ?? null) {
            $query->where('vendor_id', $validated['vendor_id']);
        }
        if ($validated['expense_id'] ?? null) {
            $query->where('expense_id', $validated['expense_id']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('item_name', 'like', '%'.$search.'%')
                    ->orWhere('issue_description', 'like', '%'.$search.'%');
            });
        }

        $claims = $query->orderByDesc('claim_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $claims,
        ]);
    }

    public function storeWarrantyClaim(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to record warranty claims.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'expense_id' => ['nullable', 'uuid'],
            'vendor_id' => ['nullable', 'uuid'],
            'item_name' => ['required', 'string', 'max:200'],
            'issue_description' => ['required', 'string', 'max:2000'],
            'claim_date' => ['required', 'date'],
            'warranty_expiry_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(AccountingWarrantyClaim::STATUSES)],
            'resolution_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $claim = $this->expenses->createWarrantyClaim($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Warranty claim recorded.',
            'data' => $claim,
        ], 201);
    }

    public function updateWarrantyClaim(Request $request, AccountingWarrantyClaim $claim): JsonResponse
    {
        $this->ensureAccountingTenant($request, $claim->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update warranty claims.', 403);
        }

        $validated = $request->validate([
            'expense_id' => ['sometimes', 'nullable', 'uuid'],
            'vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'item_name' => ['sometimes', 'required', 'string', 'max:200'],
            'issue_description' => ['sometimes', 'required', 'string', 'max:2000'],
            'claim_date' => ['sometimes', 'required', 'date'],
            'warranty_expiry_date' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'required', Rule::in(AccountingWarrantyClaim::STATUSES)],
            'resolution_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->expenses->updateWarrantyClaim($claim, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Warranty claim updated.',
            'data' => $updated,
        ]);
    }

    public function deleteWarrantyClaim(Request $request, AccountingWarrantyClaim $claim): JsonResponse
    {
        $this->ensureAccountingTenant($request, $claim->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to delete warranty claims.', 403);
        }

        $this->expenses->deleteWarrantyClaim($claim);

        return response()->json([
            'status' => 'success',
            'message' => 'Warranty claim deleted.',
        ]);
    }

    // ── Recurring Expenses ──────────────────────────────────────────

    public function indexRecurring(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view recurring expenses.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'is_active' => ['nullable', 'boolean'],
            'expense_type' => ['nullable', Rule::in(AccountingExpense::TYPES)],
            'frequency' => ['nullable', Rule::in(AccountingRecurringExpense::FREQUENCIES)],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingRecurringExpense::where('tenant_id', $tenant->id)
            ->with(['vendor:id,code,name', 'account:id,code,name_en', 'creator:id,name_bn,name_en'])
            ->withCount('expenses');

        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $query->where('is_active', (bool) $validated['is_active']);
        }
        if ($validated['expense_type'] ?? null) {
            $query->where('expense_type', $validated['expense_type']);
        }
        if ($validated['frequency'] ?? null) {
            $query->where('frequency', $validated['frequency']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%')
                    ->orWhere('category', 'like', '%'.$search.'%');
            });
        }

        $recurring = $query->orderBy('next_run_date')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $recurring,
        ]);
    }

    public function storeRecurring(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create recurring expenses.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:200'],
            'expense_type' => ['required', Rule::in(AccountingExpense::TYPES)],
            'category' => ['nullable', 'string', 'max:80'],
            'vendor_id' => ['nullable', 'uuid'],
            'account_id' => ['nullable', 'uuid'],
            'amount_type' => ['nullable', Rule::in(AccountingRecurringExpense::AMOUNT_TYPES)],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'frequency' => ['nullable', Rule::in(AccountingRecurringExpense::FREQUENCIES)],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'auto_post' => ['nullable', 'boolean'],
            'approval_required' => ['nullable', 'boolean'],
            'payment_method' => ['nullable', Rule::in(self::PAYMENT_METHODS)],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $recurring = $this->expenses->createRecurringExpense($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Recurring expense created.',
            'data' => $recurring,
        ], 201);
    }

    public function updateRecurring(Request $request, AccountingRecurringExpense $recurring): JsonResponse
    {
        $this->ensureAccountingTenant($request, $recurring->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update recurring expenses.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'expense_type' => ['sometimes', 'required', Rule::in(AccountingExpense::TYPES)],
            'category' => ['sometimes', 'nullable', 'string', 'max:80'],
            'vendor_id' => ['sometimes', 'nullable', 'uuid'],
            'account_id' => ['sometimes', 'nullable', 'uuid'],
            'amount_type' => ['sometimes', 'nullable', Rule::in(AccountingRecurringExpense::AMOUNT_TYPES)],
            'amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'frequency' => ['sometimes', 'nullable', Rule::in(AccountingRecurringExpense::FREQUENCIES)],
            'start_date' => ['sometimes', 'required', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'auto_post' => ['sometimes', 'boolean'],
            'approval_required' => ['sometimes', 'boolean'],
            'payment_method' => ['sometimes', 'nullable', Rule::in(self::PAYMENT_METHODS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $updated = $this->expenses->updateRecurringExpense($recurring, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Recurring expense updated.',
            'data' => $updated,
        ]);
    }

    public function deleteRecurring(Request $request, AccountingRecurringExpense $recurring): JsonResponse
    {
        $this->ensureAccountingTenant($request, $recurring->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to delete recurring expenses.', 403);
        }

        $this->expenses->deleteRecurringExpense($recurring);

        return response()->json([
            'status' => 'success',
            'message' => 'Recurring expense deleted.',
        ]);
    }

    public function processRecurring(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to process recurring expenses.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'as_of_date' => ['nullable', 'date'],
        ]);

        $asOf = ! empty($validated['as_of_date']) ? Carbon::parse($validated['as_of_date']) : null;
        $result = $this->expenses->processRecurring($tenant->id, $asOf);

        return response()->json([
            'status' => 'success',
            'message' => 'Recurring expense processing completed.',
            'data' => $result,
        ]);
    }

    public function recurringCalendar(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the recurring expense calendar.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->recurringCalendar($tenant->id, (int) $validated['year'], (int) $validated['month']),
        ]);
    }

    public function upcomingRecurring(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view upcoming recurring expenses.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->expenses->upcomingRecurringExpenses($tenant->id, (int) ($validated['days'] ?? 30)),
        ]);
    }
}
