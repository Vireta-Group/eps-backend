<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingExpense;
use App\Models\AccountingPettyCashFund;
use App\Models\AccountingPettyCashReconciliation;
use App\Models\AccountingPettyCashReplenishment;
use App\Models\AccountingPettyCashRequest;
use App\Models\AccountingPettyCashVoucher;
use App\Models\User;
use App\Services\Accounting\AccountingPettyCashService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Petty cash management: imprest fund setup and custodian, fund requests, approval and issue, petty cash vouchers with expense & ledger posting, replenishment and reconciliation.', weight: 100)]
class AccountingPettyCashController extends Controller
{
    use InteractsWithAccounting;

    private const PAYMENT_METHODS = ['cash', 'cheque', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'card'];

    private const VOUCHER_EXPENSE_TYPES = ['petty_cash', 'administrative', 'academic', 'maintenance', 'utility', 'other'];

    public function __construct(
        protected AccountingPettyCashService $pettyCash
    ) {
    }

    private function canActOnRequest(User $user, AccountingPettyCashRequest $pettyRequest): bool
    {
        if ($this->isAccountingAdmin($user)) {
            return true;
        }

        if ($pettyRequest->approver_id) {
            return $pettyRequest->approver_id === $user->id;
        }

        return $this->canManageAccounting($user);
    }

    // ── Funds ───────────────────────────────────────────────────────

    public function indexFunds(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view petty cash funds.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(AccountingPettyCashFund::STATUSES)],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingPettyCashFund::where('tenant_id', $tenant->id)
            ->with([
                'custodian:id,name_bn,name_en,phone',
                'account:id,code,name_en',
                'openingVoucher:id,voucher_number,voucher_date,status',
            ]);

        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('notes', 'like', '%'.$search.'%');
            });
        }

        $funds = $query->orderByDesc('status')->orderBy('name')->paginate($validated['per_page'] ?? 25);

        $fundTotals = AccountingPettyCashFund::where('tenant_id', $tenant->id)
            ->selectRaw('COALESCE(SUM(imprest_amount), 0) as total_imprest, COALESCE(SUM(current_balance), 0) as total_balance')
            ->first();

        return response()->json([
            'status' => 'success',
            'data' => $funds,
            'summary' => [
                'total_imprest' => round((float) ($fundTotals->total_imprest ?? 0), 2),
                'total_balance' => round((float) ($fundTotals->total_balance ?? 0), 2),
                'total_spent' => round(max((float) ($fundTotals->total_imprest ?? 0) - (float) ($fundTotals->total_balance ?? 0), 0), 2),
            ],
        ]);
    }

    public function storeFund(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to create petty cash funds.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:150'],
            'custodian_id' => ['nullable', 'uuid'],
            'account_id' => ['nullable', 'uuid'],
            'imprest_amount' => ['required', 'numeric', 'min:0.01'],
            'replenishment_limit' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', Rule::in(self::PAYMENT_METHODS)],
            'opening_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $fund = $this->pettyCash->createFund($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash fund created.',
            'data' => $fund,
        ], 201);
    }

    public function showFund(Request $request, AccountingPettyCashFund $fund): JsonResponse
    {
        $this->ensureAccountingTenant($request, $fund->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view this petty cash fund.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->pettyCash->fundDetails($fund),
        ]);
    }

    public function updateFund(Request $request, AccountingPettyCashFund $fund): JsonResponse
    {
        $this->ensureAccountingTenant($request, $fund->tenant_id);

        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to update petty cash funds.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'custodian_id' => ['sometimes', 'nullable', 'uuid'],
            'replenishment_limit' => ['sometimes', 'numeric', 'min:0'],
            'status' => ['sometimes', Rule::in(AccountingPettyCashFund::STATUSES)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->pettyCash->updateFund($fund, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash fund updated.',
            'data' => $updated,
        ]);
    }

    // ── Requests ────────────────────────────────────────────────────

    public function indexRequests(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view petty cash requests.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'fund_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(AccountingPettyCashRequest::STATUSES)],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingPettyCashRequest::where('tenant_id', $tenant->id)
            ->with([
                'fund:id,name,imprest_amount,current_balance,status',
                'approver:id,name_bn,name_en',
                'approvedBy:id,name_bn,name_en',
            ]);

        if ($validated['fund_id'] ?? null) {
            $query->where('fund_id', $validated['fund_id']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('request_number', 'like', '%'.$search.'%')
                    ->orWhere('purpose', 'like', '%'.$search.'%');
            });
        }

        $requests = $query->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $requests,
        ]);
    }

    public function storeRequest(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create petty cash requests.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'fund_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'purpose' => ['required', 'string', 'max:2000'],
            'approver_id' => ['nullable', 'uuid'],
        ]);

        try {
            $pettyRequest = $this->pettyCash->createRequest($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash request submitted for approval.',
            'data' => $pettyRequest,
        ], 201);
    }

    public function approveRequest(Request $request, AccountingPettyCashRequest $pettyRequest): JsonResponse
    {
        $this->ensureAccountingTenant($request, $pettyRequest->tenant_id);

        if (! $this->canActOnRequest($request->user(), $pettyRequest)) {
            return $this->accountingError('You are not allowed to approve this petty cash request.', 403);
        }

        try {
            $approved = $this->pettyCash->approveRequest($pettyRequest, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash request approved.',
            'data' => $approved,
        ]);
    }

    public function issueRequest(Request $request, AccountingPettyCashRequest $pettyRequest): JsonResponse
    {
        $this->ensureAccountingTenant($request, $pettyRequest->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to issue petty cash.', 403);
        }

        try {
            $issued = $this->pettyCash->issueRequest($pettyRequest, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash issued and fund balance updated.',
            'data' => $issued,
        ]);
    }

    public function rejectRequest(Request $request, AccountingPettyCashRequest $pettyRequest): JsonResponse
    {
        $this->ensureAccountingTenant($request, $pettyRequest->tenant_id);

        if (! $this->canActOnRequest($request->user(), $pettyRequest)) {
            return $this->accountingError('You are not allowed to reject this petty cash request.', 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $rejected = $this->pettyCash->rejectRequest($pettyRequest, $request->user()->id, $validated['reason'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash request rejected.',
            'data' => $rejected,
        ]);
    }

    // ── Vouchers ────────────────────────────────────────────────────

    public function indexVouchers(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view petty cash vouchers.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'fund_id' => ['nullable', 'uuid'],
            'request_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingPettyCashVoucher::where('tenant_id', $tenant->id)
            ->with([
                'fund:id,name,imprest_amount,current_balance,status',
                'request:id,request_number,amount,purpose,status,issued_at',
                'expense:id,expense_number,expense_type,category,amount,status,expense_date',
                'expenseAccount:id,code,name_en',
                'voucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
            ]);

        if ($validated['fund_id'] ?? null) {
            $query->where('fund_id', $validated['fund_id']);
        }
        if ($validated['request_id'] ?? null) {
            $query->where('request_id', $validated['request_id']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('voucher_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('voucher_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('voucher_number', 'like', '%'.$search.'%')
                    ->orWhere('purpose', 'like', '%'.$search.'%');
            });
        }

        $vouchers = $query->orderByDesc('voucher_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $vouchers,
        ]);
    }

    public function storeVoucher(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to submit petty cash vouchers.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'fund_id' => ['required', 'uuid'],
            'request_id' => ['nullable', 'uuid'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'voucher_date' => ['nullable', 'date'],
            'purpose' => ['required', 'string', 'max:2000'],
            'receipt_path' => ['nullable', 'string', 'max:500'],
            'expense_account_id' => ['nullable', 'uuid'],
            'expense_type' => ['nullable', Rule::in(self::VOUCHER_EXPENSE_TYPES)],
            'category' => ['nullable', 'string', 'max:80'],
            'maintenance_type' => ['nullable', Rule::in(AccountingExpense::MAINTENANCE_TYPES)],
        ]);

        try {
            $voucher = $this->pettyCash->submitVoucher($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash voucher submitted and posted.',
            'data' => $voucher,
        ], 201);
    }

    // ── Replenishments ──────────────────────────────────────────────

    public function indexReplenishments(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view petty cash replenishments.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'fund_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in([
                AccountingPettyCashReplenishment::STATUS_PENDING,
                AccountingPettyCashReplenishment::STATUS_APPROVED,
                AccountingPettyCashReplenishment::STATUS_REJECTED,
            ])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingPettyCashReplenishment::where('tenant_id', $tenant->id)
            ->with([
                'fund:id,name,imprest_amount,current_balance,status',
                'approver:id,name_bn,name_en',
                'voucher:id,voucher_number,voucher_type,voucher_date,status,total_debit,total_credit',
            ]);

        if ($validated['fund_id'] ?? null) {
            $query->where('fund_id', $validated['fund_id']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('request_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('request_date', '<=', $validated['date_to']);
        }

        $replenishments = $query->orderByDesc('request_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $replenishments,
        ]);
    }

    public function storeReplenishment(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to request petty cash replenishment.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'fund_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'request_date' => ['nullable', 'date'],
            'payment_method' => ['nullable', Rule::in(self::PAYMENT_METHODS)],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $replenishment = $this->pettyCash->createReplenishment($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash replenishment requested.',
            'data' => $replenishment,
        ], 201);
    }

    public function approveReplenishment(Request $request, AccountingPettyCashReplenishment $replenishment): JsonResponse
    {
        $this->ensureAccountingTenant($request, $replenishment->tenant_id);

        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to approve petty cash replenishments.', 403);
        }

        try {
            $approved = $this->pettyCash->approveReplenishment($replenishment, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash replenishment approved and posted.',
            'data' => $approved,
        ]);
    }

    public function rejectReplenishment(Request $request, AccountingPettyCashReplenishment $replenishment): JsonResponse
    {
        $this->ensureAccountingTenant($request, $replenishment->tenant_id);

        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to reject petty cash replenishments.', 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $rejected = $this->pettyCash->rejectReplenishment($replenishment, $request->user()->id, $validated['reason']);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Petty cash replenishment rejected.',
            'data' => $rejected,
        ]);
    }

    // ── Reconciliations ─────────────────────────────────────────────

    public function indexReconciliations(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view petty cash reconciliations.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'fund_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingPettyCashReconciliation::where('tenant_id', $tenant->id)
            ->with(['fund:id,name,imprest_amount,current_balance,status']);

        if ($validated['fund_id'] ?? null) {
            $query->where('fund_id', $validated['fund_id']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('reconciliation_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('reconciliation_date', '<=', $validated['date_to']);
        }

        $reconciliations = $query->orderByDesc('reconciliation_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $reconciliations,
        ]);
    }

    public function storeReconciliation(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to reconcile petty cash.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'fund_id' => ['required', 'uuid'],
            'physical_cash' => ['required', 'numeric', 'min:0'],
            'reconciliation_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $reconciliation = $this->pettyCash->reconcile($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        $hasDiscrepancy = abs((float) $reconciliation->discrepancy) > 0.004;

        return response()->json([
            'status' => 'success',
            'message' => $hasDiscrepancy
                ? 'Petty cash reconciled. Discrepancy detected and alert raised.'
                : 'Petty cash reconciled. No discrepancy found.',
            'data' => $reconciliation,
        ], 201);
    }
}
