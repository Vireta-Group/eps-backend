<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingBankAccount;
use App\Models\AccountingBankReconciliation;
use App\Models\AccountingBankReconciliationItem;
use App\Models\AccountingBankStatement;
use App\Models\AccountingBankStatementLine;
use App\Models\AccountingBankTransaction;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherEntry;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AccountingBankService
{
    public const DEFAULT_COUNTERS = [
        AccountingBankTransaction::TYPE_DEPOSIT => 'other_income',
        AccountingBankTransaction::TYPE_WITHDRAWAL => 'administrative_expense',
        AccountingBankTransaction::TYPE_BANK_CHARGE => 'bank_charge',
        AccountingBankTransaction::TYPE_INTEREST_RECEIVED => 'bank_interest',
        AccountingBankTransaction::TYPE_CHEQUE_DEPOSIT => 'other_income',
        AccountingBankTransaction::TYPE_CHEQUE_PAYMENT => 'administrative_expense',
    ];

    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingLedgerService $ledger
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

    // ── Bank accounts ──────────────────────────────────────────────

    public function directionForType(string $type): string
    {
        return match ($type) {
            AccountingBankTransaction::TYPE_DEPOSIT,
            AccountingBankTransaction::TYPE_INTEREST_RECEIVED,
            AccountingBankTransaction::TYPE_CHEQUE_DEPOSIT => AccountingBankTransaction::DIRECTION_DEBIT,
            AccountingBankTransaction::TYPE_WITHDRAWAL,
            AccountingBankTransaction::TYPE_BANK_CHARGE,
            AccountingBankTransaction::TYPE_CHEQUE_PAYMENT,
            AccountingBankTransaction::TYPE_BANK_TRANSFER => AccountingBankTransaction::DIRECTION_CREDIT,
            default => throw ValidationException::withMessages([
                'transaction_type' => 'Unsupported bank transaction type.',
            ]),
        };
    }

    private function isAccountFreeForBank(Account $account, string $tenantId): bool
    {
        if (AccountingBankAccount::where('tenant_id', $tenantId)->where('account_id', $account->id)->exists()) {
            return false;
        }
        if (AccountingVoucherEntry::where('tenant_id', $tenantId)->where('account_id', $account->id)->exists()) {
            return false;
        }

        return round((float) $account->opening_balance, 2) === 0.0;
    }

    private function resolveBankGlAccount(
        string $tenantId,
        string $kind,
        ?string $provider,
        string $bankName,
        string $accountNumber,
        array $data,
        ?string $userId
    ): Account {
        if (! empty($data['account_id'])) {
            $account = Account::where('tenant_id', $tenantId)->where('id', $data['account_id'])->first();
            if (! $account) {
                $this->fail('account_id', 'Linked chart account not found.');
            }
            if ($account->account_group !== 'asset') {
                $this->fail('account_id', 'Linked chart account must be an asset account.');
            }
            if ($account->status !== Account::STATUS_ACTIVE) {
                $this->fail('account_id', 'Linked chart account is inactive.');
            }
            if (AccountingBankAccount::where('tenant_id', $tenantId)->where('account_id', $account->id)->exists()) {
                $this->fail('account_id', 'This chart account is already linked to another bank/mobile account.');
            }
            if (AccountingVoucherEntry::where('tenant_id', $tenantId)->where('account_id', $account->id)->exists()) {
                $this->fail('account_id', 'Linked chart account already has ledger entries.');
            }
            if (round((float) $account->opening_balance, 2) !== 0.0) {
                $this->fail('account_id', 'Linked chart account must have zero opening balance.');
            }

            return $account;
        }

        if ($kind === AccountingBankAccount::KIND_MOBILE) {
            $mappingKey = 'asset_mobile_'.$provider;
            $definitions = $this->chart->defaultMappings();
            $defaultCode = $definitions[$mappingKey]['account_code'] ?? null;
            if ($defaultCode) {
                $default = Account::where('tenant_id', $tenantId)->where('code', $defaultCode)->first();
                if ($default && $default->status === Account::STATUS_ACTIVE && $this->isAccountFreeForBank($default, $tenantId)) {
                    return $default;
                }
            }

            $parent = Account::where('tenant_id', $tenantId)->where('code', '1130')->first();
            if (! $parent) {
                $this->fail('account_kind', 'Mobile banking parent account (1130) is missing in the chart of accounts.');
            }

            $name = ucfirst((string) $provider).' - '.$accountNumber;

            return $this->chart->createAccount($tenantId, [
                'parent_id' => $parent->id,
                'name_en' => mb_substr($name, 0, 200),
                'account_group' => 'asset',
                'account_category' => 'Current Asset',
                'sub_category' => 'Mobile Banking',
                'account_type' => Account::TYPE_DEBIT_NORMAL,
                'status' => Account::STATUS_ACTIVE,
            ], $userId);
        }

        $parent = Account::where('tenant_id', $tenantId)->where('code', '1120')->first();
        if (! $parent) {
            $this->fail('account_kind', 'Bank accounts parent account (1120) is missing in the chart of accounts.');
        }

        $name = 'Bank - '.$bankName.' - '.$accountNumber;

        return $this->chart->createAccount($tenantId, [
            'parent_id' => $parent->id,
            'name_en' => mb_substr($name, 0, 200),
            'account_group' => 'asset',
            'account_category' => 'Current Asset',
            'sub_category' => 'Bank',
            'account_type' => Account::TYPE_DEBIT_NORMAL,
            'status' => Account::STATUS_ACTIVE,
        ], $userId);
    }

    public function createBankAccount(string $tenantId, array $data, ?string $userId = null): AccountingBankAccount
    {
        $this->chart->ensureDefaults($tenantId);

        $kind = (string) ($data['account_kind'] ?? AccountingBankAccount::KIND_BANK);
        if (! in_array($kind, AccountingBankAccount::KINDS, true)) {
            $this->fail('account_kind', 'Account kind must be bank or mobile_banking.');
        }

        $bankName = trim((string) ($data['bank_name'] ?? ''));
        if ($bankName === '') {
            $this->fail('bank_name', 'Bank / provider name is required.');
        }

        $accountNumber = trim((string) ($data['account_number'] ?? ''));
        if ($accountNumber === '') {
            $this->fail('account_number', 'Account number is required.');
        }
        if (AccountingBankAccount::where('tenant_id', $tenantId)->where('account_number', $accountNumber)->exists()) {
            $this->fail('account_number', 'This account number is already registered.');
        }

        $accountType = (string) ($data['account_type'] ?? ($kind === AccountingBankAccount::KIND_MOBILE ? 'merchant' : 'current'));
        if (! in_array($accountType, AccountingBankAccount::TYPES, true)) {
            $this->fail('account_type', 'Account type must be current, savings, fixed_deposit or merchant.');
        }

        $provider = null;
        if ($kind === AccountingBankAccount::KIND_MOBILE) {
            $provider = strtolower(trim((string) ($data['mobile_provider'] ?? '')));
            if (! in_array($provider, AccountingBankAccount::MOBILE_PROVIDERS, true)) {
                $this->fail('mobile_provider', 'Mobile provider must be bkash, nagad or rocket.');
            }
        }

        $status = (string) ($data['status'] ?? AccountingBankAccount::STATUS_ACTIVE);
        if (! in_array($status, AccountingBankAccount::STATUSES, true)) {
            $this->fail('status', 'Status must be active or inactive.');
        }

        $opening = round((float) ($data['opening_balance'] ?? 0), 2);
        if ($opening < 0) {
            $this->fail('opening_balance', 'Opening balance cannot be negative.');
        }

        $openingDate = ! empty($data['opening_date'])
            ? Carbon::parse($data['opening_date'])->toDateString()
            : now()->toDateString();

        $bank = DB::transaction(function () use ($tenantId, $kind, $provider, $bankName, $accountNumber, $accountType, $status, $opening, $openingDate, $data, $userId) {
            $gl = $this->resolveBankGlAccount($tenantId, $kind, $provider, $bankName, $accountNumber, $data, $userId);

            $bank = AccountingBankAccount::create([
                'tenant_id' => $tenantId,
                'account_id' => $gl->id,
                'account_kind' => $kind,
                'bank_name' => $bankName,
                'branch_name' => $this->clean($data['branch_name'] ?? null),
                'account_number' => $accountNumber,
                'account_name' => $this->clean($data['account_name'] ?? null),
                'account_type' => $accountType,
                'routing_number' => $this->clean($data['routing_number'] ?? null),
                'swift_code' => $this->clean($data['swift_code'] ?? null),
                'mobile_provider' => $provider,
                'opening_balance' => $opening,
                'opening_date' => $openingDate,
                'current_balance' => $opening,
                'status' => $status,
                'notes' => $this->clean($data['notes'] ?? null),
                'is_demo' => false,
                'created_by' => $userId,
            ]);

            if ($opening > 0) {
                $capital = $this->ledger->resolveAccount($tenantId, 'opening_capital', 'equity');
                $this->ledger->postVoucher([
                    'tenant_id' => $tenantId,
                    'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                    'voucher_date' => $openingDate,
                    'narration' => "Opening balance for {$bankName} ({$accountNumber})",
                    'module' => 'bank',
                    'reference_type' => 'bank_account',
                    'reference_id' => $bank->id,
                    'reference_action' => 'opening',
                    'entries' => [
                        [
                            'account_id' => $gl->id,
                            'debit' => $opening,
                            'credit' => 0,
                            'description' => 'Bank opening balance',
                        ],
                        [
                            'account_id' => $capital->id,
                            'debit' => 0,
                            'credit' => $opening,
                            'description' => 'Opening capital',
                        ],
                    ],
                    'created_by' => $userId,
                    'prepared_by' => $userId,
                    'approved_by' => $userId,
                ]);
            }

            $bank->current_balance = $this->computeBalance($bank);
            $bank->save();

            return $bank;
        });

        return $bank->fresh(['account', 'creator']);
    }

    public function updateBankAccount(AccountingBankAccount $bank, array $data): AccountingBankAccount
    {
        if (array_key_exists('account_id', $data) && $data['account_id'] && $data['account_id'] !== $bank->account_id) {
            $this->fail('account_id', 'Linked chart account cannot be changed after creation.');
        }
        if (array_key_exists('opening_balance', $data) && $data['opening_balance'] !== null
            && round((float) $data['opening_balance'], 2) !== round((float) $bank->opening_balance, 2)) {
            $this->fail('opening_balance', 'Opening balance cannot be changed after creation.');
        }
        if (array_key_exists('account_kind', $data) && $data['account_kind'] !== $bank->account_kind) {
            $this->fail('account_kind', 'Account kind cannot be changed after creation.');
        }

        $bankName = array_key_exists('bank_name', $data) ? trim((string) $data['bank_name']) : $bank->bank_name;
        if ($bankName === '') {
            $this->fail('bank_name', 'Bank / provider name is required.');
        }

        $accountNumber = array_key_exists('account_number', $data) ? trim((string) $data['account_number']) : $bank->account_number;
        if ($accountNumber === '') {
            $this->fail('account_number', 'Account number is required.');
        }
        if (AccountingBankAccount::where('tenant_id', $bank->tenant_id)
            ->where('account_number', $accountNumber)
            ->where('id', '!=', $bank->id)
            ->exists()) {
            $this->fail('account_number', 'This account number is already registered.');
        }

        $accountType = (string) ($data['account_type'] ?? $bank->account_type);
        if (! in_array($accountType, AccountingBankAccount::TYPES, true)) {
            $this->fail('account_type', 'Account type must be current, savings, fixed_deposit or merchant.');
        }

        $provider = $bank->mobile_provider;
        if (array_key_exists('mobile_provider', $data)) {
            if ($bank->account_kind !== AccountingBankAccount::KIND_MOBILE && ! empty($data['mobile_provider'])) {
                $this->fail('mobile_provider', 'Mobile provider is only applicable to mobile banking accounts.');
            }
            if ($bank->account_kind === AccountingBankAccount::KIND_MOBILE) {
                $provider = strtolower(trim((string) $data['mobile_provider']));
                if (! in_array($provider, AccountingBankAccount::MOBILE_PROVIDERS, true)) {
                    $this->fail('mobile_provider', 'Mobile provider must be bkash, nagad or rocket.');
                }
            }
        }

        $status = (string) ($data['status'] ?? $bank->status);
        if (! in_array($status, AccountingBankAccount::STATUSES, true)) {
            $this->fail('status', 'Status must be active or inactive.');
        }

        $bank->fill([
            'bank_name' => $bankName,
            'branch_name' => array_key_exists('branch_name', $data) ? $this->clean($data['branch_name']) : $bank->branch_name,
            'account_number' => $accountNumber,
            'account_name' => array_key_exists('account_name', $data) ? $this->clean($data['account_name']) : $bank->account_name,
            'account_type' => $accountType,
            'routing_number' => array_key_exists('routing_number', $data) ? $this->clean($data['routing_number']) : $bank->routing_number,
            'swift_code' => array_key_exists('swift_code', $data) ? $this->clean($data['swift_code']) : $bank->swift_code,
            'mobile_provider' => $provider,
            'status' => $status,
            'notes' => array_key_exists('notes', $data) ? $this->clean($data['notes']) : $bank->notes,
        ]);
        $bank->save();

        return $bank->fresh(['account', 'creator']);
    }

    public function deleteBankAccount(AccountingBankAccount $bank): void
    {
        $tenantId = $bank->tenant_id;
        $hasActivity = AccountingBankTransaction::where('tenant_id', $tenantId)->where('bank_account_id', $bank->id)->exists()
            || AccountingBankTransaction::where('tenant_id', $tenantId)->where('transfer_bank_account_id', $bank->id)->exists()
            || \App\Models\AccountingChequeBook::where('tenant_id', $tenantId)->where('bank_account_id', $bank->id)->exists()
            || \App\Models\AccountingChequeIssue::where('tenant_id', $tenantId)->where('bank_account_id', $bank->id)->exists()
            || \App\Models\AccountingChequeReceipt::where('tenant_id', $tenantId)->where('bank_account_id', $bank->id)->exists()
            || AccountingBankReconciliation::where('tenant_id', $tenantId)->where('bank_account_id', $bank->id)->exists()
            || AccountingBankStatement::where('tenant_id', $tenantId)->where('bank_account_id', $bank->id)->exists()
            || AccountingBankStatementLine::where('tenant_id', $tenantId)->where('bank_account_id', $bank->id)->exists();

        if ($hasActivity) {
            $this->fail('bank_account', 'Bank account cannot be deleted because transactions, cheques, statements or reconciliations exist. Mark it inactive instead.');
        }

        $bank->delete();
    }

    public function computeBalance(AccountingBankAccount $bank, ?string $asOf = null): float
    {
        $query = AccountingVoucherEntry::query()
            ->join('accounting_vouchers', 'accounting_vouchers.id', '=', 'accounting_voucher_entries.voucher_id')
            ->where('accounting_voucher_entries.tenant_id', $bank->tenant_id)
            ->where('accounting_voucher_entries.account_id', $bank->account_id);

        if ($asOf) {
            $query->whereDate('accounting_vouchers.voucher_date', '<=', $asOf);
        }

        $row = $query->selectRaw('COALESCE(SUM(accounting_voucher_entries.debit), 0) - COALESCE(SUM(accounting_voucher_entries.credit), 0) as net')->first();

        $account = Account::where('tenant_id', $bank->tenant_id)->where('id', $bank->account_id)->first();
        $opening = (float) ($account?->opening_balance ?? 0);

        return round($opening + (float) ($row->net ?? 0), 2);
    }

    public function refreshBalance(AccountingBankAccount $bank): float
    {
        $balance = $this->computeBalance($bank);
        $bank->current_balance = $balance;
        $bank->save();

        return $balance;
    }

    /**
     * @param  iterable<AccountingBankAccount>  $banks
     */
    private function applyComputedBalances(iterable $banks): void
    {
        $list = [];
        foreach ($banks as $bank) {
            $list[] = $bank;
        }
        if ($list === []) {
            return;
        }

        $tenantId = $list[0]->tenant_id;
        $accountIds = array_values(array_unique(array_map(fn ($b) => $b->account_id, $list)));

        $nets = AccountingVoucherEntry::where('tenant_id', $tenantId)
            ->whereIn('account_id', $accountIds)
            ->selectRaw('account_id, COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as net')
            ->groupBy('account_id')
            ->pluck('net', 'account_id');
        $openings = Account::where('tenant_id', $tenantId)
            ->whereIn('id', $accountIds)
            ->pluck('opening_balance', 'id');

        foreach ($list as $bank) {
            $balance = round((float) ($openings[$bank->account_id] ?? 0) + (float) ($nets[$bank->account_id] ?? 0), 2);
            $bank->current_balance = $balance;
        }
    }

    public function dashboard(string $tenantId): array
    {
        $this->chart->ensureDefaults($tenantId);

        $banks = AccountingBankAccount::where('tenant_id', $tenantId)
            ->with('account:id,code,name_en,account_type,status')
            ->orderBy('account_kind')
            ->orderBy('bank_name')
            ->get();
        $this->applyComputedBalances($banks);

        $active = $banks->where('status', AccountingBankAccount::STATUS_ACTIVE);
        $totalAvailable = round($active->sum(fn ($b) => (float) $b->current_balance), 2);
        $totalAll = round($banks->sum(fn ($b) => (float) $b->current_balance), 2);

        $recent = AccountingBankTransaction::where('tenant_id', $tenantId)
            ->with([
                'bankAccount:id,bank_name,account_number,account_kind',
                'transferBankAccount:id,bank_name,account_number',
                'creator:id,name_en,name_bn',
                'voucher:id,voucher_number,voucher_type,voucher_date,status',
            ])
            ->orderByDesc('txn_date')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        $pending = AccountingBankTransaction::where('tenant_id', $tenantId)
            ->where('status', AccountingBankTransaction::STATUS_PENDING)
            ->with([
                'bankAccount:id,bank_name,account_number,account_kind',
                'transferBankAccount:id,bank_name,account_number',
                'creator:id,name_en,name_bn',
            ])
            ->orderByDesc('txn_date')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        $pendingSummary = AccountingBankTransaction::where('tenant_id', $tenantId)
            ->where('status', AccountingBankTransaction::STATUS_PENDING)
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(amount), 0) as total_amount')
            ->first();

        return [
            'accounts' => $banks,
            'summary' => [
                'total_accounts' => $banks->count(),
                'active_accounts' => $active->count(),
                'bank_accounts' => $banks->where('account_kind', AccountingBankAccount::KIND_BANK)->count(),
                'mobile_accounts' => $banks->where('account_kind', AccountingBankAccount::KIND_MOBILE)->count(),
                'total_available_balance' => $totalAvailable,
                'total_all_balances' => $totalAll,
                'pending_count' => (int) ($pendingSummary->total_count ?? 0),
                'pending_amount' => round((float) ($pendingSummary->total_amount ?? 0), 2),
            ],
            'recent_transactions' => $recent,
            'pending_transactions' => $pending,
        ];
    }

    // ── Bank transactions ──────────────────────────────────────────

    private function validateCounterAccount(string $tenantId, ?string $accountId, ?string $excludeAccountId = null): ?Account
    {
        if (! $accountId) {
            return null;
        }
        $account = Account::where('tenant_id', $tenantId)->where('id', $accountId)->first();
        if (! $account) {
            $this->fail('counter_account_id', 'Counter account not found.');
        }
        if ($account->status !== Account::STATUS_ACTIVE) {
            $this->fail('counter_account_id', 'Counter account is inactive.');
        }
        if ($excludeAccountId && $account->id === $excludeAccountId) {
            $this->fail('counter_account_id', 'Counter account cannot be the bank account itself.');
        }

        return $account;
    }

    public function createTransaction(string $tenantId, array $data, ?string $userId = null): AccountingBankTransaction
    {
        $this->chart->ensureDefaults($tenantId);

        $bank = AccountingBankAccount::where('tenant_id', $tenantId)->where('id', $data['bank_account_id'] ?? null)->first();
        if (! $bank) {
            $this->fail('bank_account_id', 'Bank account not found.');
        }
        if ($bank->status !== AccountingBankAccount::STATUS_ACTIVE) {
            $this->fail('bank_account_id', 'Bank account is inactive.');
        }

        $type = (string) ($data['transaction_type'] ?? '');
        if (! in_array($type, AccountingBankTransaction::TYPES, true)) {
            $this->fail('transaction_type', 'Transaction type must be deposit, withdrawal, bank_transfer, bank_charge, interest_received, cheque_deposit or cheque_payment.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Amount must be greater than zero.');
        }

        $narration = trim((string) ($data['narration'] ?? ''));
        if ($narration === '') {
            $this->fail('narration', 'Narration is mandatory.');
        }

        $txnDate = ! empty($data['txn_date'])
            ? Carbon::parse($data['txn_date'])->toDateString()
            : now()->toDateString();

        $direction = $this->directionForType($type);

        $transferBankId = null;
        if ($type === AccountingBankTransaction::TYPE_BANK_TRANSFER) {
            $transferBankId = $data['transfer_bank_account_id'] ?? null;
            if (! $transferBankId) {
                $this->fail('transfer_bank_account_id', 'Destination bank account is required for bank transfer.');
            }
            if ($transferBankId === $bank->id) {
                $this->fail('transfer_bank_account_id', 'Destination bank account must be different from the source account.');
            }
            $target = AccountingBankAccount::where('tenant_id', $tenantId)->where('id', $transferBankId)->first();
            if (! $target) {
                $this->fail('transfer_bank_account_id', 'Destination bank account not found.');
            }
            if ($target->status !== AccountingBankAccount::STATUS_ACTIVE) {
                $this->fail('transfer_bank_account_id', 'Destination bank account is inactive.');
            }
        }

        $counterId = null;
        if ($type !== AccountingBankTransaction::TYPE_BANK_TRANSFER) {
            $counterId = $data['counter_account_id'] ?? null;
            if ($counterId) {
                $this->validateCounterAccount($tenantId, $counterId, $bank->account_id);
            }
        }

        $txn = AccountingBankTransaction::create([
            'tenant_id' => $tenantId,
            'bank_account_id' => $bank->id,
            'transfer_bank_account_id' => $transferBankId,
            'transaction_type' => $type,
            'txn_date' => $txnDate,
            'amount' => $amount,
            'direction' => $direction,
            'counter_account_id' => $counterId,
            'narration' => $narration,
            'reference_number' => $this->clean($data['reference_number'] ?? null),
            'related_module' => $this->clean($data['related_module'] ?? null),
            'document_path' => $this->clean($data['document_path'] ?? null),
            'cheque_issue_id' => $data['cheque_issue_id'] ?? null,
            'cheque_receipt_id' => $data['cheque_receipt_id'] ?? null,
            'status' => AccountingBankTransaction::STATUS_PENDING,
            'is_reconciled' => false,
            'is_demo' => false,
            'created_by' => $userId,
        ]);

        return $txn->fresh([
            'bankAccount:id,bank_name,account_number,account_kind',
            'transferBankAccount:id,bank_name,account_number',
            'counterAccount:id,code,name_en',
            'creator:id,name_en,name_bn',
        ]);
    }

    public function updateTransaction(AccountingBankTransaction $txn, array $data): AccountingBankTransaction
    {
        if ($txn->status !== AccountingBankTransaction::STATUS_PENDING) {
            $this->fail('status', 'Only pending bank transactions can be edited.');
        }

        if (array_key_exists('bank_account_id', $data) && $data['bank_account_id'] && $data['bank_account_id'] !== $txn->bank_account_id) {
            $this->fail('bank_account_id', 'Bank account cannot be changed for an existing transaction.');
        }

        $type = (string) ($data['transaction_type'] ?? $txn->transaction_type);
        if (! in_array($type, AccountingBankTransaction::TYPES, true)) {
            $this->fail('transaction_type', 'Invalid transaction type.');
        }

        $amount = round((float) ($data['amount'] ?? $txn->amount), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Amount must be greater than zero.');
        }

        $narration = array_key_exists('narration', $data) ? trim((string) $data['narration']) : $txn->narration;
        if ($narration === '') {
            $this->fail('narration', 'Narration is mandatory.');
        }

        $txnDate = ! empty($data['txn_date'])
            ? Carbon::parse($data['txn_date'])->toDateString()
            : $txn->txn_date?->toDateString();

        $bank = AccountingBankAccount::where('tenant_id', $txn->tenant_id)->where('id', $txn->bank_account_id)->first();

        $transferBankId = null;
        if ($type === AccountingBankTransaction::TYPE_BANK_TRANSFER) {
            $transferBankId = $data['transfer_bank_account_id'] ?? $txn->transfer_bank_account_id;
            if (! $transferBankId) {
                $this->fail('transfer_bank_account_id', 'Destination bank account is required for bank transfer.');
            }
            if ($transferBankId === $txn->bank_account_id) {
                $this->fail('transfer_bank_account_id', 'Destination bank account must be different from the source account.');
            }
            $target = AccountingBankAccount::where('tenant_id', $txn->tenant_id)->where('id', $transferBankId)->first();
            if (! $target) {
                $this->fail('transfer_bank_account_id', 'Destination bank account not found.');
            }
            if ($target->status !== AccountingBankAccount::STATUS_ACTIVE) {
                $this->fail('transfer_bank_account_id', 'Destination bank account is inactive.');
            }
        }

        $counterId = null;
        if ($type !== AccountingBankTransaction::TYPE_BANK_TRANSFER) {
            $counterId = array_key_exists('counter_account_id', $data) ? $data['counter_account_id'] : $txn->counter_account_id;
            if ($counterId) {
                $this->validateCounterAccount($txn->tenant_id, $counterId, $bank?->account_id);
            }
        }

        $txn->fill([
            'transfer_bank_account_id' => $transferBankId,
            'transaction_type' => $type,
            'txn_date' => $txnDate,
            'amount' => $amount,
            'direction' => $this->directionForType($type),
            'counter_account_id' => $counterId,
            'narration' => $narration,
            'reference_number' => array_key_exists('reference_number', $data) ? $this->clean($data['reference_number']) : $txn->reference_number,
            'related_module' => array_key_exists('related_module', $data) ? $this->clean($data['related_module']) : $txn->related_module,
            'document_path' => array_key_exists('document_path', $data) ? $this->clean($data['document_path']) : $txn->document_path,
        ]);
        $txn->save();

        return $txn->fresh([
            'bankAccount:id,bank_name,account_number,account_kind',
            'transferBankAccount:id,bank_name,account_number',
            'counterAccount:id,code,name_en',
            'creator:id,name_en,name_bn',
        ]);
    }

    public function deleteTransaction(AccountingBankTransaction $txn): void
    {
        if ($txn->status !== AccountingBankTransaction::STATUS_PENDING) {
            $this->fail('status', 'Only pending bank transactions can be deleted. Approved transactions must be reversed.');
        }

        $txn->delete();
    }

    public function approveTransaction(AccountingBankTransaction $txn, ?string $userId = null): AccountingBankTransaction
    {
        if ($txn->status !== AccountingBankTransaction::STATUS_PENDING) {
            $this->fail('status', 'Only pending bank transactions can be approved.');
        }

        $tenantId = $txn->tenant_id;
        $bank = AccountingBankAccount::where('tenant_id', $tenantId)->where('id', $txn->bank_account_id)->first();
        if (! $bank) {
            $this->fail('bank_account_id', 'Bank account not found.');
        }
        $bankGl = Account::where('tenant_id', $tenantId)->where('id', $bank->account_id)->first();
        if (! $bankGl) {
            $this->fail('bank_account_id', 'Linked chart account for bank account is missing.');
        }
        if ($bankGl->status !== Account::STATUS_ACTIVE) {
            $this->fail('bank_account_id', 'Linked chart account for bank account is inactive.');
        }

        $amount = round((float) $txn->amount, 2);
        $type = $txn->transaction_type;

        $entries = [];
        $voucherType = AccountingVoucher::TYPE_JOURNAL;
        $targetBank = null;

        if ($type === AccountingBankTransaction::TYPE_BANK_TRANSFER) {
            $targetBank = AccountingBankAccount::where('tenant_id', $tenantId)->where('id', $txn->transfer_bank_account_id)->first();
            if (! $targetBank) {
                $this->fail('transfer_bank_account_id', 'Destination bank account not found.');
            }
            if ($targetBank->id === $bank->id) {
                $this->fail('transfer_bank_account_id', 'Destination bank account must be different from the source account.');
            }
            $targetGl = Account::where('tenant_id', $tenantId)->where('id', $targetBank->account_id)->first();
            if (! $targetGl) {
                $this->fail('transfer_bank_account_id', 'Linked chart account for destination bank account is missing.');
            }
            $voucherType = AccountingVoucher::TYPE_CONTRA;
            $entries = [
                ['account_id' => $targetGl->id, 'debit' => $amount, 'credit' => 0, 'description' => 'Bank transfer in'],
                ['account_id' => $bankGl->id, 'debit' => 0, 'credit' => $amount, 'description' => 'Bank transfer out'],
            ];
        } elseif ($txn->direction === AccountingBankTransaction::DIRECTION_DEBIT) {
            $counter = $this->resolveCounterAccount($tenantId, $txn, $bankGl->id);
            $voucherType = AccountingVoucher::TYPE_RECEIPT;
            $entries = [
                ['account_id' => $bankGl->id, 'debit' => $amount, 'credit' => 0, 'description' => 'Bank debit'],
                ['account_id' => $counter->id, 'debit' => 0, 'credit' => $amount, 'description' => $counter->name_en],
            ];
        } else {
            $counter = $this->resolveCounterAccount($tenantId, $txn, $bankGl->id);
            $voucherType = AccountingVoucher::TYPE_PAYMENT;
            $entries = [
                ['account_id' => $counter->id, 'debit' => $amount, 'credit' => 0, 'description' => $counter->name_en],
                ['account_id' => $bankGl->id, 'debit' => 0, 'credit' => $amount, 'description' => 'Bank credit'],
            ];
        }

        return DB::transaction(function () use ($txn, $tenantId, $voucherType, $entries, $bank, $targetBank, $userId) {
            $voucher = $this->ledger->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => $voucherType,
                'voucher_date' => $txn->txn_date?->toDateString() ?: now()->toDateString(),
                'narration' => $txn->narration,
                'module' => $txn->related_module ?: 'bank',
                'reference_type' => 'bank_transaction',
                'reference_id' => $txn->id,
                'reference_action' => 'approve',
                'entries' => $entries,
                'supporting_document_path' => $txn->document_path,
                'created_by' => $userId,
                'prepared_by' => $userId,
                'approved_by' => $userId,
            ]);

            $txn->update([
                'status' => AccountingBankTransaction::STATUS_APPROVED,
                'voucher_id' => $voucher->id,
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);

            $this->refreshBalance($bank);
            if ($targetBank) {
                $this->refreshBalance($targetBank);
            }

            return $txn->fresh([
                'bankAccount:id,bank_name,account_number,account_kind',
                'transferBankAccount:id,bank_name,account_number',
                'counterAccount:id,code,name_en',
                'voucher:id,voucher_number,voucher_type,voucher_date,status',
                'approver:id,name_en,name_bn',
                'creator:id,name_en,name_bn',
            ]);
        });
    }

    private function resolveCounterAccount(string $tenantId, AccountingBankTransaction $txn, string $bankGlId): Account
    {
        if ($txn->counter_account_id) {
            $account = $this->validateCounterAccount($tenantId, $txn->counter_account_id, $bankGlId);

            return $account;
        }

        $mappingKey = self::DEFAULT_COUNTERS[$txn->transaction_type] ?? 'other_income';

        return $this->ledger->resolveAccount($tenantId, $mappingKey);
    }

    public function createAndApproveTransaction(string $tenantId, array $data, ?string $userId = null): AccountingBankTransaction
    {
        return DB::transaction(function () use ($tenantId, $data, $userId) {
            $txn = $this->createTransaction($tenantId, $data, $userId);

            return $this->approveTransaction($txn, $userId);
        });
    }

    public function reverseTransaction(AccountingBankTransaction $txn, string $reason, ?string $userId = null): AccountingBankTransaction
    {
        if ($txn->status !== AccountingBankTransaction::STATUS_APPROVED) {
            $this->fail('status', 'Only approved bank transactions can be reversed.');
        }
        if ($txn->is_reconciled) {
            $this->fail('transaction', 'Reconciled bank transactions cannot be reversed.');
        }
        if ($txn->cheque_issue_id || $txn->cheque_receipt_id) {
            $this->fail('transaction', 'Cheque linked transactions must be reversed from the cheque module.');
        }

        return $this->doReverseTransaction($txn, $reason, $userId);
    }

    public function reverseLinkedTransaction(AccountingBankTransaction $txn, string $reason, ?string $userId = null): AccountingBankTransaction
    {
        if ($txn->status !== AccountingBankTransaction::STATUS_APPROVED) {
            $this->fail('status', 'Only approved bank transactions can be reversed.');
        }
        if ($txn->is_reconciled) {
            $this->fail('transaction', 'Reconciled bank transactions cannot be reversed.');
        }

        return $this->doReverseTransaction($txn, $reason, $userId);
    }

    private function doReverseTransaction(AccountingBankTransaction $txn, string $reason, ?string $userId = null): AccountingBankTransaction
    {
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Reversal reason is required.');
        }

        $voucher = AccountingVoucher::where('tenant_id', $txn->tenant_id)->where('id', $txn->voucher_id)->first();
        if (! $voucher) {
            $this->fail('voucher', 'Linked accounting voucher not found for this transaction.');
        }

        return DB::transaction(function () use ($txn, $voucher, $reason, $userId) {
            $reversal = $this->ledger->reverseVoucher($voucher, $reason, $userId);

            $txn->update([
                'status' => AccountingBankTransaction::STATUS_REVERSED,
                'reversal_voucher_id' => $reversal->id,
                'reversed_by' => $userId,
                'reversed_at' => now(),
                'reversal_reason' => $reason,
            ]);

            $bank = AccountingBankAccount::where('tenant_id', $txn->tenant_id)->where('id', $txn->bank_account_id)->first();
            if ($bank) {
                $this->refreshBalance($bank);
            }
            if ($txn->transfer_bank_account_id) {
                $target = AccountingBankAccount::where('tenant_id', $txn->tenant_id)->where('id', $txn->transfer_bank_account_id)->first();
                if ($target) {
                    $this->refreshBalance($target);
                }
            }

            return $txn->fresh([
                'bankAccount:id,bank_name,account_number,account_kind',
                'transferBankAccount:id,bank_name,account_number',
                'counterAccount:id,code,name_en',
                'voucher:id,voucher_number,voucher_type,voucher_date,status',
                'reversalVoucher:id,voucher_number,voucher_type,voucher_date,status',
                'reverser:id,name_en,name_bn',
                'creator:id,name_en,name_bn',
            ]);
        });
    }

    // ── Bank statements ────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseCsvContent(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $rawLines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $rawLines = array_values(array_filter(array_map('trim', $rawLines), fn ($l) => $l !== ''));
        if (count($rawLines) < 2) {
            return [];
        }

        $first = $rawLines[0];
        $delimiter = ',';
        $maxCount = substr_count($first, ',');
        foreach ([';', "\t"] as $candidate) {
            $count = substr_count($first, $candidate);
            if ($count > $maxCount) {
                $maxCount = $count;
                $delimiter = $candidate;
            }
        }

        $headerRow = str_getcsv($first, $delimiter, '"', '\\');
        $headers = array_map(fn ($h) => trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $h))), '_'), $headerRow);

        $aliases = [
            'txn_date' => ['date', 'txn_date', 'transaction_date', 'value_date', 'posting_date', 'entry_date'],
            'description' => ['description', 'narration', 'particulars', 'details', 'remarks', 'transaction_details', 'transaction_description'],
            'reference_number' => ['reference', 'reference_number', 'ref_no', 'ref', 'ref_number', 'reference_no', 'transaction_id'],
            'cheque_number' => ['cheque', 'cheque_number', 'cheque_no', 'chq_no', 'chq', 'check_no', 'check_number'],
            'debit' => ['debit', 'withdrawal', 'withdrawals', 'dr', 'withdrawal_amount', 'debit_amount'],
            'credit' => ['credit', 'deposit', 'deposits', 'cr', 'deposit_amount', 'credit_amount'],
            'amount' => ['amount', 'value', 'transaction_amount'],
            'type' => ['type', 'dr_cr', 'direction', 'transaction_type'],
            'balance' => ['balance', 'running_balance', 'closing_balance', 'available_balance'],
        ];

        $index = [];
        foreach ($aliases as $field => $names) {
            foreach ($names as $name) {
                $pos = array_search($name, $headers, true);
                if ($pos !== false) {
                    $index[$field] = $pos;
                    break;
                }
            }
        }

        if (! isset($index['txn_date'])) {
            $this->fail('file', 'CSV file must include a date column.');
        }

        $rows = [];
        foreach (array_slice($rawLines, 1) as $line) {
            $cells = str_getcsv($line, $delimiter, '"', '\\');
            $get = function (string $field) use ($cells, $index): ?string {
                if (! isset($index[$field])) {
                    return null;
                }
                $value = $cells[$index[$field]] ?? null;
                if ($value === null) {
                    return null;
                }
                $value = trim((string) $value);

                return $value === '' ? null : $value;
            };

            $date = $get('txn_date');
            if ($date === null) {
                continue;
            }
            if ($get('amount') === null && $get('debit') === null && $get('credit') === null) {
                continue;
            }

            $rows[] = [
                'txn_date' => $date,
                'description' => $get('description'),
                'reference_number' => $get('reference_number'),
                'cheque_number' => $get('cheque_number'),
                'debit' => $get('debit'),
                'credit' => $get('credit'),
                'amount' => $get('amount'),
                'type' => $get('type'),
                'balance' => $get('balance'),
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeStatementLines(array $lines): array
    {
        $normalized = [];
        foreach (array_values($lines) as $index => $row) {
            if (! is_array($row)) {
                $this->fail('lines', 'Statement line #'.($index + 1).' is invalid.');
            }

            $rawDate = $row['txn_date'] ?? $row['date'] ?? null;
            if (! $rawDate) {
                $this->fail("lines.$index.txn_date", 'Statement line #'.($index + 1).' is missing date.');
            }
            try {
                $txnDate = Carbon::parse($rawDate)->toDateString();
            } catch (\Throwable) {
                $this->fail("lines.$index.txn_date", 'Statement line #'.($index + 1).' has an invalid date.');
            }

            $type = strtolower(trim((string) ($row['type'] ?? '')));
            if ($type !== '') {
                $type = match ($type) {
                    'credit', 'cr', 'in', 'deposit', 'received', 'money_in' => 'credit',
                    'debit', 'dr', 'out', 'withdrawal', 'money_out' => 'debit',
                    default => $type,
                };
            }

            $amount = null;
            if (array_key_exists('amount', $row) && $row['amount'] !== null && $row['amount'] !== '') {
                $amount = round((float) $row['amount'], 2);
                if ($amount < 0) {
                    $amount = abs($amount);
                    if ($type === '') {
                        $type = 'debit';
                    }
                }
            } else {
                $debit = round((float) ($row['debit'] ?? 0), 2);
                $credit = round((float) ($row['credit'] ?? 0), 2);
                if ($debit > 0 && $credit > 0) {
                    $this->fail("lines.$index.amount", 'Statement line #'.($index + 1).' cannot have both debit and credit.');
                }
                if ($debit > 0) {
                    $amount = $debit;
                    $type = 'debit';
                } elseif ($credit > 0) {
                    $amount = $credit;
                    $type = 'credit';
                }
            }

            if ($amount === null || $amount <= 0) {
                $this->fail("lines.$index.amount", 'Statement line #'.($index + 1).' must have a positive amount.');
            }
            if (! in_array($type, AccountingBankStatementLine::TYPES, true)) {
                $this->fail("lines.$index.type", 'Statement line #'.($index + 1).' type must be credit or debit.');
            }

            $balance = null;
            if (array_key_exists('balance', $row) && $row['balance'] !== null && $row['balance'] !== '') {
                $balance = round((float) $row['balance'], 2);
            }

            $description = isset($row['description']) ? trim((string) $row['description']) : '';
            $reference = isset($row['reference_number']) ? trim((string) $row['reference_number']) : '';
            $cheque = isset($row['cheque_number']) ? trim((string) $row['cheque_number']) : '';

            $normalized[] = [
                'txn_date' => $txnDate,
                'description' => $description !== '' ? mb_substr($description, 0, 500) : null,
                'reference_number' => $reference !== '' ? mb_substr($reference, 0, 80) : null,
                'cheque_number' => $cheque !== '' ? mb_substr($cheque, 0, 40) : null,
                'type' => $type,
                'amount' => $amount,
                'balance' => $balance,
            ];
        }

        if ($normalized === []) {
            $this->fail('lines', 'No valid statement lines were found.');
        }

        return $normalized;
    }

    public function importStatement(string $tenantId, array $data, ?UploadedFile $file = null, ?string $userId = null): AccountingBankStatement
    {
        $bank = AccountingBankAccount::where('tenant_id', $tenantId)->where('id', $data['bank_account_id'] ?? null)->first();
        if (! $bank) {
            $this->fail('bank_account_id', 'Bank account not found.');
        }

        $format = strtolower(trim((string) ($data['file_format'] ?? ($file ? $file->getClientOriginalExtension() : 'csv'))));
        if (! in_array($format, AccountingBankStatement::FORMATS, true)) {
            $this->fail('file_format', 'File format must be csv or pdf.');
        }

        $originalName = $file ? $file->getClientOriginalName() : ($data['file_name'] ?? 'manual-import.'.$format);
        $filePath = null;

        $rawLines = $data['lines'] ?? null;
        if (! is_array($rawLines) || $rawLines === []) {
            if (! $file || $format !== 'csv') {
                $this->fail('lines', 'Statement lines are required for PDF/manual import. Upload a CSV file or provide a structured lines array.');
            }
            $content = $file->get();
            $rawLines = $this->parseCsvContent((string) $content);
            if ($rawLines === []) {
                $this->fail('file', 'No transaction rows could be parsed from the CSV file.');
            }
        }

        $lines = $this->normalizeStatementLines($rawLines);

        if ($file) {
            $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName) ?: 'statement.'.$format;
            $storedName = now()->format('YmdHis').'_'.substr($safeName, 0, 120);
            $filePath = $file->storeAs("accounting/{$tenantId}/statements", $storedName, 'public');
        }

        $dates = array_column($lines, 'txn_date');
        sort($dates);
        $periodFrom = ! empty($data['period_from']) ? Carbon::parse($data['period_from'])->toDateString() : ($dates[0] ?? null);
        $periodTo = ! empty($data['period_to']) ? Carbon::parse($data['period_to'])->toDateString() : ($dates[count($dates) - 1] ?? null);

        $closingBalance = array_key_exists('closing_balance', $data) && $data['closing_balance'] !== null
            ? round((float) $data['closing_balance'], 2)
            : null;
        if ($closingBalance === null) {
            $balances = array_filter(array_column($lines, 'balance'), fn ($v) => $v !== null);
            if ($balances !== []) {
                $closingBalance = round((float) end($balances), 2);
            }
        }

        $statement = DB::transaction(function () use ($tenantId, $bank, $data, $originalName, $filePath, $format, $periodFrom, $periodTo, $closingBalance, $lines, $userId) {
            $statement = AccountingBankStatement::create([
                'tenant_id' => $tenantId,
                'bank_account_id' => $bank->id,
                'file_name' => mb_substr($originalName, 0, 255),
                'file_path' => $filePath,
                'file_format' => $format,
                'period_from' => $periodFrom,
                'period_to' => $periodTo,
                'opening_balance' => array_key_exists('opening_balance', $data) && $data['opening_balance'] !== null
                    ? round((float) $data['opening_balance'], 2)
                    : null,
                'closing_balance' => $closingBalance,
                'total_lines' => count($lines),
                'matched_lines' => 0,
                'unmatched_lines' => count($lines),
                'status' => AccountingBankStatement::STATUS_IMPORTED,
                'notes' => $this->clean($data['notes'] ?? null),
                'imported_by' => $userId,
                'imported_at' => now(),
                'is_demo' => false,
            ]);

            foreach ($lines as $i => $line) {
                AccountingBankStatementLine::create([
                    'tenant_id' => $tenantId,
                    'bank_statement_id' => $statement->id,
                    'bank_account_id' => $bank->id,
                    'line_number' => $i + 1,
                    'txn_date' => $line['txn_date'],
                    'description' => $line['description'],
                    'reference_number' => $line['reference_number'],
                    'cheque_number' => $line['cheque_number'],
                    'type' => $line['type'],
                    'amount' => $line['amount'],
                    'balance' => $line['balance'],
                    'is_reconciled' => false,
                ]);
            }

            return $statement;
        });

        return $statement->fresh(['bankAccount:id,bank_name,account_number', 'importer:id,name_en,name_bn', 'lines']);
    }

    public function updateStatementCounters(AccountingBankStatement $statement): AccountingBankStatement
    {
        $total = AccountingBankStatementLine::where('tenant_id', $statement->tenant_id)
            ->where('bank_statement_id', $statement->id)
            ->count();
        $matched = AccountingBankStatementLine::where('tenant_id', $statement->tenant_id)
            ->where('bank_statement_id', $statement->id)
            ->whereNotNull('matched_transaction_id')
            ->count();
        $unmatched = max(0, $total - $matched);

        $status = $matched === 0
            ? AccountingBankStatement::STATUS_IMPORTED
            : ($unmatched === 0 ? AccountingBankStatement::STATUS_MATCHED : AccountingBankStatement::STATUS_PARTIALLY_MATCHED);

        $statement->update([
            'total_lines' => $total,
            'matched_lines' => $matched,
            'unmatched_lines' => $unmatched,
            'status' => $status,
        ]);

        return $statement->fresh();
    }

    private function transactionMatchesLineEffect(AccountingBankTransaction $txn, AccountingBankStatementLine $line): bool
    {
        $bankId = $line->bank_account_id;
        if ($txn->transaction_type === AccountingBankTransaction::TYPE_BANK_TRANSFER && $txn->transfer_bank_account_id === $bankId) {
            // Incoming side of transfer increases destination bank balance.
            return $line->type === AccountingBankStatementLine::TYPE_CREDIT;
        }
        if ($txn->bank_account_id !== $bankId) {
            return false;
        }

        return $line->type === AccountingBankStatementLine::TYPE_CREDIT
            ? $txn->direction === AccountingBankTransaction::DIRECTION_DEBIT
            : $txn->direction === AccountingBankTransaction::DIRECTION_CREDIT;
    }

    private function findBestMatch(AccountingBankStatementLine $line): ?AccountingBankTransaction
    {
        $matchedTxnIds = AccountingBankStatementLine::where('tenant_id', $line->tenant_id)
            ->whereNotNull('matched_transaction_id')
            ->pluck('matched_transaction_id')
            ->all();

        $query = AccountingBankTransaction::where('tenant_id', $line->tenant_id)
            ->where('status', AccountingBankTransaction::STATUS_APPROVED)
            ->where('is_reconciled', false)
            ->where('amount', $line->amount)
            ->whereNotIn('id', $matchedTxnIds)
            ->with(['chequeIssue:id,cheque_number', 'chequeReceipt:id,cheque_number']);

        if (! $line->is_reconciled && $line->bank_account_id) {
            $query->where(function ($q) use ($line) {
                if ($line->type === AccountingBankStatementLine::TYPE_CREDIT) {
                    $q->where(function ($qq) use ($line) {
                        $qq->where('bank_account_id', $line->bank_account_id)
                            ->where('direction', AccountingBankTransaction::DIRECTION_DEBIT);
                    })->orWhere(function ($qq) use ($line) {
                        $qq->where('transaction_type', AccountingBankTransaction::TYPE_BANK_TRANSFER)
                            ->where('transfer_bank_account_id', $line->bank_account_id);
                    });
                } else {
                    $q->where('bank_account_id', $line->bank_account_id)
                        ->where('direction', AccountingBankTransaction::DIRECTION_CREDIT);
                }
            });
        }

        $candidates = $query->get();
        $filtered = $candidates->filter(fn (AccountingBankTransaction $txn) => $this->transactionMatchesLineEffect($txn, $line))->values();
        if ($filtered->isEmpty()) {
            return null;
        }
        if ($filtered->count() === 1) {
            return $filtered->first();
        }

        $lineCheque = trim((string) $line->cheque_number);
        $lineRef = strtolower(trim((string) $line->reference_number));
        $lineDate = Carbon::parse($line->txn_date)->startOfDay();

        $scored = [];
        foreach ($filtered as $txn) {
            $score = 0;
            $txnCheque = $txn->chequeIssue?->cheque_number ?: $txn->chequeReceipt?->cheque_number;
            $txnRef = trim((string) $txn->reference_number);

            if ($lineCheque !== '') {
                if ($txnCheque && trim((string) $txnCheque) === $lineCheque) {
                    $score += 10;
                } elseif ($txnRef !== '' && str_contains($txnRef, $lineCheque)) {
                    $score += 8;
                }
            }
            if ($lineRef !== '' && $txnRef !== '') {
                $lowRef = strtolower($txnRef);
                if ($lowRef === $lineRef) {
                    $score += 8;
                } elseif (str_contains($lowRef, $lineRef) || str_contains($lineRef, $lowRef)) {
                    $score += 4;
                }
            }
            if ($txn->txn_date) {
                $daysDiff = (int) abs(Carbon::parse($txn->txn_date)->startOfDay()->diffInDays($lineDate));
                $score += max(0, 5 - $daysDiff);
            }

            $scored[] = ['txn' => $txn, 'score' => $score];
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);
        if (count($scored) > 1 && $scored[0]['score'] <= $scored[1]['score']) {
            return null;
        }

        return $scored[0]['txn'];
    }

    private function applyLineMatch(AccountingBankStatementLine $line, AccountingBankTransaction $txn, string $matchType, ?string $userId): AccountingBankStatementLine
    {
        if ($line->is_reconciled) {
            $this->fail('line', 'Reconciled statement lines cannot be matched again.');
        }
        if ($line->matched_transaction_id) {
            $this->fail('line', 'Statement line is already matched. Unmatch it first.');
        }
        if ($txn->status !== AccountingBankTransaction::STATUS_APPROVED) {
            $this->fail('transaction', 'Only approved bank transactions can be matched.');
        }
        if ($txn->is_reconciled) {
            $this->fail('transaction', 'Reconciled bank transactions cannot be matched.');
        }
        if (AccountingBankStatementLine::where('tenant_id', $line->tenant_id)->where('matched_transaction_id', $txn->id)->exists()) {
            $this->fail('transaction', 'Bank transaction is already matched with another statement line.');
        }
        if (abs((float) $line->amount - (float) $txn->amount) > 0.01) {
            $this->fail('transaction', 'Statement line amount does not match the bank transaction amount.');
        }
        if (! $this->transactionMatchesLineEffect($txn, $line)) {
            $this->fail('transaction', 'Bank transaction effect does not match the statement line direction on this bank account.');
        }

        $line->update([
            'matched_transaction_id' => $txn->id,
            'match_type' => $matchType,
            'matched_at' => now(),
            'matched_by' => $userId,
        ]);

        return $line->fresh(['matchedTransaction']);
    }

    public function autoMatchStatement(AccountingBankStatement $statement, ?string $userId = null): array
    {
        $lines = AccountingBankStatementLine::where('tenant_id', $statement->tenant_id)
            ->where('bank_statement_id', $statement->id)
            ->whereNull('matched_transaction_id')
            ->orderBy('line_number')
            ->get();

        $matched = 0;
        foreach ($lines as $line) {
            if ($line->is_reconciled) {
                continue;
            }
            $txn = $this->findBestMatch($line);
            if ($txn) {
                $this->applyLineMatch($line, $txn, AccountingBankStatementLine::MATCH_AUTO, $userId);
                $matched++;
            }
        }

        $statement = $this->updateStatementCounters($statement);

        return [
            'statement' => $statement->fresh(['bankAccount:id,bank_name,account_number', 'lines']),
            'matched' => $matched,
            'unmatched' => AccountingBankStatementLine::where('tenant_id', $statement->tenant_id)
                ->where('bank_statement_id', $statement->id)
                ->whereNull('matched_transaction_id')
                ->count(),
        ];
    }

    public function matchLine(AccountingBankStatementLine $line, string $transactionId, ?string $userId = null): AccountingBankStatementLine
    {
        $txn = AccountingBankTransaction::where('tenant_id', $line->tenant_id)->where('id', $transactionId)->first();
        if (! $txn) {
            $this->fail('transaction_id', 'Bank transaction not found.');
        }

        $line = $this->applyLineMatch($line, $txn, AccountingBankStatementLine::MATCH_MANUAL, $userId);
        $statement = AccountingBankStatement::where('tenant_id', $line->tenant_id)->where('id', $line->bank_statement_id)->first();
        if ($statement) {
            $this->updateStatementCounters($statement);
        }

        return $line->fresh(['matchedTransaction', 'statement:id,status,matched_lines,unmatched_lines,total_lines']);
    }

    public function unmatchLine(AccountingBankStatementLine $line): AccountingBankStatementLine
    {
        if ($line->is_reconciled) {
            $this->fail('line', 'Reconciled statement lines cannot be unmatched.');
        }

        $line->update([
            'matched_transaction_id' => null,
            'match_type' => null,
            'matched_at' => null,
            'matched_by' => null,
        ]);

        $statement = AccountingBankStatement::where('tenant_id', $line->tenant_id)->where('id', $line->bank_statement_id)->first();
        if ($statement) {
            $this->updateStatementCounters($statement);
        }

        return $line->fresh(['statement:id,status,matched_lines,unmatched_lines,total_lines']);
    }

    // ── Bank reconciliations ───────────────────────────────────────

    public function unreconciledItems(string $tenantId, array $filters = []): array
    {
        $bankId = $filters['bank_account_id'] ?? null;
        $dateTo = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->toDateString() : null;

        $txnQuery = AccountingBankTransaction::where('tenant_id', $tenantId)
            ->where('status', AccountingBankTransaction::STATUS_APPROVED)
            ->where('is_reconciled', false)
            ->with([
                'bankAccount:id,bank_name,account_number,account_kind',
                'transferBankAccount:id,bank_name,account_number',
                'voucher:id,voucher_number,voucher_type,voucher_date',
            ]);

        if ($bankId) {
            $txnQuery->where(function ($q) use ($bankId) {
                $q->where('bank_account_id', $bankId)
                    ->orWhere(function ($qq) use ($bankId) {
                        $qq->where('transaction_type', AccountingBankTransaction::TYPE_BANK_TRANSFER)
                            ->where('transfer_bank_account_id', $bankId);
                    });
            });
        }
        if ($dateTo) {
            $txnQuery->whereDate('txn_date', '<=', $dateTo);
        }

        $transactions = $txnQuery->orderBy('txn_date')->orderBy('created_at')->get();

        $lineQuery = AccountingBankStatementLine::where('tenant_id', $tenantId)
            ->whereNull('matched_transaction_id')
            ->where('is_reconciled', false)
            ->with(['statement:id,file_name,file_format,status', 'bankAccount:id,bank_name,account_number']);
        if ($bankId) {
            $lineQuery->where('bank_account_id', $bankId);
        }
        if ($dateTo) {
            $lineQuery->whereDate('txn_date', '<=', $dateTo);
        }
        $statementLines = $lineQuery->orderBy('txn_date')->orderBy('line_number')->get();

        return [
            'transactions' => $transactions,
            'statement_lines' => $statementLines,
            'summary' => [
                'unreconciled_transactions' => $transactions->count(),
                'unreconciled_transaction_amount' => round($transactions->sum(fn ($t) => (float) $t->amount), 2),
                'unmatched_statement_lines' => $statementLines->count(),
                'unmatched_statement_line_amount' => round($statementLines->sum(fn ($l) => (float) $l->amount), 2),
            ],
        ];
    }

    public function createReconciliation(string $tenantId, array $data, ?string $userId = null): AccountingBankReconciliation
    {
        $bank = AccountingBankAccount::where('tenant_id', $tenantId)->where('id', $data['bank_account_id'] ?? null)->first();
        if (! $bank) {
            $this->fail('bank_account_id', 'Bank account not found.');
        }

        $periodMonth = trim((string) ($data['period_month'] ?? ''));
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodMonth)) {
            $this->fail('period_month', 'Period month must be in YYYY-MM format.');
        }
        if (AccountingBankReconciliation::where('tenant_id', $tenantId)
            ->where('bank_account_id', $bank->id)
            ->where('period_month', $periodMonth)
            ->exists()) {
            $this->fail('period_month', 'A reconciliation already exists for this bank account and month.');
        }

        $monthStart = Carbon::createFromFormat('Y-m-d', $periodMonth.'-01')->startOfMonth();
        $periodStart = ! empty($data['period_start']) ? Carbon::parse($data['period_start'])->toDateString() : $monthStart->toDateString();
        $periodEnd = ! empty($data['period_end']) ? Carbon::parse($data['period_end'])->toDateString() : $monthStart->copy()->endOfMonth()->toDateString();
        if ($periodEnd < $periodStart) {
            $this->fail('period_end', 'Period end date must be on or after period start date.');
        }

        $statementClosing = round((float) ($data['statement_closing_balance'] ?? 0), 2);
        $systemBalance = $this->computeBalance($bank, $periodEnd);

        $reconciliation = AccountingBankReconciliation::create([
            'tenant_id' => $tenantId,
            'bank_account_id' => $bank->id,
            'period_month' => $periodMonth,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'statement_date' => ! empty($data['statement_date']) ? Carbon::parse($data['statement_date'])->toDateString() : null,
            'opening_balance' => array_key_exists('opening_balance', $data) && $data['opening_balance'] !== null
                ? round((float) $data['opening_balance'], 2)
                : null,
            'statement_closing_balance' => $statementClosing,
            'system_balance' => $systemBalance,
            'adjusted_bank_balance' => $statementClosing,
            'adjusted_book_balance' => $systemBalance,
            'status' => AccountingBankReconciliation::STATUS_DRAFT,
            'notes' => $this->clean($data['notes'] ?? null),
            'is_demo' => false,
            'created_by' => $userId,
        ]);

        return $this->syncReconciliationItems($reconciliation, $userId);
    }

    public function updateReconciliation(AccountingBankReconciliation $recon, array $data): AccountingBankReconciliation
    {
        if ($recon->status !== AccountingBankReconciliation::STATUS_DRAFT) {
            $this->fail('status', 'Locked reconciliations cannot be edited.');
        }

        $updates = [];
        if (array_key_exists('statement_closing_balance', $data)) {
            $updates['statement_closing_balance'] = round((float) $data['statement_closing_balance'], 2);
        }
        if (array_key_exists('opening_balance', $data)) {
            $updates['opening_balance'] = $data['opening_balance'] !== null ? round((float) $data['opening_balance'], 2) : null;
        }
        if (array_key_exists('statement_date', $data)) {
            $updates['statement_date'] = ! empty($data['statement_date']) ? Carbon::parse($data['statement_date'])->toDateString() : null;
        }
        if (array_key_exists('notes', $data)) {
            $updates['notes'] = $this->clean($data['notes']);
        }

        if ($updates) {
            $recon->update($updates);
            $this->recalculateReconciliation($recon);
        }

        return $recon->fresh(['bankAccount', 'items.transaction', 'items.statementLine', 'locker', 'creator']);
    }

    public function recalculateReconciliation(AccountingBankReconciliation $recon): AccountingBankReconciliation
    {
        $bank = AccountingBankAccount::where('tenant_id', $recon->tenant_id)->where('id', $recon->bank_account_id)->first();
        $systemBalance = $bank ? $this->computeBalance($bank, $recon->period_end?->toDateString()) : 0.0;

        $items = AccountingBankReconciliationItem::where('tenant_id', $recon->tenant_id)
            ->where('reconciliation_id', $recon->id)
            ->get();

        $bankAdj = 0.0;
        $bookAdj = 0.0;
        foreach ($items as $item) {
            $amount = (float) $item->amount;
            $sign = $item->direction === AccountingBankReconciliationItem::DIRECTION_LESS ? -1 : 1;
            if ($item->item_type === AccountingBankReconciliationItem::TYPE_SYSTEM_ERROR) {
                $bookAdj += $sign * $amount;
            } else {
                $bankAdj += $sign * $amount;
            }
        }

        $recon->update([
            'system_balance' => $systemBalance,
            'adjusted_bank_balance' => round((float) $recon->statement_closing_balance + $bankAdj, 2),
            'adjusted_book_balance' => round($systemBalance + $bookAdj, 2),
        ]);

        return $recon->fresh();
    }

    public function syncReconciliationItems(AccountingBankReconciliation $recon, ?string $userId = null): AccountingBankReconciliation
    {
        if ($recon->status !== AccountingBankReconciliation::STATUS_DRAFT) {
            $this->fail('status', 'Locked reconciliations cannot be changed.');
        }

        $periodStart = $recon->period_start?->toDateString();
        $periodEnd = $recon->period_end?->toDateString();

        DB::transaction(function () use ($recon, $periodStart, $periodEnd, $userId) {
            AccountingBankReconciliationItem::where('tenant_id', $recon->tenant_id)
                ->where('reconciliation_id', $recon->id)
                ->where('is_auto', true)
                ->delete();

            $matchedTxnIds = AccountingBankStatementLine::where('tenant_id', $recon->tenant_id)
                ->whereNotNull('matched_transaction_id')
                ->pluck('matched_transaction_id')
                ->all();

            $txns = AccountingBankTransaction::where('tenant_id', $recon->tenant_id)
                ->where('status', AccountingBankTransaction::STATUS_APPROVED)
                ->where('is_reconciled', false)
                ->whereDate('txn_date', '<=', $periodEnd)
                ->whereNotIn('id', $matchedTxnIds)
                ->where(function ($q) use ($recon) {
                    $q->where('bank_account_id', $recon->bank_account_id)
                        ->orWhere(function ($qq) use ($recon) {
                            $qq->where('transaction_type', AccountingBankTransaction::TYPE_BANK_TRANSFER)
                                ->where('transfer_bank_account_id', $recon->bank_account_id);
                        });
                })
                ->get();

            foreach ($txns as $txn) {
                $isIncoming = $txn->bank_account_id === $recon->bank_account_id
                    ? $txn->direction === AccountingBankTransaction::DIRECTION_DEBIT
                    : true;
                $type = $isIncoming
                    ? AccountingBankTransaction::TYPE_DEPOSIT
                    : AccountingBankTransaction::TYPE_WITHDRAWAL;
                $itemType = $isIncoming
                    ? AccountingBankReconciliationItem::TYPE_DEPOSIT_IN_TRANSIT
                    : AccountingBankReconciliationItem::TYPE_OUTSTANDING_CHEQUE;
                $direction = $isIncoming
                    ? AccountingBankReconciliationItem::DIRECTION_ADD
                    : AccountingBankReconciliationItem::DIRECTION_LESS;

                AccountingBankReconciliationItem::create([
                    'tenant_id' => $recon->tenant_id,
                    'reconciliation_id' => $recon->id,
                    'item_type' => $itemType,
                    'direction' => $direction,
                    'amount' => round((float) $txn->amount, 2),
                    'description' => mb_substr('Auto: '.($txn->transaction_type).' - '.$txn->narration, 0, 255),
                    'transaction_id' => $txn->id,
                    'is_auto' => true,
                    'created_by' => $userId,
                ]);
            }

            $lines = AccountingBankStatementLine::where('tenant_id', $recon->tenant_id)
                ->where('bank_account_id', $recon->bank_account_id)
                ->whereNull('matched_transaction_id')
                ->where('is_reconciled', false)
                ->whereDate('txn_date', '>=', $periodStart)
                ->whereDate('txn_date', '<=', $periodEnd)
                ->orderBy('txn_date')
                ->orderBy('line_number')
                ->get();

            foreach ($lines as $line) {
                AccountingBankReconciliationItem::create([
                    'tenant_id' => $recon->tenant_id,
                    'reconciliation_id' => $recon->id,
                    'item_type' => AccountingBankReconciliationItem::TYPE_SYSTEM_ERROR,
                    'direction' => $line->type === AccountingBankStatementLine::TYPE_CREDIT
                        ? AccountingBankReconciliationItem::DIRECTION_ADD
                        : AccountingBankReconciliationItem::DIRECTION_LESS,
                    'amount' => round((float) $line->amount, 2),
                    'description' => mb_substr('Auto: Unmatched statement line #'.$line->line_number.' - '.($line->description ?: $line->type), 0, 255),
                    'statement_line_id' => $line->id,
                    'is_auto' => true,
                    'created_by' => $userId,
                ]);
            }
        });

        $this->recalculateReconciliation($recon);

        return $recon->fresh([
            'bankAccount:id,bank_name,account_number,account_kind',
            'items.transaction:id,bank_account_id,transaction_type,txn_date,amount,direction,narration',
            'items.statementLine:id,line_number,txn_date,description,type,amount',
            'creator:id,name_en,name_bn',
        ]);
    }

    public function addReconciliationItem(AccountingBankReconciliation $recon, array $data, ?string $userId = null): array
    {
        if ($recon->status !== AccountingBankReconciliation::STATUS_DRAFT) {
            $this->fail('status', 'Locked reconciliations cannot be changed.');
        }

        $itemType = (string) ($data['item_type'] ?? '');
        if (! in_array($itemType, AccountingBankReconciliationItem::TYPES, true)) {
            $this->fail('item_type', 'Item type must be deposit_in_transit, outstanding_cheque, bank_error or system_error.');
        }

        $direction = $data['direction'] ?? match ($itemType) {
            AccountingBankReconciliationItem::TYPE_DEPOSIT_IN_TRANSIT => AccountingBankReconciliationItem::DIRECTION_ADD,
            AccountingBankReconciliationItem::TYPE_OUTSTANDING_CHEQUE => AccountingBankReconciliationItem::DIRECTION_LESS,
            default => AccountingBankReconciliationItem::DIRECTION_ADD,
        };
        if (! in_array($direction, AccountingBankReconciliationItem::DIRECTIONS, true)) {
            $this->fail('direction', 'Direction must be add or less.');
        }
        if ($itemType === AccountingBankReconciliationItem::TYPE_DEPOSIT_IN_TRANSIT && $direction !== AccountingBankReconciliationItem::DIRECTION_ADD) {
            $this->fail('direction', 'Deposit in transit must use direction add.');
        }
        if ($itemType === AccountingBankReconciliationItem::TYPE_OUTSTANDING_CHEQUE && $direction !== AccountingBankReconciliationItem::DIRECTION_LESS) {
            $this->fail('direction', 'Outstanding cheque must use direction less.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Amount must be greater than zero.');
        }

        $txnId = null;
        if (! empty($data['transaction_id'])) {
            $txn = AccountingBankTransaction::where('tenant_id', $recon->tenant_id)->where('id', $data['transaction_id'])->first();
            if (! $txn) {
                $this->fail('transaction_id', 'Bank transaction not found.');
            }
            $txnId = $txn->id;
        }

        $lineId = null;
        if (! empty($data['statement_line_id'])) {
            $line = AccountingBankStatementLine::where('tenant_id', $recon->tenant_id)->where('id', $data['statement_line_id'])->first();
            if (! $line) {
                $this->fail('statement_line_id', 'Bank statement line not found.');
            }
            $lineId = $line->id;
        }

        $item = AccountingBankReconciliationItem::create([
            'tenant_id' => $recon->tenant_id,
            'reconciliation_id' => $recon->id,
            'item_type' => $itemType,
            'direction' => $direction,
            'amount' => $amount,
            'description' => $this->clean($data['description'] ?? null),
            'transaction_id' => $txnId,
            'statement_line_id' => $lineId,
            'is_auto' => false,
            'created_by' => $userId,
        ]);

        $this->recalculateReconciliation($recon);

        return [
            'item' => $item->fresh(['transaction', 'statementLine']),
            'reconciliation' => $recon->fresh(['items', 'bankAccount:id,bank_name,account_number']),
        ];
    }

    public function deleteReconciliationItem(AccountingBankReconciliationItem $item): AccountingBankReconciliation
    {
        $recon = AccountingBankReconciliation::where('tenant_id', $item->tenant_id)->where('id', $item->reconciliation_id)->first();
        if (! $recon) {
            $this->fail('item', 'Reconciliation not found.');
        }
        if ($recon->status !== AccountingBankReconciliation::STATUS_DRAFT) {
            $this->fail('status', 'Locked reconciliations cannot be changed.');
        }

        $item->delete();
        $this->recalculateReconciliation($recon);

        return $recon->fresh(['items', 'bankAccount:id,bank_name,account_number']);
    }

    public function autoMatchReconciliation(AccountingBankReconciliation $recon, ?string $userId = null): array
    {
        if ($recon->status !== AccountingBankReconciliation::STATUS_DRAFT) {
            $this->fail('status', 'Locked reconciliations cannot be changed.');
        }

        $lines = AccountingBankStatementLine::where('tenant_id', $recon->tenant_id)
            ->where('bank_account_id', $recon->bank_account_id)
            ->whereNull('matched_transaction_id')
            ->where('is_reconciled', false)
            ->whereDate('txn_date', '>=', $recon->period_start?->toDateString())
            ->whereDate('txn_date', '<=', $recon->period_end?->toDateString())
            ->orderBy('txn_date')
            ->orderBy('line_number')
            ->get();

        $matched = 0;
        $statementIds = [];
        foreach ($lines as $line) {
            $txn = $this->findBestMatch($line);
            if ($txn) {
                $this->applyLineMatch($line, $txn, AccountingBankStatementLine::MATCH_AUTO, $userId);
                $statementIds[$line->bank_statement_id] = true;
                $matched++;
            }
        }

        foreach (array_keys($statementIds) as $statementId) {
            $statement = AccountingBankStatement::where('tenant_id', $recon->tenant_id)->where('id', $statementId)->first();
            if ($statement) {
                $this->updateStatementCounters($statement);
            }
        }

        $recon = $this->syncReconciliationItems($recon, $userId);

        return ['matched' => $matched, 'reconciliation' => $recon];
    }

    public function lockReconciliation(AccountingBankReconciliation $recon, ?string $userId = null): AccountingBankReconciliation
    {
        if ($recon->status !== AccountingBankReconciliation::STATUS_DRAFT) {
            $this->fail('status', 'Reconciliation is already locked.');
        }

        $recon = $this->recalculateReconciliation($recon);
        $diff = round((float) $recon->adjusted_bank_balance - (float) $recon->adjusted_book_balance, 2);
        if (abs($diff) > 0.01) {
            $this->fail(
                'reconciliation',
                'Adjusted bank balance ('.number_format((float) $recon->adjusted_bank_balance, 2, '.', '')
                .') and adjusted book balance ('.number_format((float) $recon->adjusted_book_balance, 2, '.', '')
                .') must be equal before locking. Difference: '.number_format($diff, 2, '.', '').'.'
            );
        }

        DB::transaction(function () use ($recon, $userId) {
            $lines = AccountingBankStatementLine::where('tenant_id', $recon->tenant_id)
                ->where('bank_account_id', $recon->bank_account_id)
                ->whereDate('txn_date', '>=', $recon->period_start?->toDateString())
                ->whereDate('txn_date', '<=', $recon->period_end?->toDateString())
                ->get();

            $matchedTxnIds = $lines->pluck('matched_transaction_id')->filter()->unique()->values()->all();

            AccountingBankStatementLine::where('tenant_id', $recon->tenant_id)
                ->whereIn('id', $lines->pluck('id')->all())
                ->update([
                    'is_reconciled' => true,
                    'reconciliation_id' => $recon->id,
                ]);

            if ($matchedTxnIds !== []) {
                AccountingBankTransaction::where('tenant_id', $recon->tenant_id)
                    ->whereIn('id', $matchedTxnIds)
                    ->update([
                        'is_reconciled' => true,
                        'reconciled_at' => now(),
                        'reconciliation_id' => $recon->id,
                    ]);
            }

            $recon->update([
                'status' => AccountingBankReconciliation::STATUS_LOCKED,
                'locked_at' => now(),
                'locked_by' => $userId,
            ]);
        });

        return $recon->fresh([
            'bankAccount:id,bank_name,account_number,account_kind',
            'items.transaction',
            'items.statementLine',
            'locker:id,name_en,name_bn',
        ]);
    }

    public function reconciliationReport(AccountingBankReconciliation $recon): array
    {
        $recon->loadMissing([
            'tenant',
            'bankAccount.account:id,code,name_en',
            'items.transaction',
            'items.statementLine',
            'locker:id,name_en,name_bn',
            'creator:id,name_en,name_bn',
        ]);

        $items = $recon->items;
        $grouped = [
            'deposits_in_transit' => $items->where('item_type', AccountingBankReconciliationItem::TYPE_DEPOSIT_IN_TRANSIT)->values(),
            'outstanding_cheques' => $items->where('item_type', AccountingBankReconciliationItem::TYPE_OUTSTANDING_CHEQUE)->values(),
            'bank_errors_add' => $items->where('item_type', AccountingBankReconciliationItem::TYPE_BANK_ERROR)->where('direction', AccountingBankReconciliationItem::DIRECTION_ADD)->values(),
            'bank_errors_less' => $items->where('item_type', AccountingBankReconciliationItem::TYPE_BANK_ERROR)->where('direction', AccountingBankReconciliationItem::DIRECTION_LESS)->values(),
            'system_errors_add' => $items->where('item_type', AccountingBankReconciliationItem::TYPE_SYSTEM_ERROR)->where('direction', AccountingBankReconciliationItem::DIRECTION_ADD)->values(),
            'system_errors_less' => $items->where('item_type', AccountingBankReconciliationItem::TYPE_SYSTEM_ERROR)->where('direction', AccountingBankReconciliationItem::DIRECTION_LESS)->values(),
        ];

        $sum = fn ($collection) => round($collection->sum(fn ($i) => (float) $i->amount), 2);
        $statementClosing = round((float) $recon->statement_closing_balance, 2);
        $systemBalance = round((float) $recon->system_balance, 2);

        $bankLines = [
            ['label' => 'Bank Statement Closing Balance', 'amount' => $statementClosing],
            ['label' => 'Add: Deposits in Transit', 'amount' => $sum($grouped['deposits_in_transit'])],
            ['label' => 'Less: Outstanding Cheques', 'amount' => -$sum($grouped['outstanding_cheques'])],
            ['label' => 'Add: Bank Errors (Add)', 'amount' => $sum($grouped['bank_errors_add'])],
            ['label' => 'Less: Bank Errors (Less)', 'amount' => -$sum($grouped['bank_errors_less'])],
            ['label' => 'Adjusted Bank Balance', 'amount' => round((float) $recon->adjusted_bank_balance, 2)],
        ];

        $bookLines = [
            ['label' => 'System Balance (Book)', 'amount' => $systemBalance],
            ['label' => 'Add: System Errors (Add)', 'amount' => $sum($grouped['system_errors_add'])],
            ['label' => 'Less: System Errors (Less)', 'amount' => -$sum($grouped['system_errors_less'])],
            ['label' => 'Adjusted Book Balance', 'amount' => round((float) $recon->adjusted_book_balance, 2)],
        ];

        return [
            'title' => 'Bank Reconciliation Statement',
            'generated_at' => now()->toDateTimeString(),
            'tenant' => [
                'id' => $recon->tenant_id,
                'name' => $recon->tenant?->name_en ?? $recon->tenant?->name_bn,
            ],
            'bank_account' => [
                'id' => $recon->bankAccount?->id,
                'bank_name' => $recon->bankAccount?->bank_name,
                'account_number' => $recon->bankAccount?->account_number,
                'account_kind' => $recon->bankAccount?->account_kind,
                'gl_account_code' => $recon->bankAccount?->account?->code,
                'gl_account_name' => $recon->bankAccount?->account?->name_en,
            ],
            'period' => [
                'period_month' => $recon->period_month,
                'period_start' => $recon->period_start?->toDateString(),
                'period_end' => $recon->period_end?->toDateString(),
                'statement_date' => $recon->statement_date?->toDateString(),
            ],
            'statement_closing_balance' => $statementClosing,
            'system_balance' => $systemBalance,
            'adjusted_bank_balance' => round((float) $recon->adjusted_bank_balance, 2),
            'adjusted_book_balance' => round((float) $recon->adjusted_book_balance, 2),
            'difference' => round((float) $recon->adjusted_bank_balance - (float) $recon->adjusted_book_balance, 2),
            'is_balanced' => abs((float) $recon->adjusted_bank_balance - (float) $recon->adjusted_book_balance) <= 0.01,
            'bank_statement_lines' => $bankLines,
            'book_lines' => $bookLines,
            'items' => $items->map(fn (AccountingBankReconciliationItem $item) => [
                'id' => $item->id,
                'item_type' => $item->item_type,
                'direction' => $item->direction,
                'amount' => round((float) $item->amount, 2),
                'description' => $item->description,
                'is_auto' => $item->is_auto,
                'transaction_id' => $item->transaction_id,
                'statement_line_id' => $item->statement_line_id,
            ])->values()->all(),
            'status' => $recon->status,
            'locked_at' => $recon->locked_at?->toDateTimeString(),
            'locked_by' => $recon->locker?->name_en ?? $recon->locker?->name_bn,
            'prepared_by' => $recon->creator?->name_en ?? $recon->creator?->name_bn,
            'notes' => $recon->notes,
        ];
    }
}
