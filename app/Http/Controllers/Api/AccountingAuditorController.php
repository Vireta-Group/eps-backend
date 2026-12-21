<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingAuditNote;
use App\Models\AccountingAuditorAccess;
use App\Models\AccountingBankStatement;
use App\Models\AccountingExpense;
use App\Models\AccountingVoucher;
use App\Services\Accounting\AccountingAuditorService;
use App\Services\Accounting\AccountingStatementService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Auditor access: external auditor read-only accounts with access period, activity log, auto expiry/revoke and audit notes; auditor portal for statements, trial balance, vouchers, bank statements and supporting documents.', weight: 110)]
class AccountingAuditorController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingAuditorService $auditors,
        protected AccountingStatementService $statements
    ) {
    }

    // ?? Admin: auditor access management ?????????????????????????????

    public function indexAccesses(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can manage auditor access.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(AccountingAuditorAccess::STATUSES)],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $accesses = $this->auditors->listAccesses($request->user()->tenant_id, $validated);

        return response()->json(['status' => 'success', 'data' => $accesses]);
    }

    public function storeAccess(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can create auditor access.', 403);
        }

        $validated = $request->validate([
            'auditor_name' => ['required', 'string', 'max:150'],
            'organization' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['required', 'string', 'max:20'],
            'access_start' => ['nullable', 'date'],
            'access_end' => ['nullable', 'date', 'after_or_equal:access_start'],
            'read_only' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $result = $this->auditors->createAccess($request->user()->tenant_id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Auditor read-only access created successfully. Share the credentials securely; the password is shown only once.',
            'data' => $result,
        ], 201);
    }

    public function showAccess(Request $request, AccountingAuditorAccess $access): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can view auditor access.', 403);
        }
        $this->ensureAccountingTenant($request, $access->tenant_id);

        $access->load([
            'user:id,name_en,phone,email,user_status,status,last_login_at',
            'creator:id,name_en,name_bn',
            'revokedBy:id,name_en,name_bn',
        ])->loadCount(['activityLogs', 'notes']);

        return response()->json(['status' => 'success', 'data' => $access]);
    }

    public function revokeAccess(Request $request, AccountingAuditorAccess $access): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can revoke auditor access.', 403);
        }
        $this->ensureAccountingTenant($request, $access->tenant_id);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $revoked = $this->auditors->revokeAccess($access, $request->user()->id, $validated['reason'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Auditor access revoked successfully.',
            'data' => $revoked,
        ]);
    }

    public function accessActivity(Request $request, AccountingAuditorAccess $access): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can view auditor activity logs.', 403);
        }
        $this->ensureAccountingTenant($request, $access->tenant_id);

        $validated = $request->validate([
            'action' => ['nullable', 'string', 'max:80'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $access->activityLogs()
            ->with(['user:id,name_en,name_bn'])
            ->where('tenant_id', $access->tenant_id);

        if (! empty($validated['action'])) {
            $query->where('action', $validated['action']);
        }

        $logs = $query->orderByDesc('created_at')->paginate($validated['per_page'] ?? 50);

        return response()->json(['status' => 'success', 'data' => $logs]);
    }

    public function accessNotes(Request $request, AccountingAuditorAccess $access): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can view auditor notes.', 403);
        }
        $this->ensureAccountingTenant($request, $access->tenant_id);

        return response()->json(['status' => 'success', 'data' => $this->auditors->notes($access)]);
    }

    // ?? Auditor portal (read-only, active access required) ??????????

    /**
     * Resolve the active auditor access for the authenticated user.
     * Returns either the access model or a ready-made 403 response.
     */
    private function requireAccess(Request $request): AccountingAuditorAccess|JsonResponse
    {
        try {
            return $this->auditors->requireActiveAccess($request->user());
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 403, ['errors' => $e->errors()]);
        }
    }

    public function me(Request $request): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }

        $access->load(['tenant:id,name_en,name_bn,logo_url,currency', 'user:id,name_en,phone,email']);
        $this->auditors->logActivity($access, $request, 'view_access_profile', 'AccountingAuditorAccess', $access->id);

        return response()->json([
            'status' => 'success',
            'data' => [
                'access' => $access,
                'read_only' => true,
                'permissions' => [
                    'financial_statements' => true,
                    'trial_balance' => true,
                    'vouchers' => true,
                    'bank_statements' => true,
                    'supporting_documents' => true,
                    'add_audit_notes' => true,
                    'edit_records' => false,
                ],
            ],
        ]);
    }

    public function incomeStatement(Request $request): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }
        $tenantId = $access->tenant_id;

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'required_with:from', 'after_or_equal:from'],
        ]);

        try {
            if (! empty($validated['from']) && ! empty($validated['to'])) {
                $report = $this->statements->periodIncomeStatement($tenantId, $validated['from'], $validated['to']);
            } elseif (! empty($validated['month'])) {
                $report = $this->statements->monthlyIncomeStatement(
                    $tenantId,
                    (int) ($validated['year'] ?? now()->year),
                    (int) $validated['month']
                );
            } else {
                $report = $this->statements->annualIncomeStatement(
                    $tenantId,
                    (int) ($validated['year'] ?? now()->year)
                );
            }
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        $this->auditors->logActivity($access, $request, 'view_income_statement', 'AccountingStatement', null, $validated);

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }

        $validated = $request->validate([
            'as_of' => ['nullable', 'date'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);
        $asOf = $validated['as_of']
            ?? (isset($validated['year']) ? $validated['year'].'-12-31' : now()->toDateString());

        try {
            $report = $this->statements->balanceSheet($access->tenant_id, $asOf);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        $this->auditors->logActivity($access, $request, 'view_balance_sheet', 'AccountingStatement', null, ['as_of' => $asOf]);

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function cashFlow(Request $request): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'required_with:from', 'after_or_equal:from'],
        ]);

        try {
            if (! empty($validated['from']) && ! empty($validated['to'])) {
                $report = $this->statements->cashFlowStatement($access->tenant_id, $validated['from'], $validated['to']);
            } else {
                $report = $this->statements->annualCashFlow(
                    $access->tenant_id,
                    (int) ($validated['year'] ?? now()->year)
                );
            }
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        $this->auditors->logActivity($access, $request, 'view_cash_flow', 'AccountingStatement', null, $validated);

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function trialBalance(Request $request): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }
        $tenantId = $access->tenant_id;

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'comparative' => ['nullable', 'boolean'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        try {
            $report = $this->statements->trialBalance($tenantId, $year, $month);
            if (! empty($validated['comparative'])) {
                $report['comparative'] = $this->statements->trialBalanceComparative($tenantId, $year, $month);
            }
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        $this->auditors->logActivity($access, $request, 'view_trial_balance', 'AccountingStatement', null, [
            'year' => $year,
            'month' => $month,
        ]);

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function vouchers(Request $request): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }

        $validated = $request->validate([
            'voucher_type' => ['nullable', Rule::in(AccountingVoucher::TYPES)],
            'status' => ['nullable', Rule::in([AccountingVoucher::STATUS_POSTED, AccountingVoucher::STATUS_REVERSED])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingVoucher::where('tenant_id', $access->tenant_id)
            ->with([
                'entries.account:id,code,name_en,account_group',
                'creator:id,name_en,name_bn',
            ]);

        if (! empty($validated['voucher_type'])) {
            $query->where('voucher_type', $validated['voucher_type']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['date_from'])) {
            $query->whereDate('voucher_date', '>=', $validated['date_from']);
        }
        if (! empty($validated['date_to'])) {
            $query->whereDate('voucher_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('voucher_number', 'like', '%'.$search.'%')
                    ->orWhere('narration', 'like', '%'.$search.'%');
            });
        }

        $vouchers = $query->orderByDesc('voucher_date')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 25);

        $this->auditors->logActivity($access, $request, 'view_vouchers', 'AccountingVoucher', null, array_filter([
            'voucher_type' => $validated['voucher_type'] ?? null,
            'status' => $validated['status'] ?? null,
            'date_from' => $validated['date_from'] ?? null,
            'date_to' => $validated['date_to'] ?? null,
            'search' => $validated['search'] ?? null,
        ], fn ($v) => $v !== null));

        return response()->json(['status' => 'success', 'data' => $vouchers]);
    }

    public function showVoucher(Request $request, AccountingVoucher $voucher): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }
        if ($voucher->tenant_id !== $access->tenant_id) {
            return $this->accountingError('Voucher not found.', 404);
        }

        $voucher->load([
            'entries.account:id,code,name_en,account_group',
            'creator:id,name_en,name_bn',
            'reversal:id,reversal_of_id,voucher_number,voucher_type,voucher_date',
        ]);

        $this->auditors->logActivity($access, $request, 'view_voucher', 'AccountingVoucher', $voucher->id, [
            'voucher_number' => $voucher->voucher_number,
        ]);

        return response()->json(['status' => 'success', 'data' => $voucher]);
    }

    public function bankStatements(Request $request): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(AccountingBankStatement::STATUSES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingBankStatement::where('tenant_id', $access->tenant_id)
            ->with([
                'bankAccount:id,bank_name,account_number,account_kind,status',
                'importer:id,name_en,name_bn',
            ]);

        if (! empty($validated['bank_account_id'])) {
            $query->where('bank_account_id', $validated['bank_account_id']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $statements = $query->orderByDesc('imported_at')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 25);

        $this->auditors->logActivity($access, $request, 'view_bank_statements', 'AccountingBankStatement', null, array_filter([
            'bank_account_id' => $validated['bank_account_id'] ?? null,
            'status' => $validated['status'] ?? null,
        ], fn ($v) => $v !== null));

        return response()->json(['status' => 'success', 'data' => $statements]);
    }

    public function supportingDocuments(Request $request): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }

        $validated = $request->validate([
            'type' => ['nullable', Rule::in(['all', 'voucher', 'expense'])],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $type = $validated['type'] ?? 'all';
        $search = $validated['search'] ?? null;
        $limit = (int) ($validated['per_page'] ?? 50);
        $documents = [];

        if (in_array($type, ['all', 'voucher'], true)) {
            $voucherQuery = AccountingVoucher::where('tenant_id', $access->tenant_id)
                ->whereNotNull('supporting_document_path')
                ->where('supporting_document_path', '!=', '');

            if ($search) {
                $voucherQuery->where(function ($q) use ($search) {
                    $q->where('voucher_number', 'like', '%'.$search.'%')
                        ->orWhere('narration', 'like', '%'.$search.'%');
                });
            }

            foreach ($voucherQuery->orderByDesc('voucher_date')->limit($limit)->get([
                'id', 'voucher_number', 'voucher_type', 'voucher_date', 'narration',
                'total_debit', 'supporting_document_path',
            ]) as $voucher) {
                $path = (string) $voucher->supporting_document_path;
                $documents[] = [
                    'document_type' => 'voucher',
                    'id' => $voucher->id,
                    'reference' => $voucher->voucher_number,
                    'date' => $voucher->voucher_date?->toDateString(),
                    'description' => $voucher->narration,
                    'amount' => (float) $voucher->total_debit,
                    'path' => $path,
                    'url' => Storage::disk('local')->url($path),
                    'read_only' => true,
                ];
            }
        }

        if (in_array($type, ['all', 'expense'], true)) {
            $expenseQuery = AccountingExpense::where('tenant_id', $access->tenant_id)
                ->whereNotNull('invoice_path')
                ->where('invoice_path', '!=', '');

            if ($search) {
                $expenseQuery->where(function ($q) use ($search) {
                    $q->where('expense_number', 'like', '%'.$search.'%')
                        ->orWhere('vendor_name', 'like', '%'.$search.'%')
                        ->orWhere('description', 'like', '%'.$search.'%');
                });
            }

            foreach ($expenseQuery->orderByDesc('expense_date')->limit($limit)->get([
                'id', 'expense_number', 'expense_type', 'expense_date', 'vendor_name',
                'description', 'amount', 'invoice_path',
            ]) as $expense) {
                $path = (string) $expense->invoice_path;
                $documents[] = [
                    'document_type' => 'expense',
                    'id' => $expense->id,
                    'reference' => $expense->expense_number,
                    'date' => $expense->expense_date?->toDateString(),
                    'description' => $expense->description ?: $expense->vendor_name,
                    'amount' => (float) $expense->amount,
                    'path' => $path,
                    'url' => Storage::disk('local')->url($path),
                    'read_only' => true,
                ];
            }
        }

        $this->auditors->logActivity($access, $request, 'view_supporting_documents', null, null, [
            'type' => $type,
            'search' => $search,
            'count' => count($documents),
        ]);

        return response()->json(['status' => 'success', 'data' => $documents]);
    }

    public function notes(Request $request): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }

        $validated = $request->validate([
            'note_type' => ['nullable', Rule::in(AccountingAuditNote::TYPES)],
        ]);

        $notes = $this->auditors->notes($access);
        if (! empty($validated['note_type'])) {
            $notes = $notes->where('note_type', $validated['note_type'])->values();
        }

        $this->auditors->logActivity($access, $request, 'view_audit_notes', 'AccountingAuditNote', null, [
            'note_type' => $validated['note_type'] ?? null,
        ]);

        return response()->json(['status' => 'success', 'data' => $notes]);
    }

    public function storeNote(Request $request): JsonResponse
    {
        $access = $this->requireAccess($request);
        if ($access instanceof JsonResponse) {
            return $access;
        }

        $validated = $request->validate([
            'note_type' => ['nullable', Rule::in(AccountingAuditNote::TYPES)],
            'title' => ['nullable', 'string', 'max:200'],
            'note' => ['required', 'string', 'max:5000'],
            'entity_type' => ['nullable', 'string', 'max:100'],
            'entity_id' => ['nullable', 'uuid'],
        ]);

        try {
            $note = $this->auditors->addNote($access, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        $this->auditors->logActivity($access, $request, 'add_audit_note', 'AccountingAuditNote', $note->id, [
            'note_type' => $note->note_type,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Audit note added successfully.',
            'data' => $note,
        ], 201);
    }
}
