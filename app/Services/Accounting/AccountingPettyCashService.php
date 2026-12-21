<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingExpense;
use App\Models\AccountingPettyCashFund;
use App\Models\AccountingPettyCashReconciliation;
use App\Models\AccountingPettyCashReplenishment;
use App\Models\AccountingPettyCashRequest;
use App\Models\AccountingPettyCashVoucher;
use App\Models\AccountingVoucher;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountingPettyCashService
{
    private const PAYMENT_METHODS = ['cash', 'cheque', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'card'];

    private const VOUCHER_EXPENSE_TYPES = ['petty_cash', 'administrative', 'academic', 'maintenance', 'utility', 'other'];

    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingLedgerService $ledger,
        protected AccountingExpenseService $expenses
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function normalizePaymentMethod(?string $method): ?string
    {
        $method = strtolower(trim(str_replace([' ', '-'], '_', (string) $method)));
        if ($method === '') {
            return null;
        }

        $map = [
            'bank' => 'bank_transfer',
            'banktransfer' => 'bank_transfer',
            'net_banking' => 'bank_transfer',
            'check' => 'cheque',
        ];
        $method = $map[$method] ?? $method;

        return in_array($method, self::PAYMENT_METHODS, true) ? $method : null;
    }

    private function nextNumber(string $modelClass, string $tenantId, string $column, string $prefix): string
    {
        $numbers = $modelClass::where('tenant_id', $tenantId)
            ->where($column, 'like', $prefix.'%')
            ->pluck($column);

        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            $max = max($max, $pos !== false ? (int) substr((string) $number, $pos + 1) : 0);
        }

        return $prefix.str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    private function resolveFundAccount(AccountingPettyCashFund $fund): Account
    {
        if ($fund->account_id) {
            $account = Account::where('tenant_id', $fund->tenant_id)
                ->where('id', $fund->account_id)
                ->where('status', Account::STATUS_ACTIVE)
                ->first();
            if ($account) {
                return $account;
            }
        }

        return $this->ledger->resolveAccount($fund->tenant_id, 'petty_cash', 'asset');
    }

    // ── Funds ───────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createFund(string $tenantId, array $data, ?string $userId = null): AccountingPettyCashFund
    {
        $this->chart->ensureDefaults($tenantId);

        $imprest = round((float) ($data['imprest_amount'] ?? 0), 2);
        if ($imprest <= 0) {
            $this->fail('imprest_amount', 'Imprest amount must be greater than zero.');
        }

        $replenishmentLimit = round((float) ($data['replenishment_limit'] ?? 0), 2);
        if ($replenishmentLimit < 0) {
            $this->fail('replenishment_limit', 'Replenishment limit cannot be negative.');
        }
        if ($replenishmentLimit > $imprest) {
            $this->fail('replenishment_limit', 'Replenishment limit cannot exceed the imprest amount.');
        }

        $custodianId = $data['custodian_id'] ?? null;
        if ($custodianId) {
            $exists = User::where('tenant_id', $tenantId)->where('id', $custodianId)->exists();
            if (! $exists) {
                $this->fail('custodian_id', 'Custodian user not found for this tenant.');
            }
        }

        $paymentMethod = $this->normalizePaymentMethod($data['payment_method'] ?? 'cash') ?? 'cash';

        $account = null;
        if (! empty($data['account_id'])) {
            $account = Account::where('tenant_id', $tenantId)
                ->where('id', $data['account_id'])
                ->where('status', Account::STATUS_ACTIVE)
                ->where('account_group', 'asset')
                ->first();
            if (! $account) {
                $this->fail('account_id', 'Petty cash ledger account must be an active asset account.');
            }
        } else {
            $account = $this->ledger->resolveAccount($tenantId, 'petty_cash', 'asset');
        }

        $name = isset($data['name']) ? trim((string) $data['name']) : null;

        $fund = DB::transaction(function () use ($tenantId, $data, $userId, $imprest, $replenishmentLimit, $custodianId, $paymentMethod, $account, $name) {
            $fund = AccountingPettyCashFund::create([
                'tenant_id' => $tenantId,
                'name' => $name !== '' ? $name : 'Petty Cash Fund',
                'custodian_id' => $custodianId ?: null,
                'account_id' => $account->id,
                'imprest_amount' => $imprest,
                'replenishment_limit' => $replenishmentLimit,
                'current_balance' => $imprest,
                'status' => AccountingPettyCashFund::STATUS_ACTIVE,
                'notes' => $data['notes'] ?? null,
                'is_demo' => false,
                'created_by' => $userId ?: null,
            ]);

            $deposit = $this->ledger->depositAccountFor($tenantId, $paymentMethod);

            $voucher = $this->ledger->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                'voucher_date' => ! empty($data['opening_date']) ? Carbon::parse($data['opening_date'])->toDateString() : now()->toDateString(),
                'narration' => 'Petty cash fund setup - '.$fund->name,
                'module' => 'accounting_petty_cash',
                'reference_type' => 'petty_cash_fund',
                'reference_id' => $fund->id,
                'reference_action' => 'opening',
                'entries' => [
                    [
                        'account_id' => $account->id,
                        'debit' => $imprest,
                        'credit' => 0,
                        'description' => 'Petty cash imprest established',
                    ],
                    [
                        'account_id' => $deposit->id,
                        'debit' => 0,
                        'credit' => $imprest,
                        'description' => 'Petty cash fund sourced from '.$paymentMethod,
                    ],
                ],
                'created_by' => $userId ?: null,
                'prepared_by' => $userId ?: null,
                'approved_by' => $userId ?: null,
            ]);

            $fund->update(['opening_voucher_id' => $voucher->id]);

            return $fund;
        });

        return $this->fundDetails($fund->fresh());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateFund(AccountingPettyCashFund $fund, array $data): AccountingPettyCashFund
    {
        $updates = [];

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            $updates['name'] = $name !== '' ? $name : 'Petty Cash Fund';
        }

        if (array_key_exists('custodian_id', $data)) {
            $custodianId = $data['custodian_id'] ?: null;
            if ($custodianId) {
                $exists = User::where('tenant_id', $fund->tenant_id)->where('id', $custodianId)->exists();
                if (! $exists) {
                    $this->fail('custodian_id', 'Custodian user not found for this tenant.');
                }
            }
            $updates['custodian_id'] = $custodianId;
        }

        if (array_key_exists('replenishment_limit', $data)) {
            $limit = round((float) $data['replenishment_limit'], 2);
            if ($limit < 0) {
                $this->fail('replenishment_limit', 'Replenishment limit cannot be negative.');
            }
            if ($limit > round((float) $fund->imprest_amount, 2)) {
                $this->fail('replenishment_limit', 'Replenishment limit cannot exceed the imprest amount.');
            }
            $updates['replenishment_limit'] = $limit;
        }

        if (array_key_exists('status', $data)) {
            if (! in_array($data['status'], AccountingPettyCashFund::STATUSES, true)) {
                $this->fail('status', 'Status must be active or inactive.');
            }
            $updates['status'] = $data['status'];
        }

        if (array_key_exists('notes', $data)) {
            $updates['notes'] = $data['notes'];
        }

        if ($updates !== []) {
            $fund->update($updates);
        }

        return $this->fundDetails($fund->fresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function fundDetails(AccountingPettyCashFund $fund): array
    {
        $fund->loadMissing(['custodian:id,name_bn,name_en,phone', 'account:id,code,name_en', 'openingVoucher:id,voucher_number,voucher_date,status']);

        $imprest = round((float) $fund->imprest_amount, 2);
        $balance = round((float) $fund->current_balance, 2);
        $spent = round(max($imprest - $balance, 0), 2);
        $limit = round((float) $fund->replenishment_limit, 2);

        $pendingReplenishment = round((float) AccountingPettyCashReplenishment::where('tenant_id', $fund->tenant_id)
            ->where('fund_id', $fund->id)
            ->where('status', AccountingPettyCashReplenishment::STATUS_PENDING)
            ->sum('amount'), 2);

        $needsReplenishment = $spent > 0
            && ($limit <= 0 ? $balance <= 0 : $spent >= $limit);

        $summary = [
            'imprest_amount' => $imprest,
            'current_balance' => $balance,
            'spent_amount' => $spent,
            'replenishment_limit' => $limit,
            'refillable_amount' => round(max($spent - $pendingReplenishment, 0), 2),
            'pending_replenishment_amount' => $pendingReplenishment,
            'needs_replenishment' => $needsReplenishment && $pendingReplenishment <= 0,
            'pending_requests' => AccountingPettyCashRequest::where('tenant_id', $fund->tenant_id)
                ->where('fund_id', $fund->id)
                ->where('status', AccountingPettyCashRequest::STATUS_PENDING)
                ->count(),
            'voucher_count' => AccountingPettyCashVoucher::where('tenant_id', $fund->tenant_id)->where('fund_id', $fund->id)->count(),
        ];

        return [
            'fund' => $fund,
            'summary' => $summary,
        ];
    }

    // ── Requests ────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createRequest(string $tenantId, array $data, ?string $userId = null): AccountingPettyCashRequest
    {
        $this->chart->ensureDefaults($tenantId);

        $fund = AccountingPettyCashFund::where('tenant_id', $tenantId)->where('id', $data['fund_id'] ?? null)->first();
        if (! $fund) {
            $this->fail('fund_id', 'Petty cash fund not found.');
        }
        if ($fund->status !== AccountingPettyCashFund::STATUS_ACTIVE) {
            $this->fail('fund_id', 'Petty cash fund is inactive.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Request amount must be greater than zero.');
        }
        if ($amount - round((float) $fund->current_balance, 2) > 0.004) {
            $this->fail('amount', 'Request amount exceeds the available petty cash balance ('.number_format((float) $fund->current_balance, 2, '.', '').').');
        }

        $purpose = trim((string) ($data['purpose'] ?? ''));
        if ($purpose === '') {
            $this->fail('purpose', 'Purpose is required.');
        }

        $approverId = $data['approver_id'] ?? $data['approver_user_id'] ?? null;
        if ($approverId) {
            $exists = User::where('tenant_id', $tenantId)->where('id', $approverId)->exists();
            if (! $exists) {
                $this->fail('approver_id', 'Approver user not found for this tenant.');
            }
        }

        $request = AccountingPettyCashRequest::create([
            'tenant_id' => $tenantId,
            'fund_id' => $fund->id,
            'request_number' => $this->nextNumber(AccountingPettyCashRequest::class, $tenantId, 'request_number', 'PCREQ-'.now()->format('Y').'-'),
            'amount' => $amount,
            'purpose' => $purpose,
            'approver_id' => $approverId ?: null,
            'requested_by' => $userId ?: null,
            'status' => AccountingPettyCashRequest::STATUS_PENDING,
            'is_demo' => false,
            'created_by' => $userId ?: null,
        ]);

        return $request->fresh(['fund:id,name,imprest_amount,current_balance,status', 'approver:id,name_bn,name_en']);
    }

    public function approveRequest(AccountingPettyCashRequest $request, ?string $userId = null): AccountingPettyCashRequest
    {
        if ($request->status !== AccountingPettyCashRequest::STATUS_PENDING) {
            $this->fail('status', 'Only pending petty cash requests can be approved.');
        }

        $request->update([
            'status' => AccountingPettyCashRequest::STATUS_APPROVED,
            'approved_by' => $userId ?: null,
            'approved_at' => now(),
            'rejection_reason' => null,
        ]);

        return $request->fresh(['fund:id,name,imprest_amount,current_balance,status', 'approver:id,name_bn,name_en', 'approvedBy:id,name_bn,name_en']);
    }

    public function issueRequest(AccountingPettyCashRequest $request, ?string $userId = null): AccountingPettyCashRequest
    {
        if ($request->status !== AccountingPettyCashRequest::STATUS_APPROVED) {
            $this->fail('status', 'Only approved petty cash requests can be issued.');
        }
        if ($request->issued_at) {
            $this->fail('status', 'Petty cash for this request has already been issued.');
        }

        $issued = DB::transaction(function () use ($request, $userId) {
            $fund = AccountingPettyCashFund::where('tenant_id', $request->tenant_id)
                ->where('id', $request->fund_id)
                ->lockForUpdate()
                ->first();
            if (! $fund) {
                $this->fail('fund_id', 'Petty cash fund not found.');
            }
            if ($fund->status !== AccountingPettyCashFund::STATUS_ACTIVE) {
                $this->fail('fund_id', 'Petty cash fund is inactive.');
            }

            $amount = round((float) $request->amount, 2);
            if ($amount - round((float) $fund->current_balance, 2) > 0.004) {
                $this->fail('amount', 'Insufficient petty cash balance ('.number_format((float) $fund->current_balance, 2, '.', '').') to issue this request.');
            }

            $fund->update([
                'current_balance' => round((float) $fund->current_balance - $amount, 2),
            ]);

            $request->update([
                'issued_at' => now(),
                'approved_by' => $request->approved_by ?: ($userId ?: null),
            ]);

            return $request->refresh();
        });

        return $issued->fresh(['fund:id,name,imprest_amount,current_balance,status', 'approver:id,name_bn,name_en', 'approvedBy:id,name_bn,name_en']);
    }

    public function rejectRequest(AccountingPettyCashRequest $request, ?string $userId = null, ?string $reason = null): AccountingPettyCashRequest
    {
        if ($request->status !== AccountingPettyCashRequest::STATUS_PENDING) {
            $this->fail('status', 'Only pending petty cash requests can be rejected.');
        }

        $reason = $reason !== null ? trim($reason) : null;

        $request->update([
            'status' => AccountingPettyCashRequest::STATUS_REJECTED,
            'approved_by' => $userId ?: null,
            'approved_at' => now(),
            'rejection_reason' => $reason !== '' ? $reason : null,
        ]);

        return $request->fresh(['fund:id,name,imprest_amount,current_balance,status', 'approver:id,name_bn,name_en', 'approvedBy:id,name_bn,name_en']);
    }

    // ── Vouchers ────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function submitVoucher(string $tenantId, array $data, ?string $userId = null): AccountingPettyCashVoucher
    {
        $this->chart->ensureDefaults($tenantId);

        $fund = AccountingPettyCashFund::where('tenant_id', $tenantId)->where('id', $data['fund_id'] ?? null)->first();
        if (! $fund) {
            $this->fail('fund_id', 'Petty cash fund not found.');
        }
        if ($fund->status !== AccountingPettyCashFund::STATUS_ACTIVE) {
            $this->fail('fund_id', 'Petty cash fund is inactive.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Voucher amount must be greater than zero.');
        }

        $purpose = trim((string) ($data['purpose'] ?? ''));
        if ($purpose === '') {
            $this->fail('purpose', 'Purpose is required.');
        }

        $voucherDate = ! empty($data['voucher_date']) ? Carbon::parse($data['voucher_date'])->toDateString() : now()->toDateString();
        $receiptPath = isset($data['receipt_path']) ? trim((string) $data['receipt_path']) : null;

        $expenseType = (string) ($data['expense_type'] ?? AccountingExpense::TYPE_PETTY_CASH);
        if (! in_array($expenseType, self::VOUCHER_EXPENSE_TYPES, true)) {
            $this->fail('expense_type', 'Expense type must be one of: '.implode(', ', self::VOUCHER_EXPENSE_TYPES).'.');
        }
        $category = isset($data['category']) ? strtolower(trim((string) $data['category'])) : null;
        $category = $category !== '' ? $category : null;
        $maintenanceType = isset($data['maintenance_type']) ? strtolower(trim((string) $data['maintenance_type'])) : null;
        $maintenanceType = $maintenanceType !== '' ? $maintenanceType : null;
        if ($maintenanceType !== null && ! in_array($maintenanceType, AccountingExpense::MAINTENANCE_TYPES, true)) {
            $this->fail('maintenance_type', 'Maintenance type must be one of: '.implode(', ', AccountingExpense::MAINTENANCE_TYPES).'.');
        }

        if (! empty($data['expense_account_id'])) {
            $expenseAccount = Account::where('tenant_id', $tenantId)
                ->where('id', $data['expense_account_id'])
                ->where('status', Account::STATUS_ACTIVE)
                ->where('account_group', 'expense')
                ->first();
            if (! $expenseAccount) {
                $this->fail('expense_account_id', 'Expense account not found or is not an active expense account.');
            }
        } else {
            $expenseAccount = $this->expenses->resolveExpenseAccount($tenantId, $expenseType, $category, $maintenanceType);
        }

        $requestId = $data['request_id'] ?? null;
        $actor = $userId ?: null;

        $voucher = DB::transaction(function () use ($tenantId, $fund, $data, $requestId, $amount, $purpose, $voucherDate, $receiptPath, $expenseType, $category, $maintenanceType, $expenseAccount, $actor) {
            $lockedFund = AccountingPettyCashFund::where('tenant_id', $tenantId)
                ->where('id', $fund->id)
                ->lockForUpdate()
                ->first();
            if (! $lockedFund) {
                $this->fail('fund_id', 'Petty cash fund not found.');
            }
            if ($lockedFund->status !== AccountingPettyCashFund::STATUS_ACTIVE) {
                $this->fail('fund_id', 'Petty cash fund is inactive.');
            }

            $request = null;
            if ($requestId) {
                $request = AccountingPettyCashRequest::where('tenant_id', $tenantId)
                    ->where('id', $requestId)
                    ->lockForUpdate()
                    ->first();
                if (! $request || $request->fund_id !== $lockedFund->id) {
                    $this->fail('request_id', 'Petty cash request not found for the selected fund.');
                }
                if ($request->status !== AccountingPettyCashRequest::STATUS_APPROVED) {
                    $this->fail('request_id', 'Linked petty cash request must be approved before submitting a voucher.');
                }

                if ($request->issued_at) {
                    $alreadyVouchered = round((float) AccountingPettyCashVoucher::where('tenant_id', $tenantId)
                        ->where('request_id', $request->id)
                        ->sum('amount'), 2);
                    if (round($alreadyVouchered + $amount, 2) - (float) $request->amount > 0.004) {
                        $this->fail('amount', 'Voucher amount exceeds the approved petty cash request amount.');
                    }
                } else {
                    if ($amount - (float) $request->amount > 0.004) {
                        $this->fail('amount', 'Voucher amount exceeds the approved petty cash request amount.');
                    }
                    if ($amount - round((float) $lockedFund->current_balance, 2) > 0.004) {
                        $this->fail('amount', 'Insufficient petty cash balance ('.number_format((float) $lockedFund->current_balance, 2, '.', '').').');
                    }
                    $lockedFund->update([
                        'current_balance' => round((float) $lockedFund->current_balance - $amount, 2),
                    ]);
                    $request->update(['issued_at' => now()]);
                }
            } else {
                if ($amount - round((float) $lockedFund->current_balance, 2) > 0.004) {
                    $this->fail('amount', 'Insufficient petty cash balance ('.number_format((float) $lockedFund->current_balance, 2, '.', '').').');
                }
                $lockedFund->update([
                    'current_balance' => round((float) $lockedFund->current_balance - $amount, 2),
                ]);
            }

            $voucherNumber = $this->nextNumber(AccountingPettyCashVoucher::class, $tenantId, 'voucher_number', 'PCV-'.now()->format('Y').'-');

            $voucher = AccountingPettyCashVoucher::create([
                'tenant_id' => $tenantId,
                'fund_id' => $lockedFund->id,
                'request_id' => $request?->id,
                'expense_id' => null,
                'voucher_number' => $voucherNumber,
                'voucher_date' => $voucherDate,
                'amount' => $amount,
                'purpose' => $purpose,
                'receipt_path' => $receiptPath !== '' ? $receiptPath : null,
                'expense_account_id' => $expenseAccount->id,
                'voucher_id' => null,
                'is_demo' => false,
                'created_by' => $actor,
            ]);

            $fundAccount = $this->resolveFundAccount($lockedFund);

            $ledgerVoucher = $this->ledger->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => AccountingVoucher::TYPE_PAYMENT,
                'voucher_date' => $voucherDate,
                'narration' => 'Petty cash voucher - '.$voucherNumber.' - '.$purpose,
                'module' => 'accounting_petty_cash',
                'reference_type' => 'petty_cash_voucher',
                'reference_id' => $voucher->id,
                'reference_action' => 'submit',
                'entries' => [
                    [
                        'account_id' => $expenseAccount->id,
                        'debit' => $amount,
                        'credit' => 0,
                        'description' => 'Petty cash expense - '.$purpose,
                    ],
                    [
                        'account_id' => $fundAccount->id,
                        'debit' => 0,
                        'credit' => $amount,
                        'description' => 'Petty cash paid - '.$voucherNumber,
                    ],
                ],
                'created_by' => $actor,
                'prepared_by' => $actor,
                'approved_by' => $actor,
            ]);

            $expense = AccountingExpense::create([
                'tenant_id' => $tenantId,
                'expense_number' => $this->expenses->nextExpenseNumber($tenantId),
                'expense_type' => $expenseType,
                'category' => $category,
                'maintenance_type' => $maintenanceType,
                'expense_date' => $voucherDate,
                'amount' => $amount,
                'description' => $purpose,
                'payment_method' => 'cash',
                'reference_number' => $voucherNumber,
                'invoice_path' => $receiptPath !== '' ? $receiptPath : null,
                'account_id' => $expenseAccount->id,
                'liability_account_id' => null,
                'petty_cash_fund_id' => $lockedFund->id,
                'source_type' => 'petty_cash_voucher',
                'source_id' => $voucher->id,
                'status' => AccountingExpense::STATUS_PAID,
                'submitted_at' => now(),
                'approved_by' => $actor,
                'approved_at' => now(),
                'voucher_id' => $ledgerVoucher->id,
                'paid_by' => $actor,
                'paid_at' => Carbon::parse($voucherDate),
                'payment_reference' => $voucherNumber,
                'payment_voucher_id' => $ledgerVoucher->id,
                'notes' => 'Recorded from petty cash voucher '.$voucherNumber,
                'is_demo' => false,
                'created_by' => $actor,
            ]);

            $voucher->update([
                'expense_id' => $expense->id,
                'voucher_id' => $ledgerVoucher->id,
            ]);

            return $voucher->fresh([
                'fund:id,name,imprest_amount,current_balance,status',
                'request:id,request_number,amount,purpose,status,issued_at',
                'expense:id,expense_number,expense_type,category,amount,status,expense_date',
                'expenseAccount:id,code,name_en',
                'voucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
            ]);
        });

        return $voucher;
    }

    // ── Replenishments ──────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createReplenishment(string $tenantId, array $data, ?string $userId = null): AccountingPettyCashReplenishment
    {
        $this->chart->ensureDefaults($tenantId);

        $fund = AccountingPettyCashFund::where('tenant_id', $tenantId)->where('id', $data['fund_id'] ?? null)->first();
        if (! $fund) {
            $this->fail('fund_id', 'Petty cash fund not found.');
        }
        if ($fund->status !== AccountingPettyCashFund::STATUS_ACTIVE) {
            $this->fail('fund_id', 'Petty cash fund is inactive.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Replenishment amount must be greater than zero.');
        }

        $imprest = round((float) $fund->imprest_amount, 2);
        $balance = round((float) $fund->current_balance, 2);
        $pending = round((float) AccountingPettyCashReplenishment::where('tenant_id', $tenantId)
            ->where('fund_id', $fund->id)
            ->where('status', AccountingPettyCashReplenishment::STATUS_PENDING)
            ->sum('amount'), 2);

        $refillable = round(max($imprest - $balance - $pending, 0), 2);
        if ($refillable <= 0.004) {
            $this->fail('amount', 'No refillable amount available. The fund is at full imprest or already has a pending replenishment.');
        }
        if ($amount - $refillable > 0.004) {
            $this->fail('amount', 'Replenishment amount exceeds the refillable amount ('.number_format($refillable, 2, '.', '').').');
        }

        $paymentMethod = $this->normalizePaymentMethod($data['payment_method'] ?? 'cash') ?? 'cash';
        $requestDate = ! empty($data['request_date']) ? Carbon::parse($data['request_date'])->toDateString() : now()->toDateString();

        $replenishment = AccountingPettyCashReplenishment::create([
            'tenant_id' => $tenantId,
            'fund_id' => $fund->id,
            'replenishment_number' => $this->nextNumber(AccountingPettyCashReplenishment::class, $tenantId, 'replenishment_number', 'PCREP-'.now()->format('Y').'-'),
            'amount' => $amount,
            'request_date' => $requestDate,
            'status' => AccountingPettyCashReplenishment::STATUS_PENDING,
            'payment_method' => $paymentMethod,
            'reference_number' => $data['reference_number'] ?? null,
            'notes' => $data['notes'] ?? null,
            'is_demo' => false,
            'created_by' => $userId ?: null,
        ]);

        return $replenishment->fresh(['fund:id,name,imprest_amount,current_balance,status', 'approver:id,name_bn,name_en', 'voucher:id,voucher_number,voucher_type,voucher_date,status']);
    }

    public function approveReplenishment(AccountingPettyCashReplenishment $replenishment, ?string $userId = null): AccountingPettyCashReplenishment
    {
        if ($replenishment->status !== AccountingPettyCashReplenishment::STATUS_PENDING) {
            $this->fail('status', 'Only pending replenishments can be approved.');
        }

        $approved = DB::transaction(function () use ($replenishment, $userId) {
            $fund = AccountingPettyCashFund::where('tenant_id', $replenishment->tenant_id)
                ->where('id', $replenishment->fund_id)
                ->lockForUpdate()
                ->first();
            if (! $fund) {
                $this->fail('fund_id', 'Petty cash fund not found.');
            }
            if ($fund->status !== AccountingPettyCashFund::STATUS_ACTIVE) {
                $this->fail('fund_id', 'Petty cash fund is inactive.');
            }

            $amount = round((float) $replenishment->amount, 2);
            $imprest = round((float) $fund->imprest_amount, 2);
            $balance = round((float) $fund->current_balance, 2);

            if (round($balance + $amount, 2) - $imprest > 0.004) {
                $this->fail(
                    'amount',
                    'Replenishment would exceed the imprest amount. Maximum refill allowed is '.number_format(max($imprest - $balance, 0), 2, '.', '').'.'
                );
            }

            $paymentMethod = $this->normalizePaymentMethod($replenishment->payment_method ?? 'cash') ?? 'cash';
            $fundAccount = $this->resolveFundAccount($fund);
            $deposit = $this->ledger->depositAccountFor($replenishment->tenant_id, $paymentMethod);
            $voucherDate = $replenishment->request_date?->toDateString() ?? now()->toDateString();

            $voucher = $this->ledger->postVoucher([
                'tenant_id' => $replenishment->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_CONTRA,
                'voucher_date' => $voucherDate,
                'narration' => 'Petty cash replenishment - '.$replenishment->replenishment_number,
                'module' => 'accounting_petty_cash',
                'reference_type' => 'petty_cash_replenishment',
                'reference_id' => $replenishment->id,
                'reference_action' => 'approve',
                'entries' => [
                    [
                        'account_id' => $fundAccount->id,
                        'debit' => $amount,
                        'credit' => 0,
                        'description' => 'Petty cash fund replenished - '.$replenishment->replenishment_number,
                    ],
                    [
                        'account_id' => $deposit->id,
                        'debit' => 0,
                        'credit' => $amount,
                        'description' => 'Replenishment funded from '.$paymentMethod,
                    ],
                ],
                'created_by' => $userId ?: null,
                'prepared_by' => $userId ?: null,
                'approved_by' => $userId ?: null,
            ]);

            $fund->update([
                'current_balance' => round($balance + $amount, 2),
            ]);

            $replenishment->update([
                'status' => AccountingPettyCashReplenishment::STATUS_APPROVED,
                'approved_by' => $userId ?: null,
                'approved_at' => now(),
                'rejection_reason' => null,
                'voucher_id' => $voucher->id,
            ]);

            return $replenishment->refresh();
        });

        return $approved->fresh(['fund:id,name,imprest_amount,current_balance,status', 'approver:id,name_bn,name_en', 'voucher:id,voucher_number,voucher_type,voucher_date,status,total_debit,total_credit']);
    }

    public function rejectReplenishment(AccountingPettyCashReplenishment $replenishment, ?string $userId, string $reason): AccountingPettyCashReplenishment
    {
        if ($replenishment->status !== AccountingPettyCashReplenishment::STATUS_PENDING) {
            $this->fail('status', 'Only pending replenishments can be rejected.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Rejection reason is mandatory.');
        }

        $replenishment->update([
            'status' => AccountingPettyCashReplenishment::STATUS_REJECTED,
            'approved_by' => $userId ?: null,
            'approved_at' => now(),
            'rejection_reason' => $reason,
        ]);

        return $replenishment->fresh(['fund:id,name,imprest_amount,current_balance,status', 'approver:id,name_bn,name_en']);
    }

    // ── Reconciliation ──────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function reconcile(string $tenantId, array $data, ?string $userId = null): AccountingPettyCashReconciliation
    {
        $fund = AccountingPettyCashFund::where('tenant_id', $tenantId)->where('id', $data['fund_id'] ?? null)->first();
        if (! $fund) {
            $this->fail('fund_id', 'Petty cash fund not found.');
        }

        $physical = round((float) ($data['physical_cash'] ?? 0), 2);
        if ($physical < 0) {
            $this->fail('physical_cash', 'Physical cash cannot be negative.');
        }

        $reconciliationDate = ! empty($data['reconciliation_date']) ? Carbon::parse($data['reconciliation_date'])->toDateString() : now()->toDateString();

        $reconciliation = DB::transaction(function () use ($tenantId, $fund, $physical, $reconciliationDate, $data, $userId) {
            $lockedFund = AccountingPettyCashFund::where('tenant_id', $tenantId)
                ->where('id', $fund->id)
                ->lockForUpdate()
                ->first();
            if (! $lockedFund) {
                $this->fail('fund_id', 'Petty cash fund not found.');
            }

            $bookBalance = round((float) $lockedFund->current_balance, 2);
            $discrepancy = round($physical - $bookBalance, 2);

            $reconciliation = AccountingPettyCashReconciliation::create([
                'tenant_id' => $tenantId,
                'fund_id' => $lockedFund->id,
                'reconciliation_date' => $reconciliationDate,
                'book_balance' => $bookBalance,
                'physical_cash' => $physical,
                'discrepancy' => $discrepancy,
                'notes' => $data['notes'] ?? null,
                'reconciled_by' => $userId ?: null,
                'is_demo' => false,
                'created_by' => $userId ?: null,
            ]);

            if (abs($discrepancy) > 0.004) {
                $this->chart->alert(
                    $tenantId,
                    'petty_cash_discrepancy',
                    'Petty cash discrepancy in '.($lockedFund->name ?: 'fund').': book balance '.number_format($bookBalance, 2, '.', '')
                        .' vs physical cash '.number_format($physical, 2, '.', '').' (difference '.number_format($discrepancy, 2, '.', '').').',
                    AccountingAlert::SEVERITY_WARNING,
                    [
                        'fund_id' => $lockedFund->id,
                        'fund_name' => $lockedFund->name,
                        'reconciliation_id' => $reconciliation->id,
                        'reconciliation_date' => $reconciliationDate,
                        'book_balance' => $bookBalance,
                        'physical_cash' => $physical,
                        'discrepancy' => $discrepancy,
                    ]
                );
            }

            return $reconciliation;
        });

        return $reconciliation->fresh(['fund:id,name,imprest_amount,current_balance,status']);
    }
}
