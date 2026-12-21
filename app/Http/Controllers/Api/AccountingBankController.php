<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingBankAccount;
use App\Models\AccountingBankReconciliation;
use App\Models\AccountingBankReconciliationItem;
use App\Models\AccountingBankStatement;
use App\Models\AccountingBankStatementLine;
use App\Models\AccountingBankTransaction;
use App\Services\Accounting\AccountingBankService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Bank management: multiple bank/mobile accounts with GL codes, bank transactions and approvals, bank statement import and auto matching, monthly bank reconciliation and reports.', weight: 102)]
class AccountingBankController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingBankService $banks
    ) {
    }

    // ── Bank accounts ──────────────────────────────────────────────

    public function dashboard(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the bank dashboard.', 403);
        }

        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => $this->banks->dashboard($tenant->id),
        ]);
    }

    public function indexBankAccounts(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view bank accounts.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(AccountingBankAccount::STATUSES)],
            'account_kind' => ['nullable', Rule::in(AccountingBankAccount::KINDS)],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingBankAccount::where('tenant_id', $tenant->id)
            ->with(['account:id,code,name_en,account_type,status', 'creator:id,name_en,name_bn']);

        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['account_kind'] ?? null) {
            $query->where('account_kind', $validated['account_kind']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('bank_name', 'like', '%'.$search.'%')
                    ->orWhere('account_number', 'like', '%'.$search.'%')
                    ->orWhere('account_name', 'like', '%'.$search.'%')
                    ->orWhere('branch_name', 'like', '%'.$search.'%');
            });
        }

        $banks = $query->orderBy('account_kind')->orderBy('bank_name')->paginate($validated['per_page'] ?? 25);
        foreach ($banks->items() as $bank) {
            $bank->current_balance = $this->banks->computeBalance($bank);
        }

        return response()->json([
            'status' => 'success',
            'data' => $banks,
        ]);
    }

    public function storeBankAccount(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to create bank accounts.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'account_id' => ['nullable', 'uuid'],
            'account_kind' => ['nullable', Rule::in(AccountingBankAccount::KINDS)],
            'bank_name' => ['required', 'string', 'max:150'],
            'branch_name' => ['nullable', 'string', 'max:150'],
            'account_number' => ['required', 'string', 'max:60'],
            'account_name' => ['nullable', 'string', 'max:150'],
            'account_type' => ['nullable', Rule::in(AccountingBankAccount::TYPES)],
            'routing_number' => ['nullable', 'string', 'max:30'],
            'swift_code' => ['nullable', 'string', 'max:30'],
            'mobile_provider' => ['nullable', Rule::in(AccountingBankAccount::MOBILE_PROVIDERS)],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
            'opening_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(AccountingBankAccount::STATUSES)],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $bank = $this->banks->createBankAccount($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank account created.',
            'data' => $bank,
        ], 201);
    }

    public function showBankAccount(Request $request, AccountingBankAccount $bankAccount): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view bank accounts.', 403);
        }

        $this->ensureAccountingTenant($request, $bankAccount->tenant_id);

        $bankAccount->load([
            'account:id,code,name_en,account_type,status',
            'creator:id,name_en,name_bn',
        ]);
        $bankAccount->current_balance = $this->banks->computeBalance($bankAccount);

        $recent = AccountingBankTransaction::where('tenant_id', $bankAccount->tenant_id)
            ->where(function ($q) use ($bankAccount) {
                $q->where('bank_account_id', $bankAccount->id)
                    ->orWhere(function ($qq) use ($bankAccount) {
                        $qq->where('transaction_type', AccountingBankTransaction::TYPE_BANK_TRANSFER)
                            ->where('transfer_bank_account_id', $bankAccount->id);
                    });
            })
            ->with([
                'bankAccount:id,bank_name,account_number,account_kind',
                'transferBankAccount:id,bank_name,account_number',
                'voucher:id,voucher_number,voucher_type,voucher_date,status',
            ])
            ->orderByDesc('txn_date')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'bank_account' => $bankAccount,
                'recent_transactions' => $recent,
            ],
        ]);
    }

    public function updateBankAccount(Request $request, AccountingBankAccount $bankAccount): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to update bank accounts.', 403);
        }

        $this->ensureAccountingTenant($request, $bankAccount->tenant_id);

        $validated = $request->validate([
            'account_id' => ['nullable', 'uuid'],
            'account_kind' => ['nullable', Rule::in(AccountingBankAccount::KINDS)],
            'bank_name' => ['sometimes', 'required', 'string', 'max:150'],
            'branch_name' => ['nullable', 'string', 'max:150'],
            'account_number' => ['sometimes', 'required', 'string', 'max:60'],
            'account_name' => ['nullable', 'string', 'max:150'],
            'account_type' => ['sometimes', Rule::in(AccountingBankAccount::TYPES)],
            'routing_number' => ['nullable', 'string', 'max:30'],
            'swift_code' => ['nullable', 'string', 'max:30'],
            'mobile_provider' => ['nullable', Rule::in(AccountingBankAccount::MOBILE_PROVIDERS)],
            'opening_balance' => ['nullable', 'numeric'],
            'status' => ['sometimes', Rule::in(AccountingBankAccount::STATUSES)],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $bank = $this->banks->updateBankAccount($bankAccount, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank account updated.',
            'data' => $bank,
        ]);
    }

    public function deleteBankAccount(Request $request, AccountingBankAccount $bankAccount): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to delete bank accounts.', 403);
        }

        $this->ensureAccountingTenant($request, $bankAccount->tenant_id);

        try {
            $this->banks->deleteBankAccount($bankAccount);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank account deleted.',
        ]);
    }

    // ── Bank transactions ──────────────────────────────────────────

    public function indexTransactions(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view bank transactions.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'transaction_type' => ['nullable', Rule::in(AccountingBankTransaction::TYPES)],
            'status' => ['nullable', Rule::in(AccountingBankTransaction::STATUSES)],
            'direction' => ['nullable', Rule::in(AccountingBankTransaction::DIRECTIONS)],
            'related_module' => ['nullable', 'string', 'max:60'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingBankTransaction::where('tenant_id', $tenant->id)
            ->with([
                'bankAccount:id,bank_name,account_number,account_kind',
                'transferBankAccount:id,bank_name,account_number',
                'counterAccount:id,code,name_en',
                'voucher:id,voucher_number,voucher_type,voucher_date,status',
                'creator:id,name_en,name_bn',
            ]);

        if ($validated['bank_account_id'] ?? null) {
            $bankId = $validated['bank_account_id'];
            $query->where(function ($q) use ($bankId) {
                $q->where('bank_account_id', $bankId)
                    ->orWhere('transfer_bank_account_id', $bankId);
            });
        }
        if ($validated['transaction_type'] ?? null) {
            $query->where('transaction_type', $validated['transaction_type']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['direction'] ?? null) {
            $query->where('direction', $validated['direction']);
        }
        if ($validated['related_module'] ?? null) {
            $query->where('related_module', $validated['related_module']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('txn_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('txn_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('narration', 'like', '%'.$search.'%')
                    ->orWhere('reference_number', 'like', '%'.$search.'%');
            });
        }

        $transactions = $query->orderByDesc('txn_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $transactions,
        ]);
    }

    public function storeTransaction(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create bank transactions.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['required', 'uuid'],
            'transaction_type' => ['required', Rule::in(AccountingBankTransaction::TYPES)],
            'txn_date' => ['nullable', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'counter_account_id' => ['nullable', 'uuid'],
            'transfer_bank_account_id' => ['nullable', 'uuid'],
            'narration' => ['required', 'string', 'max:2000'],
            'reference_number' => ['nullable', 'string', 'max:80'],
            'related_module' => ['nullable', 'string', 'max:60'],
            'document_path' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $transaction = $this->banks->createTransaction($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank transaction recorded as pending.',
            'data' => $transaction,
        ], 201);
    }

    public function showTransaction(Request $request, AccountingBankTransaction $transaction): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view bank transactions.', 403);
        }

        $this->ensureAccountingTenant($request, $transaction->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $transaction->load([
                'bankAccount:id,bank_name,account_number,account_kind,account_id',
                'transferBankAccount:id,bank_name,account_number,account_kind,account_id',
                'counterAccount:id,code,name_en,account_group',
                'voucher:id,voucher_number,voucher_type,voucher_date,status,total_debit,total_credit,narration',
                'reversalVoucher:id,voucher_number,voucher_type,voucher_date,status',
                'chequeIssue:id,cheque_number,payee_name,status',
                'chequeReceipt:id,cheque_number,payer_name,status',
                'reconciliation:id,period_month,status',
                'approver:id,name_en,name_bn',
                'reverser:id,name_en,name_bn',
                'creator:id,name_en,name_bn',
            ]),
        ]);
    }

    public function updateTransaction(Request $request, AccountingBankTransaction $transaction): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to edit bank transactions.', 403);
        }

        $this->ensureAccountingTenant($request, $transaction->tenant_id);

        $validated = $request->validate([
            'transaction_type' => ['sometimes', Rule::in(AccountingBankTransaction::TYPES)],
            'txn_date' => ['nullable', 'date'],
            'amount' => ['sometimes', 'numeric', 'gt:0'],
            'counter_account_id' => ['nullable', 'uuid'],
            'transfer_bank_account_id' => ['nullable', 'uuid'],
            'narration' => ['sometimes', 'required', 'string', 'max:2000'],
            'reference_number' => ['nullable', 'string', 'max:80'],
            'related_module' => ['nullable', 'string', 'max:60'],
            'document_path' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $transaction = $this->banks->updateTransaction($transaction, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank transaction updated.',
            'data' => $transaction,
        ]);
    }

    public function deleteTransaction(Request $request, AccountingBankTransaction $transaction): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to delete bank transactions.', 403);
        }

        $this->ensureAccountingTenant($request, $transaction->tenant_id);

        try {
            $this->banks->deleteTransaction($transaction);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Pending bank transaction deleted.',
        ]);
    }

    public function approveTransaction(Request $request, AccountingBankTransaction $transaction): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to approve bank transactions.', 403);
        }

        $this->ensureAccountingTenant($request, $transaction->tenant_id);

        try {
            $transaction = $this->banks->approveTransaction($transaction, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank transaction approved and voucher posted.',
            'data' => $transaction,
        ]);
    }

    public function reverseTransaction(Request $request, AccountingBankTransaction $transaction): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to reverse bank transactions.', 403);
        }

        $this->ensureAccountingTenant($request, $transaction->tenant_id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $transaction = $this->banks->reverseTransaction($transaction, $validated['reason'], $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank transaction reversed.',
            'data' => $transaction,
        ]);
    }

    // ── Bank statements ────────────────────────────────────────────

    public function indexStatements(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view bank statements.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(AccountingBankStatement::STATUSES)],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingBankStatement::where('tenant_id', $tenant->id)
            ->with(['bankAccount:id,bank_name,account_number,account_kind', 'importer:id,name_en,name_bn']);

        if ($validated['bank_account_id'] ?? null) {
            $query->where('bank_account_id', $validated['bank_account_id']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('file_name', 'like', '%'.$search.'%')
                    ->orWhere('notes', 'like', '%'.$search.'%');
            });
        }

        $statements = $query->orderByDesc('imported_at')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $statements,
        ]);
    }

    public function importStatement(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to import bank statements.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['required', 'uuid'],
            'file_format' => ['nullable', Rule::in(AccountingBankStatement::FORMATS)],
            'file_name' => ['nullable', 'string', 'max:255'],
            'period_from' => ['nullable', 'date'],
            'period_to' => ['nullable', 'date'],
            'opening_balance' => ['nullable', 'numeric'],
            'closing_balance' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string'],
            'file' => ['nullable', 'file', 'max:10240'],
            'lines' => ['nullable', 'array'],
            'lines.*.txn_date' => ['nullable', 'date'],
            'lines.*.date' => ['nullable', 'date'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
            'lines.*.reference_number' => ['nullable', 'string', 'max:80'],
            'lines.*.cheque_number' => ['nullable', 'string', 'max:40'],
            'lines.*.type' => ['nullable', 'string', 'max:20'],
            'lines.*.amount' => ['nullable', 'numeric'],
            'lines.*.debit' => ['nullable', 'numeric'],
            'lines.*.credit' => ['nullable', 'numeric'],
            'lines.*.balance' => ['nullable', 'numeric'],
        ]);

        $file = $request->file('file');
        unset($validated['file']);

        try {
            $statement = $this->banks->importStatement($tenant->id, $validated, $file, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank statement imported.',
            'data' => $statement,
        ], 201);
    }

    public function showStatement(Request $request, AccountingBankStatement $statement): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view bank statements.', 403);
        }

        $this->ensureAccountingTenant($request, $statement->tenant_id);

        $statement->load([
            'bankAccount:id,bank_name,account_number,account_kind',
            'importer:id,name_en,name_bn',
            'lines' => fn ($q) => $q->with([
                'matchedTransaction:id,bank_account_id,transfer_bank_account_id,transaction_type,txn_date,amount,direction,narration,reference_number,status',
                'matchedTransaction.voucher:id,voucher_number,voucher_date,status',
                'reconciliation:id,period_month,status',
            ])->orderBy('line_number'),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $statement,
        ]);
    }

    public function autoMatchStatement(Request $request, AccountingBankStatement $statement): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to match bank statements.', 403);
        }

        $this->ensureAccountingTenant($request, $statement->tenant_id);

        try {
            $result = $this->banks->autoMatchStatement($statement, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Auto matching complete: {$result['matched']} line(s) matched.",
            'data' => $result,
        ]);
    }

    public function matchStatementLine(Request $request, AccountingBankStatementLine $line): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to match bank statement lines.', 403);
        }

        $this->ensureAccountingTenant($request, $line->tenant_id);

        $validated = $request->validate([
            'transaction_id' => ['required', 'uuid'],
        ]);

        try {
            $line = $this->banks->matchLine($line, $validated['transaction_id'], $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Statement line matched.',
            'data' => $line,
        ]);
    }

    public function unmatchStatementLine(Request $request, AccountingBankStatementLine $line): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to unmatch bank statement lines.', 403);
        }

        $this->ensureAccountingTenant($request, $line->tenant_id);

        try {
            $line = $this->banks->unmatchLine($line);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Statement line unmatched.',
            'data' => $line,
        ]);
    }

    // ── Bank reconciliations ───────────────────────────────────────

    public function indexReconciliations(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view bank reconciliations.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(AccountingBankReconciliation::STATUSES)],
            'period_month' => ['nullable', 'string', 'max:7'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingBankReconciliation::where('tenant_id', $tenant->id)
            ->with([
                'bankAccount:id,bank_name,account_number,account_kind',
                'locker:id,name_en,name_bn',
                'creator:id,name_en,name_bn',
            ]);

        if ($validated['bank_account_id'] ?? null) {
            $query->where('bank_account_id', $validated['bank_account_id']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['period_month'] ?? null) {
            $query->where('period_month', $validated['period_month']);
        }

        $reconciliations = $query->orderByDesc('period_month')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $reconciliations,
        ]);
    }

    public function unreconciledItems(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view unreconciled items.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'date_to' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->banks->unreconciledItems($tenant->id, $validated),
        ]);
    }

    public function storeReconciliation(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create bank reconciliations.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['required', 'uuid'],
            'period_month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date'],
            'statement_date' => ['nullable', 'date'],
            'opening_balance' => ['nullable', 'numeric'],
            'statement_closing_balance' => ['required', 'numeric'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $reconciliation = $this->banks->createReconciliation($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank reconciliation created.',
            'data' => $reconciliation,
        ], 201);
    }

    public function showReconciliation(Request $request, AccountingBankReconciliation $reconciliation): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view bank reconciliations.', 403);
        }

        $this->ensureAccountingTenant($request, $reconciliation->tenant_id);

        $reconciliation->load([
            'bankAccount.account:id,code,name_en',
            'items.transaction:id,bank_account_id,transaction_type,txn_date,amount,direction,narration,reference_number,status',
            'items.statementLine:id,line_number,txn_date,description,type,amount',
            'items.creator:id,name_en,name_bn',
            'locker:id,name_en,name_bn',
            'creator:id,name_en,name_bn',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $reconciliation,
        ]);
    }

    public function updateReconciliation(Request $request, AccountingBankReconciliation $reconciliation): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update bank reconciliations.', 403);
        }

        $this->ensureAccountingTenant($request, $reconciliation->tenant_id);

        $validated = $request->validate([
            'statement_closing_balance' => ['sometimes', 'numeric'],
            'opening_balance' => ['nullable', 'numeric'],
            'statement_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $reconciliation = $this->banks->updateReconciliation($reconciliation, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank reconciliation updated.',
            'data' => $reconciliation,
        ]);
    }

    public function syncReconciliationItems(Request $request, AccountingBankReconciliation $reconciliation): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update bank reconciliations.', 403);
        }

        $this->ensureAccountingTenant($request, $reconciliation->tenant_id);

        try {
            $reconciliation = $this->banks->syncReconciliationItems($reconciliation, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Reconciliation auto items regenerated.',
            'data' => $reconciliation,
        ]);
    }

    public function addReconciliationItem(Request $request, AccountingBankReconciliation $reconciliation): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to add reconciliation items.', 403);
        }

        $this->ensureAccountingTenant($request, $reconciliation->tenant_id);

        $validated = $request->validate([
            'item_type' => ['required', Rule::in(AccountingBankReconciliationItem::TYPES)],
            'direction' => ['nullable', Rule::in(AccountingBankReconciliationItem::DIRECTIONS)],
            'amount' => ['required', 'numeric', 'gt:0'],
            'description' => ['nullable', 'string', 'max:255'],
            'transaction_id' => ['nullable', 'uuid'],
            'statement_line_id' => ['nullable', 'uuid'],
        ]);

        try {
            $result = $this->banks->addReconciliationItem($reconciliation, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Reconciliation item added.',
            'data' => $result,
        ], 201);
    }

    public function deleteReconciliationItem(
        Request $request,
        AccountingBankReconciliation $reconciliation,
        AccountingBankReconciliationItem $item
    ): JsonResponse {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to delete reconciliation items.', 403);
        }

        $this->ensureAccountingTenant($request, $reconciliation->tenant_id);

        if ($item->tenant_id !== $reconciliation->tenant_id || $item->reconciliation_id !== $reconciliation->id) {
            abort(404);
        }

        try {
            $reconciliation = $this->banks->deleteReconciliationItem($item);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Reconciliation item removed.',
            'data' => $reconciliation,
        ]);
    }

    public function autoMatchReconciliation(Request $request, AccountingBankReconciliation $reconciliation): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to match bank reconciliations.', 403);
        }

        $this->ensureAccountingTenant($request, $reconciliation->tenant_id);

        try {
            $result = $this->banks->autoMatchReconciliation($reconciliation, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Auto matching complete: {$result['matched']} line(s) matched.",
            'data' => $result,
        ]);
    }

    public function lockReconciliation(Request $request, AccountingBankReconciliation $reconciliation): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to lock bank reconciliations.', 403);
        }

        $this->ensureAccountingTenant($request, $reconciliation->tenant_id);

        try {
            $reconciliation = $this->banks->lockReconciliation($reconciliation, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank reconciliation locked.',
            'data' => $reconciliation,
        ]);
    }

    public function reconciliationReport(Request $request, AccountingBankReconciliation $reconciliation): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view reconciliation reports.', 403);
        }

        $this->ensureAccountingTenant($request, $reconciliation->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $this->banks->reconciliationReport($reconciliation),
        ]);
    }
}
