<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingBankAccount;
use App\Models\AccountingBankTransaction;
use App\Models\AccountingChequeBook;
use App\Models\AccountingChequeIssue;
use App\Models\AccountingChequeReceipt;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AccountingChequeService
{
    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingLedgerService $ledger,
        protected AccountingBankService $bank
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function normalizeChequeNumber($value, string $field = 'cheque_number'): string
    {
        $raw = trim((string) $value);
        if ($raw === '' || ! ctype_digit($raw)) {
            $this->fail($field, 'Cheque number must contain digits only.');
        }
        $int = (int) $raw;
        if ($int <= 0) {
            $this->fail($field, 'Cheque number must be greater than zero.');
        }

        return (string) $int;
    }

    private function validateCounterAccount(string $tenantId, ?string $accountId, ?string $excludeAccountId = null, string $field = 'counter_account_id'): ?Account
    {
        if (! $accountId) {
            return null;
        }
        $account = Account::where('tenant_id', $tenantId)->where('id', $accountId)->first();
        if (! $account) {
            $this->fail($field, 'Counter account not found.');
        }
        if ($account->status !== Account::STATUS_ACTIVE) {
            $this->fail($field, 'Counter account is inactive.');
        }
        if ($excludeAccountId && $account->id === $excludeAccountId) {
            $this->fail($field, 'Counter account cannot be the bank account itself.');
        }

        return $account;
    }

    // ── Cheque books ───────────────────────────────────────────────

    private function assertNoBookOverlap(string $tenantId, string $bankAccountId, int $start, int $end, ?string $ignoreId = null): void
    {
        $query = AccountingChequeBook::where('tenant_id', $tenantId)->where('bank_account_id', $bankAccountId);
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }
        foreach ($query->get() as $existing) {
            $exStart = (int) $existing->start_cheque_number;
            $exEnd = (int) $existing->end_cheque_number;
            if ($start <= $exEnd && $end >= $exStart) {
                $this->fail(
                    'start_cheque_number',
                    "Cheque number range overlaps with existing cheque book {$existing->book_number} ({$existing->start_cheque_number}-{$existing->end_cheque_number})."
                );
            }
        }
    }

    public function createChequeBook(string $tenantId, array $data, ?string $userId = null): AccountingChequeBook
    {
        $bank = AccountingBankAccount::where('tenant_id', $tenantId)->where('id', $data['bank_account_id'] ?? null)->first();
        if (! $bank) {
            $this->fail('bank_account_id', 'Bank account not found.');
        }
        if ($bank->status !== AccountingBankAccount::STATUS_ACTIVE) {
            $this->fail('bank_account_id', 'Bank account is inactive.');
        }

        $bookNumber = trim((string) ($data['book_number'] ?? ''));
        if ($bookNumber === '') {
            $this->fail('book_number', 'Book number is required.');
        }
        if (AccountingChequeBook::where('tenant_id', $tenantId)->where('bank_account_id', $bank->id)->where('book_number', $bookNumber)->exists()) {
            $this->fail('book_number', 'This cheque book number already exists for the selected bank account.');
        }

        $start = (int) $this->normalizeChequeNumber($data['start_cheque_number'] ?? '', 'start_cheque_number');
        $end = (int) $this->normalizeChequeNumber($data['end_cheque_number'] ?? '', 'end_cheque_number');
        if ($end < $start) {
            $this->fail('end_cheque_number', 'End cheque number must be greater than or equal to start cheque number.');
        }
        $total = $end - $start + 1;

        $this->assertNoBookOverlap($tenantId, $bank->id, $start, $end);

        $issueDate = ! empty($data['issue_date']) ? Carbon::parse($data['issue_date'])->toDateString() : null;
        $expiryDate = ! empty($data['expiry_date']) ? Carbon::parse($data['expiry_date'])->toDateString() : null;
        if ($issueDate && $expiryDate && $expiryDate < $issueDate) {
            $this->fail('expiry_date', 'Expiry date cannot be before issue date.');
        }

        $status = ($expiryDate && $expiryDate < now()->toDateString())
            ? AccountingChequeBook::STATUS_EXPIRED
            : AccountingChequeBook::STATUS_ACTIVE;

        $book = AccountingChequeBook::create([
            'tenant_id' => $tenantId,
            'bank_account_id' => $bank->id,
            'book_number' => $bookNumber,
            'start_cheque_number' => (string) $start,
            'end_cheque_number' => (string) $end,
            'total_cheques' => $total,
            'used_cheques' => 0,
            'remaining_cheques' => $total,
            'issue_date' => $issueDate,
            'expiry_date' => $expiryDate,
            'status' => $status,
            'notes' => $this->clean($data['notes'] ?? null),
            'is_demo' => false,
            'created_by' => $userId,
        ]);

        return $book->fresh(['bankAccount:id,bank_name,account_number,account_kind', 'creator:id,name_en,name_bn']);
    }

    public function updateChequeBook(AccountingChequeBook $book, array $data): AccountingChequeBook
    {
        $bookNumber = array_key_exists('book_number', $data) ? trim((string) $data['book_number']) : $book->book_number;
        if ($bookNumber === '') {
            $this->fail('book_number', 'Book number is required.');
        }
        if (AccountingChequeBook::where('tenant_id', $book->tenant_id)
            ->where('bank_account_id', $book->bank_account_id)
            ->where('book_number', $bookNumber)
            ->where('id', '!=', $book->id)
            ->exists()) {
            $this->fail('book_number', 'This cheque book number already exists for the selected bank account.');
        }

        $start = (int) $book->start_cheque_number;
        $end = (int) $book->end_cheque_number;
        $rangeChanged = false;
        if (array_key_exists('start_cheque_number', $data)) {
            $newStart = (int) $this->normalizeChequeNumber($data['start_cheque_number'], 'start_cheque_number');
            if ($newStart !== $start) {
                if ((int) $book->used_cheques > 0) {
                    $this->fail('start_cheque_number', 'Cheque number range cannot be changed after cheques have been issued from this book.');
                }
                $start = $newStart;
                $rangeChanged = true;
            }
        }
        if (array_key_exists('end_cheque_number', $data)) {
            $newEnd = (int) $this->normalizeChequeNumber($data['end_cheque_number'], 'end_cheque_number');
            if ($newEnd !== $end) {
                if ((int) $book->used_cheques > 0 && $newEnd < $end) {
                    $this->fail('end_cheque_number', 'Cheque number range cannot be changed after cheques have been issued from this book.');
                }
                $end = $newEnd;
                $rangeChanged = true;
            }
        }
        if ($end < $start) {
            $this->fail('end_cheque_number', 'End cheque number must be greater than or equal to start cheque number.');
        }
        if ($rangeChanged) {
            $this->assertNoBookOverlap($book->tenant_id, $book->bank_account_id, $start, $end, $book->id);
        }

        $issueDate = array_key_exists('issue_date', $data)
            ? (! empty($data['issue_date']) ? Carbon::parse($data['issue_date'])->toDateString() : null)
            : $book->issue_date?->toDateString();
        $expiryDate = array_key_exists('expiry_date', $data)
            ? (! empty($data['expiry_date']) ? Carbon::parse($data['expiry_date'])->toDateString() : null)
            : $book->expiry_date?->toDateString();
        if ($issueDate && $expiryDate && $expiryDate < $issueDate) {
            $this->fail('expiry_date', 'Expiry date cannot be before issue date.');
        }

        $status = $book->status;
        if (array_key_exists('status', $data)) {
            $status = (string) $data['status'];
            if (! in_array($status, [AccountingChequeBook::STATUS_ACTIVE, AccountingChequeBook::STATUS_EXPIRED], true)) {
                $this->fail('status', 'Status must be active or expired.');
            }
            if ($status === AccountingChequeBook::STATUS_ACTIVE && $expiryDate && $expiryDate < now()->toDateString()) {
                $this->fail('status', 'Expired cheque book cannot be marked active.');
            }
        }

        $book->fill([
            'book_number' => $bookNumber,
            'start_cheque_number' => (string) $start,
            'end_cheque_number' => (string) $end,
            'total_cheques' => $end - $start + 1,
            'issue_date' => $issueDate,
            'expiry_date' => $expiryDate,
            'status' => $status,
            'notes' => array_key_exists('notes', $data) ? $this->clean($data['notes']) : $book->notes,
        ]);
        $book->save();

        $this->refreshChequeBook($book);

        return $book->fresh(['bankAccount:id,bank_name,account_number,account_kind', 'issues', 'creator:id,name_en,name_bn']);
    }

    public function refreshChequeBook(AccountingChequeBook $book): AccountingChequeBook
    {
        $used = AccountingChequeIssue::where('tenant_id', $book->tenant_id)
            ->where('cheque_book_id', $book->id)
            ->count();
        $book->used_cheques = $used;
        $book->remaining_cheques = max(0, (int) $book->total_cheques - $used);

        if ($book->remaining_cheques <= 0) {
            $book->status = AccountingChequeBook::STATUS_EXHAUSTED;
        } elseif ($book->status === AccountingChequeBook::STATUS_EXPIRED
            || ($book->expiry_date && $book->expiry_date->toDateString() < now()->toDateString())) {
            $book->status = AccountingChequeBook::STATUS_EXPIRED;
        } else {
            $book->status = AccountingChequeBook::STATUS_ACTIVE;
        }
        $book->save();

        return $book;
    }

    public function deleteChequeBook(AccountingChequeBook $book): void
    {
        if (AccountingChequeIssue::where('tenant_id', $book->tenant_id)->where('cheque_book_id', $book->id)->exists()) {
            $this->fail('cheque_book', 'Cheque book cannot be deleted because cheques have been issued from it.');
        }

        $book->delete();
    }

    private function usedNumberSetForBank(string $tenantId, string $bankAccountId, ?string $ignoreIssueId = null): array
    {
        $query = AccountingChequeIssue::where('tenant_id', $tenantId)->where('bank_account_id', $bankAccountId);
        if ($ignoreIssueId) {
            $query->where('id', '!=', $ignoreIssueId);
        }
        $set = [];
        foreach ($query->pluck('cheque_number') as $number) {
            $raw = trim((string) $number);
            if ($raw !== '' && ctype_digit($raw)) {
                $set[(int) $raw] = true;
            }
        }

        return $set;
    }

    private function nextNumberInBook(AccountingChequeBook $book): ?string
    {
        $start = (int) $book->start_cheque_number;
        $end = (int) $book->end_cheque_number;
        $used = $this->usedNumberSetForBank($book->tenant_id, $book->bank_account_id);
        for ($n = $start; $n <= $end; $n++) {
            if (! isset($used[$n])) {
                return (string) $n;
            }
        }

        return null;
    }

    public function nextChequeNumber(AccountingChequeBook $book): array
    {
        $next = $this->nextNumberInBook($book);
        if ($next === null && $book->status === AccountingChequeBook::STATUS_ACTIVE) {
            $book->status = AccountingChequeBook::STATUS_EXHAUSTED;
            $book->remaining_cheques = 0;
            $book->save();
        }

        return [
            'cheque_book_id' => $book->id,
            'book_number' => $book->book_number,
            'start_cheque_number' => $book->start_cheque_number,
            'end_cheque_number' => $book->end_cheque_number,
            'next_cheque_number' => $next,
            'status' => $book->status,
            'remaining_cheques' => $book->remaining_cheques,
        ];
    }

    // ── Cheque issues ──────────────────────────────────────────────

    public function createChequeIssue(string $tenantId, array $data, ?string $userId = null): AccountingChequeIssue
    {
        $bank = AccountingBankAccount::where('tenant_id', $tenantId)->where('id', $data['bank_account_id'] ?? null)->first();
        if (! $bank) {
            $this->fail('bank_account_id', 'Bank account not found.');
        }
        if ($bank->status !== AccountingBankAccount::STATUS_ACTIVE) {
            $this->fail('bank_account_id', 'Bank account is inactive.');
        }

        $payeeName = trim((string) ($data['payee_name'] ?? ''));
        if ($payeeName === '') {
            $this->fail('payee_name', 'Payee name is required.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Amount must be greater than zero.');
        }

        $issueDate = ! empty($data['issue_date'])
            ? Carbon::parse($data['issue_date'])->toDateString()
            : now()->toDateString();

        $favoring = (string) ($data['favoring'] ?? AccountingChequeIssue::FAVORING_ORDER);
        if (! in_array($favoring, AccountingChequeIssue::FAVORINGS, true)) {
            $this->fail('favoring', 'Favoring must be order or bearer.');
        }

        $chequeNumber = $this->normalizeChequeNumber($data['cheque_number'] ?? '');

        $book = null;
        if (! empty($data['cheque_book_id'])) {
            $book = AccountingChequeBook::where('tenant_id', $tenantId)->where('id', $data['cheque_book_id'])->first();
            if (! $book) {
                $this->fail('cheque_book_id', 'Cheque book not found.');
            }
            if ($book->bank_account_id !== $bank->id) {
                $this->fail('cheque_book_id', 'Selected cheque book does not belong to the selected bank account.');
            }
            if ($book->status === AccountingChequeBook::STATUS_EXPIRED
                || ($book->expiry_date && $book->expiry_date->toDateString() < now()->toDateString())) {
                $this->fail('cheque_book_id', 'Cheque book is expired.');
            }
            if ($book->status === AccountingChequeBook::STATUS_EXHAUSTED) {
                $this->fail('cheque_book_id', 'Cheque book has no remaining cheques.');
            }
            if ($book->expiry_date && $issueDate > $book->expiry_date->toDateString()) {
                $this->fail('issue_date', 'Issue date is after the selected cheque book expiry date.');
            }
            $start = (int) $book->start_cheque_number;
            $end = (int) $book->end_cheque_number;
            $num = (int) $chequeNumber;
            if ($num < $start || $num > $end) {
                $this->fail('cheque_number', "Cheque number must be within the selected cheque book range ({$start}-{$end}).");
            }
            $next = $this->nextNumberInBook($book);
            if ($next === null) {
                $this->fail('cheque_book_id', 'Cheque book has no remaining cheques.');
            }
            if ($chequeNumber !== $next) {
                $this->fail('cheque_number', "Cheque number must be the next available number in the selected cheque book ({$next}).");
            }
        }

        if (AccountingChequeIssue::where('tenant_id', $tenantId)
            ->where('bank_account_id', $bank->id)
            ->where('cheque_number', $chequeNumber)
            ->exists()) {
            $this->fail('cheque_number', 'This cheque number has already been issued from the selected bank account.');
        }

        $counterId = $data['counter_account_id'] ?? null;
        if ($counterId) {
            $this->validateCounterAccount($tenantId, $counterId, $bank->account_id);
        }

        $purpose = $this->clean($data['purpose'] ?? null);

        $issue = DB::transaction(function () use ($tenantId, $bank, $book, $chequeNumber, $payeeName, $amount, $issueDate, $purpose, $favoring, $counterId, $data, $userId) {
            $issue = AccountingChequeIssue::create([
                'tenant_id' => $tenantId,
                'bank_account_id' => $bank->id,
                'cheque_book_id' => $book?->id,
                'cheque_number' => $chequeNumber,
                'payee_name' => $payeeName,
                'amount' => $amount,
                'issue_date' => $issueDate,
                'purpose' => $purpose,
                'favoring' => $favoring,
                'counter_account_id' => $counterId,
                'status' => AccountingChequeIssue::STATUS_ISSUED,
                'bank_charge' => 0,
                'recollection_count' => 0,
                'related_module' => $this->clean($data['related_module'] ?? null),
                'reference_number' => $this->clean($data['reference_number'] ?? null) ?? $chequeNumber,
                'document_path' => $this->clean($data['document_path'] ?? null),
                'notes' => $this->clean($data['notes'] ?? null),
                'is_demo' => false,
                'created_by' => $userId,
            ]);

            $txn = $this->bank->createAndApproveTransaction($tenantId, [
                'bank_account_id' => $bank->id,
                'transaction_type' => AccountingBankTransaction::TYPE_CHEQUE_PAYMENT,
                'txn_date' => $issueDate,
                'amount' => $amount,
                'counter_account_id' => $counterId,
                'narration' => "Cheque #{$chequeNumber} issued to {$payeeName}".($purpose ? " - {$purpose}" : ''),
                'reference_number' => $this->clean($data['reference_number'] ?? null) ?? $chequeNumber,
                'related_module' => $this->clean($data['related_module'] ?? null) ?: 'bank',
                'document_path' => $this->clean($data['document_path'] ?? null),
                'cheque_issue_id' => $issue->id,
            ], $userId);

            $issue->update(['bank_transaction_id' => $txn->id]);

            if ($book) {
                $this->refreshChequeBook($book);
            }

            return $issue;
        });

        return $issue->fresh([
            'bankAccount:id,bank_name,account_number,account_kind',
            'chequeBook:id,book_number,start_cheque_number,end_cheque_number,remaining_cheques,status',
            'counterAccount:id,code,name_en',
            'bankTransaction:id,voucher_id,status,amount,txn_date',
            'creator:id,name_en,name_bn',
        ]);
    }

    private function loadIssue(AccountingChequeIssue $issue): AccountingChequeIssue
    {
        return $issue->fresh([
            'bankAccount:id,bank_name,account_number,account_kind',
            'chequeBook:id,book_number,start_cheque_number,end_cheque_number,remaining_cheques,status',
            'counterAccount:id,code,name_en',
            'bankTransaction:id,voucher_id,status,amount,txn_date,reversal_voucher_id',
            'creator:id,name_en,name_bn',
        ]);
    }

    public function deliverCheque(AccountingChequeIssue $issue): AccountingChequeIssue
    {
        if ($issue->status !== AccountingChequeIssue::STATUS_ISSUED) {
            $this->fail('status', 'Only issued cheques can be marked as delivered.');
        }

        $issue->update([
            'status' => AccountingChequeIssue::STATUS_DELIVERED,
            'delivered_at' => now(),
        ]);

        return $this->loadIssue($issue);
    }

    public function clearCheque(AccountingChequeIssue $issue): AccountingChequeIssue
    {
        if (! in_array($issue->status, [AccountingChequeIssue::STATUS_ISSUED, AccountingChequeIssue::STATUS_DELIVERED], true)) {
            $this->fail('status', 'Only issued or delivered cheques can be marked as cleared.');
        }

        $issue->update([
            'status' => AccountingChequeIssue::STATUS_CLEARED,
            'cleared_at' => now(),
        ]);

        return $this->loadIssue($issue);
    }

    private function linkedTransaction(AccountingChequeIssue $issue): AccountingBankTransaction
    {
        $txn = AccountingBankTransaction::where('tenant_id', $issue->tenant_id)
            ->where('id', $issue->bank_transaction_id)
            ->first();
        if (! $txn) {
            $this->fail('transaction', 'Linked bank transaction not found for this cheque.');
        }

        return $txn;
    }

    public function bounceCheque(AccountingChequeIssue $issue, array $data, ?string $userId = null): AccountingChequeIssue
    {
        if (! in_array($issue->status, [AccountingChequeIssue::STATUS_ISSUED, AccountingChequeIssue::STATUS_DELIVERED], true)) {
            $this->fail('status', 'Only issued or delivered cheques can be marked as bounced.');
        }

        $reason = trim((string) ($data['bounce_reason'] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('bounce_reason', 'Bounce reason is required.');
        }

        $bankCharge = round((float) ($data['bank_charge'] ?? 0), 2);
        if ($bankCharge < 0) {
            $this->fail('bank_charge', 'Bank charge cannot be negative.');
        }

        DB::transaction(function () use ($issue, $reason, $bankCharge, $userId) {
            $txn = $this->linkedTransaction($issue);
            $this->bank->reverseLinkedTransaction($txn, "Cheque #{$issue->cheque_number} bounced: {$reason}", $userId);

            if ($bankCharge > 0) {
                $this->bank->createAndApproveTransaction($issue->tenant_id, [
                    'bank_account_id' => $issue->bank_account_id,
                    'transaction_type' => AccountingBankTransaction::TYPE_BANK_CHARGE,
                    'txn_date' => now()->toDateString(),
                    'amount' => $bankCharge,
                    'narration' => "Bank charge for bounced cheque #{$issue->cheque_number}",
                    'reference_number' => $issue->cheque_number,
                    'related_module' => 'bank',
                ], $userId);
            }

            $issue->update([
                'status' => AccountingChequeIssue::STATUS_BOUNCED,
                'bounced_at' => now(),
                'bounce_reason' => $reason,
                'bank_charge' => $bankCharge,
            ]);

            $this->chart->alert(
                $issue->tenant_id,
                'cheque_bounced',
                "Issued cheque #{$issue->cheque_number} to {$issue->payee_name} was bounced: {$reason}",
                AccountingAlert::SEVERITY_WARNING,
                [
                    'cheque_issue_id' => $issue->id,
                    'cheque_number' => $issue->cheque_number,
                    'bank_account_id' => $issue->bank_account_id,
                    'payee_name' => $issue->payee_name,
                    'amount' => (float) $issue->amount,
                    'bank_charge' => $bankCharge,
                    'reason' => $reason,
                ]
            );
        });

        return $this->loadIssue($issue);
    }

    public function cancelCheque(AccountingChequeIssue $issue, array $data, ?string $userId = null): AccountingChequeIssue
    {
        if (! in_array($issue->status, [AccountingChequeIssue::STATUS_ISSUED, AccountingChequeIssue::STATUS_DELIVERED], true)) {
            $this->fail('status', 'Only issued or delivered cheques can be cancelled.');
        }

        $reason = trim((string) ($data['cancel_reason'] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('cancel_reason', 'Cancel reason is required.');
        }

        DB::transaction(function () use ($issue, $reason, $userId) {
            $txn = $this->linkedTransaction($issue);
            $this->bank->reverseLinkedTransaction($txn, "Cheque #{$issue->cheque_number} cancelled: {$reason}", $userId);

            $issue->update([
                'status' => AccountingChequeIssue::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ]);
        });

        return $this->loadIssue($issue);
    }

    public function staleCheque(AccountingChequeIssue $issue, array $data, ?string $userId = null): AccountingChequeIssue
    {
        if (! in_array($issue->status, [AccountingChequeIssue::STATUS_ISSUED, AccountingChequeIssue::STATUS_DELIVERED], true)) {
            $this->fail('status', 'Only issued or delivered cheques can be marked as stale.');
        }

        $reason = trim((string) ($data['reason'] ?? $data['stale_reason'] ?? 'Cheque expired/stale'));

        DB::transaction(function () use ($issue, $reason, $userId) {
            $txn = $this->linkedTransaction($issue);
            $this->bank->reverseLinkedTransaction($txn, "Cheque #{$issue->cheque_number} marked stale: {$reason}", $userId);

            $issue->update([
                'status' => AccountingChequeIssue::STATUS_STALE,
                'stale_at' => now(),
            ]);
        });

        return $this->loadIssue($issue);
    }

    public function recollectCheque(AccountingChequeIssue $issue, array $data, ?string $userId = null): AccountingChequeIssue
    {
        if ($issue->status !== AccountingChequeIssue::STATUS_BOUNCED) {
            $this->fail('status', 'Only bounced cheques can be recollected.');
        }

        $newNumber = ! empty($data['cheque_number'])
            ? $this->normalizeChequeNumber($data['cheque_number'])
            : (string) $issue->cheque_number;
        $issueDate = ! empty($data['issue_date'])
            ? Carbon::parse($data['issue_date'])->toDateString()
            : now()->toDateString();

        $book = $issue->cheque_book_id
            ? AccountingChequeBook::where('tenant_id', $issue->tenant_id)->where('id', $issue->cheque_book_id)->first()
            : null;

        if ($newNumber !== (string) $issue->cheque_number) {
            $used = $this->usedNumberSetForBank($issue->tenant_id, $issue->bank_account_id, $issue->id);
            if (isset($used[(int) $newNumber])) {
                $this->fail('cheque_number', 'This cheque number has already been issued from the selected bank account.');
            }
            if ($book) {
                $start = (int) $book->start_cheque_number;
                $end = (int) $book->end_cheque_number;
                $num = (int) $newNumber;
                if ($num < $start || $num > $end) {
                    $this->fail('cheque_number', "Cheque number must be within the cheque book range ({$start}-{$end}).");
                }
                if ($book->expiry_date && $issueDate > $book->expiry_date->toDateString()) {
                    $this->fail('issue_date', 'Issue date is after the cheque book expiry date.');
                }
            }
        }

        DB::transaction(function () use ($issue, $newNumber, $issueDate, $data, $userId) {
            $issue->update([
                'cheque_number' => $newNumber,
                'issue_date' => $issueDate,
                'status' => AccountingChequeIssue::STATUS_ISSUED,
                'delivered_at' => null,
                'cleared_at' => null,
                'bounced_at' => null,
                'bounce_reason' => null,
                'cancelled_at' => null,
                'cancel_reason' => null,
                'stale_at' => null,
                'recollection_count' => (int) $issue->recollection_count + 1,
                'recollected_at' => now(),
            ]);

            $txn = $this->bank->createAndApproveTransaction($issue->tenant_id, [
                'bank_account_id' => $issue->bank_account_id,
                'transaction_type' => AccountingBankTransaction::TYPE_CHEQUE_PAYMENT,
                'txn_date' => $issueDate,
                'amount' => round((float) $issue->amount, 2),
                'counter_account_id' => $issue->counter_account_id,
                'narration' => "Re-issued cheque #{$newNumber} issued to {$issue->payee_name}".($issue->purpose ? " - {$issue->purpose}" : ''),
                'reference_number' => $this->clean($data['reference_number'] ?? null) ?? $newNumber,
                'related_module' => $issue->related_module ?: 'bank',
                'document_path' => $issue->document_path,
                'cheque_issue_id' => $issue->id,
            ], $userId);

            $issue->update(['bank_transaction_id' => $txn->id]);

            if ($issue->cheque_book_id) {
                $book = AccountingChequeBook::where('tenant_id', $issue->tenant_id)->where('id', $issue->cheque_book_id)->first();
                if ($book) {
                    $this->refreshChequeBook($book);
                }
            }
        });

        return $this->loadIssue($issue);
    }

    // ── Cheque receipts ────────────────────────────────────────────

    private function loadReceipt(AccountingChequeReceipt $receipt): AccountingChequeReceipt
    {
        return $receipt->fresh([
            'bankAccount:id,bank_name,account_number,account_kind',
            'payerUser:id,name_en,name_bn,phone,email',
            'counterAccount:id,code,name_en',
            'bankTransaction:id,voucher_id,status,amount,txn_date,reversal_voucher_id',
            'creator:id,name_en,name_bn',
        ]);
    }

    private function validatePayerUser(string $tenantId, ?string $userId): void
    {
        if (! $userId) {
            return;
        }
        $exists = \App\Models\User::where('id', $userId)->where('tenant_id', $tenantId)->exists();
        if (! $exists) {
            $this->fail('payer_user_id', 'Payer user not found in this tenant.');
        }
    }

    public function createChequeReceipt(string $tenantId, array $data, ?string $userId = null): AccountingChequeReceipt
    {
        $payerName = trim((string) ($data['payer_name'] ?? ''));
        if ($payerName === '') {
            $this->fail('payer_name', 'Payer name is required.');
        }

        $chequeNumber = trim((string) ($data['cheque_number'] ?? ''));
        if ($chequeNumber === '') {
            $this->fail('cheque_number', 'Cheque number is required.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Amount must be greater than zero.');
        }

        $receivedDate = ! empty($data['received_date'])
            ? Carbon::parse($data['received_date'])->toDateString()
            : now()->toDateString();
        $chequeDate = ! empty($data['cheque_date']) ? Carbon::parse($data['cheque_date'])->toDateString() : null;

        $bankAccountId = $data['bank_account_id'] ?? null;
        if ($bankAccountId) {
            $bank = AccountingBankAccount::where('tenant_id', $tenantId)->where('id', $bankAccountId)->first();
            if (! $bank) {
                $this->fail('bank_account_id', 'Bank account not found.');
            }
        }

        $this->validatePayerUser($tenantId, $data['payer_user_id'] ?? null);
        $counterId = $data['counter_account_id'] ?? null;
        if ($counterId) {
            $this->validateCounterAccount($tenantId, $counterId);
        }

        $receipt = AccountingChequeReceipt::create([
            'tenant_id' => $tenantId,
            'bank_account_id' => $bankAccountId,
            'payer_name' => $payerName,
            'payer_phone' => $this->clean($data['payer_phone'] ?? null),
            'payer_email' => $this->clean($data['payer_email'] ?? null),
            'payer_user_id' => $data['payer_user_id'] ?? null,
            'payer_bank_name' => $this->clean($data['payer_bank_name'] ?? null),
            'cheque_number' => $chequeNumber,
            'cheque_date' => $chequeDate,
            'received_date' => $receivedDate,
            'amount' => $amount,
            'counter_account_id' => $counterId,
            'status' => AccountingChequeReceipt::STATUS_RECEIVED,
            'bank_charge' => 0,
            'recollection_count' => 0,
            'related_module' => $this->clean($data['related_module'] ?? null),
            'reference_number' => $this->clean($data['reference_number'] ?? null),
            'notes' => $this->clean($data['notes'] ?? null),
            'is_demo' => false,
            'created_by' => $userId,
        ]);

        return $this->loadReceipt($receipt);
    }

    public function updateChequeReceipt(AccountingChequeReceipt $receipt, array $data): AccountingChequeReceipt
    {
        if ($receipt->status !== AccountingChequeReceipt::STATUS_RECEIVED) {
            $this->fail('status', 'Only cheques in received status can be edited.');
        }

        $payerName = array_key_exists('payer_name', $data) ? trim((string) $data['payer_name']) : $receipt->payer_name;
        if ($payerName === '') {
            $this->fail('payer_name', 'Payer name is required.');
        }

        $chequeNumber = array_key_exists('cheque_number', $data) ? trim((string) $data['cheque_number']) : $receipt->cheque_number;
        if ($chequeNumber === '') {
            $this->fail('cheque_number', 'Cheque number is required.');
        }

        $amount = array_key_exists('amount', $data) ? round((float) $data['amount'], 2) : (float) $receipt->amount;
        if ($amount <= 0) {
            $this->fail('amount', 'Amount must be greater than zero.');
        }

        $bankAccountId = array_key_exists('bank_account_id', $data) ? $data['bank_account_id'] : $receipt->bank_account_id;
        if ($bankAccountId) {
            $bank = AccountingBankAccount::where('tenant_id', $receipt->tenant_id)->where('id', $bankAccountId)->first();
            if (! $bank) {
                $this->fail('bank_account_id', 'Bank account not found.');
            }
        }

        $payerUserId = array_key_exists('payer_user_id', $data) ? $data['payer_user_id'] : $receipt->payer_user_id;
        $this->validatePayerUser($receipt->tenant_id, $payerUserId);

        $counterId = array_key_exists('counter_account_id', $data) ? $data['counter_account_id'] : $receipt->counter_account_id;
        if ($counterId) {
            $this->validateCounterAccount($receipt->tenant_id, $counterId);
        }

        $receipt->fill([
            'bank_account_id' => $bankAccountId,
            'payer_name' => $payerName,
            'payer_phone' => array_key_exists('payer_phone', $data) ? $this->clean($data['payer_phone']) : $receipt->payer_phone,
            'payer_email' => array_key_exists('payer_email', $data) ? $this->clean($data['payer_email']) : $receipt->payer_email,
            'payer_user_id' => $payerUserId,
            'payer_bank_name' => array_key_exists('payer_bank_name', $data) ? $this->clean($data['payer_bank_name']) : $receipt->payer_bank_name,
            'cheque_number' => $chequeNumber,
            'cheque_date' => array_key_exists('cheque_date', $data)
                ? (! empty($data['cheque_date']) ? Carbon::parse($data['cheque_date'])->toDateString() : null)
                : $receipt->cheque_date,
            'received_date' => array_key_exists('received_date', $data) && ! empty($data['received_date'])
                ? Carbon::parse($data['received_date'])->toDateString()
                : $receipt->received_date,
            'amount' => $amount,
            'counter_account_id' => $counterId,
            'related_module' => array_key_exists('related_module', $data) ? $this->clean($data['related_module']) : $receipt->related_module,
            'reference_number' => array_key_exists('reference_number', $data) ? $this->clean($data['reference_number']) : $receipt->reference_number,
            'notes' => array_key_exists('notes', $data) ? $this->clean($data['notes']) : $receipt->notes,
        ]);
        $receipt->save();

        return $this->loadReceipt($receipt);
    }

    public function depositCheque(AccountingChequeReceipt $receipt, array $data, ?string $userId = null): AccountingChequeReceipt
    {
        if ($receipt->status !== AccountingChequeReceipt::STATUS_RECEIVED) {
            $this->fail('status', 'Only received cheques can be deposited.');
        }

        $bankAccountId = $data['bank_account_id'] ?? $receipt->bank_account_id;
        if (! $bankAccountId) {
            $this->fail('bank_account_id', 'Bank account is required to deposit the cheque.');
        }
        $bank = AccountingBankAccount::where('tenant_id', $receipt->tenant_id)->where('id', $bankAccountId)->first();
        if (! $bank) {
            $this->fail('bank_account_id', 'Bank account not found.');
        }
        if ($bank->status !== AccountingBankAccount::STATUS_ACTIVE) {
            $this->fail('bank_account_id', 'Bank account is inactive.');
        }

        $depositDate = ! empty($data['deposit_date'])
            ? Carbon::parse($data['deposit_date'])->toDateString()
            : now()->toDateString();

        $counterId = array_key_exists('counter_account_id', $data) && $data['counter_account_id'] !== null
            ? $data['counter_account_id']
            : $receipt->counter_account_id;
        if ($counterId) {
            $this->validateCounterAccount($receipt->tenant_id, $counterId, $bank->account_id);
        }

        DB::transaction(function () use ($receipt, $bank, $depositDate, $counterId, $userId) {
            $txn = $this->bank->createAndApproveTransaction($receipt->tenant_id, [
                'bank_account_id' => $bank->id,
                'transaction_type' => AccountingBankTransaction::TYPE_CHEQUE_DEPOSIT,
                'txn_date' => $depositDate,
                'amount' => round((float) $receipt->amount, 2),
                'counter_account_id' => $counterId,
                'narration' => "Cheque #{$receipt->cheque_number} received from {$receipt->payer_name} deposited",
                'reference_number' => $receipt->reference_number ?: $receipt->cheque_number,
                'related_module' => $receipt->related_module ?: 'bank',
                'cheque_receipt_id' => $receipt->id,
            ], $userId);

            $receipt->update([
                'bank_account_id' => $bank->id,
                'counter_account_id' => $counterId,
                'deposit_date' => $depositDate,
                'status' => AccountingChequeReceipt::STATUS_DEPOSITED,
                'bank_transaction_id' => $txn->id,
                'cleared_at' => null,
                'bounced_at' => null,
                'bounce_reason' => null,
            ]);
        });

        return $this->loadReceipt($receipt);
    }

    public function clearChequeReceipt(AccountingChequeReceipt $receipt): AccountingChequeReceipt
    {
        if ($receipt->status !== AccountingChequeReceipt::STATUS_DEPOSITED) {
            $this->fail('status', 'Only deposited cheques can be marked as cleared.');
        }

        $receipt->update([
            'status' => AccountingChequeReceipt::STATUS_CLEARED,
            'cleared_at' => now(),
        ]);

        return $this->loadReceipt($receipt);
    }

    public function bounceChequeReceipt(AccountingChequeReceipt $receipt, array $data, ?string $userId = null): AccountingChequeReceipt
    {
        if (! in_array($receipt->status, [AccountingChequeReceipt::STATUS_RECEIVED, AccountingChequeReceipt::STATUS_DEPOSITED], true)) {
            $this->fail('status', 'Only received or deposited cheques can be marked as bounced.');
        }

        $reason = trim((string) ($data['bounce_reason'] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('bounce_reason', 'Bounce reason is required.');
        }

        $bankCharge = round((float) ($data['bank_charge'] ?? 0), 2);
        if ($bankCharge < 0) {
            $this->fail('bank_charge', 'Bank charge cannot be negative.');
        }
        if ($bankCharge > 0 && ! $receipt->bank_account_id && empty($data['bank_account_id'])) {
            $this->fail('bank_account_id', 'Bank account is required to record a bank charge.');
        }

        DB::transaction(function () use ($receipt, $reason, $bankCharge, $data, $userId) {
            if ($receipt->bank_transaction_id) {
                $txn = AccountingBankTransaction::where('tenant_id', $receipt->tenant_id)
                    ->where('id', $receipt->bank_transaction_id)
                    ->first();
                if (! $txn) {
                    $this->fail('transaction', 'Linked bank transaction not found for this cheque.');
                }
                $this->bank->reverseLinkedTransaction($txn, "Received cheque #{$receipt->cheque_number} bounced: {$reason}", $userId);
            }

            $chargeBankId = $receipt->bank_account_id ?: ($data['bank_account_id'] ?? null);
            if ($bankCharge > 0) {
                $bank = AccountingBankAccount::where('tenant_id', $receipt->tenant_id)->where('id', $chargeBankId)->first();
                if (! $bank) {
                    $this->fail('bank_account_id', 'Bank account not found for bank charge.');
                }
                $this->bank->createAndApproveTransaction($receipt->tenant_id, [
                    'bank_account_id' => $bank->id,
                    'transaction_type' => AccountingBankTransaction::TYPE_BANK_CHARGE,
                    'txn_date' => now()->toDateString(),
                    'amount' => $bankCharge,
                    'narration' => "Bank charge for bounced cheque #{$receipt->cheque_number} from {$receipt->payer_name}",
                    'reference_number' => $receipt->cheque_number,
                    'related_module' => 'bank',
                ], $userId);
            }

            $receipt->update([
                'status' => AccountingChequeReceipt::STATUS_BOUNCED,
                'bounced_at' => now(),
                'bounce_reason' => $reason,
                'bank_charge' => $bankCharge,
                'bank_account_id' => $chargeBankId,
            ]);
        });

        $receipt = $this->loadReceipt($receipt);
        $this->notifyReceiptBounced($receipt);

        return $receipt;
    }

    private function notifyReceiptBounced(AccountingChequeReceipt $receipt): void
    {
        try {
            $context = [];
            if ($receipt->payer_user_id) {
                $context['user_ids'] = [$receipt->payer_user_id];
            }

            app(NotificationEngine::class)->trigger($receipt->tenant_id, 'accounting.cheque.bounced', [
                'cheque_number' => $receipt->cheque_number,
                'amount' => number_format((float) $receipt->amount, 2),
                'payer_name' => $receipt->payer_name,
                'bank_name' => $receipt->bankAccount?->bank_name ?? $receipt->payer_bank_name ?? '',
                'bounce_reason' => $receipt->bounce_reason ?? '',
                'bank_charge' => number_format((float) $receipt->bank_charge, 2),
                'bounce_date' => $receipt->bounced_at?->toDateString() ?? now()->toDateString(),
            ], $context);
        } catch (\Throwable $e) {
            Log::warning('Accounting cheque bounce notification failed', [
                'tenant_id' => $receipt->tenant_id,
                'cheque_receipt_id' => $receipt->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function recollectChequeReceipt(AccountingChequeReceipt $receipt, array $data, ?string $userId = null): AccountingChequeReceipt
    {
        if ($receipt->status !== AccountingChequeReceipt::STATUS_BOUNCED) {
            $this->fail('status', 'Only bounced cheques can be recollected.');
        }

        $bankAccountId = array_key_exists('bank_account_id', $data) && $data['bank_account_id']
            ? $data['bank_account_id']
            : $receipt->bank_account_id;
        if ($bankAccountId) {
            $bank = AccountingBankAccount::where('tenant_id', $receipt->tenant_id)->where('id', $bankAccountId)->first();
            if (! $bank) {
                $this->fail('bank_account_id', 'Bank account not found.');
            }
        }

        $updates = [
            'bank_account_id' => $bankAccountId,
            'status' => AccountingChequeReceipt::STATUS_RECEIVED,
            'cleared_at' => null,
            'bounced_at' => null,
            'bounce_reason' => null,
            'bank_transaction_id' => null,
            'deposit_date' => null,
            'recollection_count' => (int) $receipt->recollection_count + 1,
            'recollected_at' => now(),
        ];

        if (array_key_exists('cheque_number', $data) && trim((string) $data['cheque_number']) !== '') {
            $updates['cheque_number'] = trim((string) $data['cheque_number']);
        }
        if (array_key_exists('cheque_date', $data)) {
            $updates['cheque_date'] = ! empty($data['cheque_date']) ? Carbon::parse($data['cheque_date'])->toDateString() : null;
        }
        if (array_key_exists('received_date', $data) && ! empty($data['received_date'])) {
            $updates['received_date'] = Carbon::parse($data['received_date'])->toDateString();
        }
        if (array_key_exists('reference_number', $data)) {
            $updates['reference_number'] = $this->clean($data['reference_number']);
        }

        $receipt->update($updates);
        $receipt = $receipt->fresh();

        if (! empty($data['deposit_date'])) {
            $receipt = $this->depositCheque($receipt, $data, $userId);
        }

        return $this->loadReceipt($receipt);
    }

    // ── Cheque book expiry alerts ───────────────────────────────────

    public function notifyExpiringChequeBooks(?string $tenantId = null): array
    {
        $today = now()->startOfDay();
        $threshold = $today->copy()->addDays(30)->toDateString();
        $todayStr = $today->toDateString();

        $query = AccountingChequeBook::where('status', AccountingChequeBook::STATUS_ACTIVE)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', $threshold);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $books = $query->with('bankAccount:id,bank_name,account_number')->get();
        $alertCache = [];
        $created = 0;
        $expiredCount = 0;

        foreach ($books as $book) {
            $isExpired = $book->expiry_date && $book->expiry_date->toDateString() < $todayStr;
            $alertType = $isExpired ? 'cheque_book_expired' : 'cheque_book_expiring';

            if (! array_key_exists($book->tenant_id, $alertCache)) {
                $alertCache[$book->tenant_id] = AccountingAlert::where('tenant_id', $book->tenant_id)
                    ->whereIn('alert_type', ['cheque_book_expiring', 'cheque_book_expired'])
                    ->where('is_read', false)
                    ->get();
            }

            $exists = $alertCache[$book->tenant_id]->contains(function (AccountingAlert $a) use ($book, $todayStr) {
                return ($a->context['book_id'] ?? null) === $book->id
                    && ($a->context['alert_date'] ?? null) === $todayStr;
            });
            if ($exists) {
                if ($isExpired) {
                    $book->update(['status' => AccountingChequeBook::STATUS_EXPIRED]);
                    $expiredCount++;
                }
                continue;
            }

            $daysLeft = (int) round($today->diffInDays($book->expiry_date->copy()->startOfDay(), false));
            $message = $isExpired
                ? "Cheque book {$book->book_number} for {$book->bankAccount?->bank_name} expired on {$book->expiry_date->toDateString()}."
                : "Cheque book {$book->book_number} for {$book->bankAccount?->bank_name} will expire on {$book->expiry_date->toDateString()} ({$daysLeft} day(s) left).";

            $alert = $this->chart->alert(
                $book->tenant_id,
                $alertType,
                $message,
                $isExpired ? AccountingAlert::SEVERITY_CRITICAL : AccountingAlert::SEVERITY_WARNING,
                [
                    'book_id' => $book->id,
                    'book_number' => $book->book_number,
                    'bank_account_id' => $book->bank_account_id,
                    'bank_name' => $book->bankAccount?->bank_name,
                    'expiry_date' => $book->expiry_date->toDateString(),
                    'days_left' => max(0, $daysLeft),
                    'remaining_cheques' => $book->remaining_cheques,
                    'alert_date' => $todayStr,
                ]
            );
            $alertCache[$book->tenant_id]->push($alert);
            $created++;

            if ($isExpired) {
                $book->update(['status' => AccountingChequeBook::STATUS_EXPIRED]);
                $expiredCount++;
            }
        }

        return [
            'checked' => $books->count(),
            'alerts_created' => $created,
            'expired' => $expiredCount,
        ];
    }
}
