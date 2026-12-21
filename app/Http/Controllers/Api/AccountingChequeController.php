<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingChequeBook;
use App\Models\AccountingChequeIssue;
use App\Models\AccountingChequeReceipt;
use App\Services\Accounting\AccountingChequeService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Cheque management: cheque book register with numbering control, cheque issuance lifecycle (issue, deliver, clear, bounce, cancel, stale, recollect) and cheque receipt lifecycle (receive, deposit, clear, bounce, recollect).', weight: 103)]
class AccountingChequeController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingChequeService $cheques
    ) {
    }

    // ── Cheque books ───────────────────────────────────────────────

    public function indexChequeBooks(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view cheque books.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(AccountingChequeBook::STATUSES)],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingChequeBook::where('tenant_id', $tenant->id)
            ->with(['bankAccount:id,bank_name,account_number,account_kind', 'creator:id,name_en,name_bn']);

        if ($validated['bank_account_id'] ?? null) {
            $query->where('bank_account_id', $validated['bank_account_id']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('book_number', 'like', '%'.$search.'%')
                    ->orWhere('start_cheque_number', 'like', '%'.$search.'%')
                    ->orWhere('end_cheque_number', 'like', '%'.$search.'%');
            });
        }

        $books = $query->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $books,
        ]);
    }

    public function storeChequeBook(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create cheque books.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['required', 'uuid'],
            'book_number' => ['required', 'string', 'max:60'],
            'start_cheque_number' => ['required', 'string', 'max:40'],
            'end_cheque_number' => ['required', 'string', 'max:40'],
            'issue_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $book = $this->cheques->createChequeBook($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque book registered.',
            'data' => $book,
        ], 201);
    }

    public function showChequeBook(Request $request, AccountingChequeBook $chequeBook): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view cheque books.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeBook->tenant_id);

        $chequeBook->load([
            'bankAccount:id,bank_name,account_number,account_kind,account_id',
            'creator:id,name_en,name_bn',
        ]);

        $issues = AccountingChequeIssue::where('tenant_id', $chequeBook->tenant_id)
            ->where('cheque_book_id', $chequeBook->id)
            ->with(['counterAccount:id,code,name_en', 'creator:id,name_en,name_bn'])
            ->orderByDesc('issue_date')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'cheque_book' => $chequeBook,
                'issues' => $issues,
                'next_cheque_number' => $this->cheques->nextChequeNumber($chequeBook)['next_cheque_number'] ?? null,
            ],
        ]);
    }

    public function updateChequeBook(Request $request, AccountingChequeBook $chequeBook): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update cheque books.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeBook->tenant_id);

        $validated = $request->validate([
            'book_number' => ['sometimes', 'required', 'string', 'max:60'],
            'start_cheque_number' => ['sometimes', 'required', 'string', 'max:40'],
            'end_cheque_number' => ['sometimes', 'required', 'string', 'max:40'],
            'issue_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date'],
            'status' => ['sometimes', Rule::in([AccountingChequeBook::STATUS_ACTIVE, AccountingChequeBook::STATUS_EXPIRED])],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $book = $this->cheques->updateChequeBook($chequeBook, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque book updated.',
            'data' => $book,
        ]);
    }

    public function deleteChequeBook(Request $request, AccountingChequeBook $chequeBook): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to delete cheque books.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeBook->tenant_id);

        try {
            $this->cheques->deleteChequeBook($chequeBook);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque book deleted.',
        ]);
    }

    public function nextChequeNumber(Request $request, AccountingChequeBook $chequeBook): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view cheque books.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeBook->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $this->cheques->nextChequeNumber($chequeBook),
        ]);
    }

    // ── Cheque issues ──────────────────────────────────────────────

    public function indexChequeIssues(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view issued cheques.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'cheque_book_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(AccountingChequeIssue::STATUSES)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingChequeIssue::where('tenant_id', $tenant->id)
            ->with([
                'bankAccount:id,bank_name,account_number,account_kind',
                'chequeBook:id,book_number',
                'counterAccount:id,code,name_en',
                'creator:id,name_en,name_bn',
            ]);

        if ($validated['bank_account_id'] ?? null) {
            $query->where('bank_account_id', $validated['bank_account_id']);
        }
        if ($validated['cheque_book_id'] ?? null) {
            $query->where('cheque_book_id', $validated['cheque_book_id']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('issue_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('issue_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('cheque_number', 'like', '%'.$search.'%')
                    ->orWhere('payee_name', 'like', '%'.$search.'%')
                    ->orWhere('purpose', 'like', '%'.$search.'%')
                    ->orWhere('reference_number', 'like', '%'.$search.'%');
            });
        }

        $issues = $query->orderByDesc('issue_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $issues,
        ]);
    }

    public function storeChequeIssue(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to issue cheques.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['required', 'uuid'],
            'cheque_book_id' => ['nullable', 'uuid'],
            'cheque_number' => ['required', 'string', 'max:40'],
            'payee_name' => ['required', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'issue_date' => ['nullable', 'date'],
            'purpose' => ['nullable', 'string', 'max:255'],
            'favoring' => ['nullable', Rule::in(AccountingChequeIssue::FAVORINGS)],
            'counter_account_id' => ['nullable', 'uuid'],
            'related_module' => ['nullable', 'string', 'max:60'],
            'reference_number' => ['nullable', 'string', 'max:80'],
            'document_path' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $issue = $this->cheques->createChequeIssue($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque issued and bank transaction posted.',
            'data' => $issue,
        ], 201);
    }

    public function showChequeIssue(Request $request, AccountingChequeIssue $chequeIssue): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view issued cheques.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeIssue->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $chequeIssue->load([
                'bankAccount:id,bank_name,account_number,account_kind,account_id',
                'chequeBook:id,book_number,start_cheque_number,end_cheque_number,remaining_cheques,status',
                'counterAccount:id,code,name_en,account_group',
                'bankTransaction:id,voucher_id,reversal_voucher_id,status,amount,txn_date,direction,narration,reference_number',
                'bankTransaction.voucher:id,voucher_number,voucher_type,voucher_date,status,total_debit',
                'bankTransaction.reversalVoucher:id,voucher_number,voucher_type,voucher_date,status',
                'creator:id,name_en,name_bn',
            ]),
        ]);
    }

    public function deliverChequeIssue(Request $request, AccountingChequeIssue $chequeIssue): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update issued cheques.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeIssue->tenant_id);

        try {
            $issue = $this->cheques->deliverCheque($chequeIssue);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque marked as delivered.',
            'data' => $issue,
        ]);
    }

    public function clearChequeIssue(Request $request, AccountingChequeIssue $chequeIssue): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update issued cheques.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeIssue->tenant_id);

        try {
            $issue = $this->cheques->clearCheque($chequeIssue);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque marked as cleared.',
            'data' => $issue,
        ]);
    }

    public function bounceChequeIssue(Request $request, AccountingChequeIssue $chequeIssue): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update issued cheques.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeIssue->tenant_id);

        $validated = $request->validate([
            'bounce_reason' => ['required', 'string', 'max:500'],
            'bank_charge' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $issue = $this->cheques->bounceCheque($chequeIssue, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque marked as bounced.',
            'data' => $issue,
        ]);
    }

    public function cancelChequeIssue(Request $request, AccountingChequeIssue $chequeIssue): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update issued cheques.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeIssue->tenant_id);

        $validated = $request->validate([
            'cancel_reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $issue = $this->cheques->cancelCheque($chequeIssue, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque cancelled and ledger reversed.',
            'data' => $issue,
        ]);
    }

    public function staleChequeIssue(Request $request, AccountingChequeIssue $chequeIssue): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update issued cheques.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeIssue->tenant_id);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $issue = $this->cheques->staleCheque($chequeIssue, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque marked as stale and ledger reversed.',
            'data' => $issue,
        ]);
    }

    public function recollectChequeIssue(Request $request, AccountingChequeIssue $chequeIssue): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to re-issue cheques.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeIssue->tenant_id);

        $validated = $request->validate([
            'cheque_number' => ['nullable', 'string', 'max:40'],
            'issue_date' => ['nullable', 'date'],
            'reference_number' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $issue = $this->cheques->recollectCheque($chequeIssue, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque re-collected and bank transaction re-posted.',
            'data' => $issue,
        ]);
    }

    // ── Cheque receipts ────────────────────────────────────────────

    public function indexChequeReceipts(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view cheque receipts.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(AccountingChequeReceipt::STATUSES)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingChequeReceipt::where('tenant_id', $tenant->id)
            ->with([
                'bankAccount:id,bank_name,account_number,account_kind',
                'counterAccount:id,code,name_en',
                'creator:id,name_en,name_bn',
            ]);

        if ($validated['bank_account_id'] ?? null) {
            $query->where('bank_account_id', $validated['bank_account_id']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('received_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('received_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('cheque_number', 'like', '%'.$search.'%')
                    ->orWhere('payer_name', 'like', '%'.$search.'%')
                    ->orWhere('payer_phone', 'like', '%'.$search.'%')
                    ->orWhere('payer_bank_name', 'like', '%'.$search.'%')
                    ->orWhere('reference_number', 'like', '%'.$search.'%');
            });
        }

        $receipts = $query->orderByDesc('received_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $receipts,
        ]);
    }

    public function storeChequeReceipt(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to record cheque receipts.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'payer_name' => ['required', 'string', 'max:150'],
            'payer_phone' => ['nullable', 'string', 'max:30'],
            'payer_email' => ['nullable', 'email', 'max:150'],
            'payer_user_id' => ['nullable', 'uuid'],
            'payer_bank_name' => ['nullable', 'string', 'max:150'],
            'cheque_number' => ['required', 'string', 'max:40'],
            'cheque_date' => ['nullable', 'date'],
            'received_date' => ['nullable', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'counter_account_id' => ['nullable', 'uuid'],
            'related_module' => ['nullable', 'string', 'max:60'],
            'reference_number' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $receipt = $this->cheques->createChequeReceipt($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque receipt recorded.',
            'data' => $receipt,
        ], 201);
    }

    public function showChequeReceipt(Request $request, AccountingChequeReceipt $chequeReceipt): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view cheque receipts.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeReceipt->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $chequeReceipt->load([
                'bankAccount:id,bank_name,account_number,account_kind,account_id',
                'payerUser:id,name_en,name_bn,phone,email',
                'counterAccount:id,code,name_en,account_group',
                'bankTransaction:id,voucher_id,reversal_voucher_id,status,amount,txn_date,direction,narration,reference_number',
                'bankTransaction.voucher:id,voucher_number,voucher_type,voucher_date,status,total_debit',
                'bankTransaction.reversalVoucher:id,voucher_number,voucher_type,voucher_date,status',
                'creator:id,name_en,name_bn',
            ]),
        ]);
    }

    public function updateChequeReceipt(Request $request, AccountingChequeReceipt $chequeReceipt): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update cheque receipts.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeReceipt->tenant_id);

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'payer_name' => ['sometimes', 'required', 'string', 'max:150'],
            'payer_phone' => ['nullable', 'string', 'max:30'],
            'payer_email' => ['nullable', 'email', 'max:150'],
            'payer_user_id' => ['nullable', 'uuid'],
            'payer_bank_name' => ['nullable', 'string', 'max:150'],
            'cheque_number' => ['sometimes', 'required', 'string', 'max:40'],
            'cheque_date' => ['nullable', 'date'],
            'received_date' => ['nullable', 'date'],
            'amount' => ['sometimes', 'numeric', 'gt:0'],
            'counter_account_id' => ['nullable', 'uuid'],
            'related_module' => ['nullable', 'string', 'max:60'],
            'reference_number' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $receipt = $this->cheques->updateChequeReceipt($chequeReceipt, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque receipt updated.',
            'data' => $receipt,
        ]);
    }

    public function depositChequeReceipt(Request $request, AccountingChequeReceipt $chequeReceipt): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to deposit cheque receipts.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeReceipt->tenant_id);

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'deposit_date' => ['nullable', 'date'],
            'counter_account_id' => ['nullable', 'uuid'],
        ]);

        try {
            $receipt = $this->cheques->depositCheque($chequeReceipt, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque deposited and bank transaction posted.',
            'data' => $receipt,
        ]);
    }

    public function clearChequeReceipt(Request $request, AccountingChequeReceipt $chequeReceipt): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update cheque receipts.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeReceipt->tenant_id);

        try {
            $receipt = $this->cheques->clearChequeReceipt($chequeReceipt);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque receipt marked as cleared.',
            'data' => $receipt,
        ]);
    }

    public function bounceChequeReceipt(Request $request, AccountingChequeReceipt $chequeReceipt): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update cheque receipts.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeReceipt->tenant_id);

        $validated = $request->validate([
            'bounce_reason' => ['required', 'string', 'max:500'],
            'bank_charge' => ['nullable', 'numeric', 'min:0'],
            'bank_account_id' => ['nullable', 'uuid'],
        ]);

        try {
            $receipt = $this->cheques->bounceChequeReceipt($chequeReceipt, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque receipt marked as bounced.',
            'data' => $receipt,
        ]);
    }

    public function recollectChequeReceipt(Request $request, AccountingChequeReceipt $chequeReceipt): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to re-collect cheque receipts.', 403);
        }

        $this->ensureAccountingTenant($request, $chequeReceipt->tenant_id);

        $validated = $request->validate([
            'cheque_number' => ['nullable', 'string', 'max:40'],
            'cheque_date' => ['nullable', 'date'],
            'received_date' => ['nullable', 'date'],
            'bank_account_id' => ['nullable', 'uuid'],
            'deposit_date' => ['nullable', 'date'],
            'reference_number' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $receipt = $this->cheques->recollectChequeReceipt($chequeReceipt, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cheque receipt re-collected.',
            'data' => $receipt,
        ]);
    }
}
