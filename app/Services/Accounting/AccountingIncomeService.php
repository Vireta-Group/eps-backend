<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingIncomeCategory;
use App\Models\AccountingIncomeEntry;
use App\Models\AccountingRecurringIncome;
use App\Models\AccountingRestrictedFund;
use App\Models\AccountingRestrictedFundUsage;
use App\Models\AccountingVoucher;
use App\Models\HostelDepositRefund;
use App\Models\HostelSecurityDeposit;
use App\Models\StudentFeeBill;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AccountingIncomeService
{
    private const PAYMENT_METHODS = ['cash', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'cheque', 'card'];

    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingLedgerService $ledger
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    // ── Manual Income Entry (Donation / Grant / Bank Interest / Event / Custom) ──

    /**
     * @param  array<string, mixed>  $data
     */
    public function createIncome(string $tenantId, array $data, ?string $userId = null): AccountingIncomeEntry
    {
        $this->chart->ensureDefaults($tenantId);

        $kind = (string) ($data['income_kind'] ?? '');
        if (! in_array($kind, AccountingIncomeEntry::KINDS, true)) {
            $this->fail('income_kind', 'Income kind must be donation, government_grant, bank_interest, event, custom or other.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Amount must be greater than zero.');
        }

        $entryDate = Carbon::parse($data['entry_date'] ?? now())->toDateString();
        $paymentMethod = isset($data['payment_method']) && $data['payment_method'] !== ''
            ? (string) $data['payment_method']
            : null;
        if ($paymentMethod !== null && ! in_array($paymentMethod, self::PAYMENT_METHODS, true)) {
            $this->fail('payment_method', 'Invalid payment method.');
        }

        $category = null;
        if (! empty($data['income_category_id'])) {
            $category = AccountingIncomeCategory::where('tenant_id', $tenantId)
                ->where('id', $data['income_category_id'])
                ->first();
            if (! $category) {
                $this->fail('income_category_id', 'Income category not found.');
            }
            if (! $category->is_active) {
                $this->fail('income_category_id', 'Income category is inactive.');
            }
        }

        if (! empty($data['received_in_account_id'])) {
            $receivedAccount = Account::where('tenant_id', $tenantId)->where('id', $data['received_in_account_id'])->first();
            if (! $receivedAccount) {
                $this->fail('received_in_account_id', 'Received-in account not found.');
            }
            if ($receivedAccount->account_group !== 'asset') {
                $this->fail('received_in_account_id', 'Received-in account must be an asset account.');
            }
            if ($receivedAccount->status !== Account::STATUS_ACTIVE) {
                $this->fail('received_in_account_id', 'Received-in account is inactive.');
            }
        } else {
            $receivedAccount = $this->ledger->depositAccountFor($tenantId, $paymentMethod ?? 'cash');
        }

        $recurringIncomeId = null;
        if (! empty($data['recurring_income_id'])) {
            $recurring = AccountingRecurringIncome::where('tenant_id', $tenantId)->where('id', $data['recurring_income_id'])->first();
            if (! $recurring) {
                $this->fail('recurring_income_id', 'Recurring income setup not found.');
            }
            $recurringIncomeId = $recurring->id;
        }

        $incomeAccount = null;
        $fund = null;
        $donationType = null;
        $grantAuthority = null;
        $grantPurpose = null;
        $documentationPath = null;
        $eventName = null;
        $eventIncomeType = null;
        $bankAccountId = null;
        $tdsAmount = 0.0;
        $tdsAccount = null;

        if ($kind === AccountingIncomeEntry::KIND_DONATION) {
            $donorName = trim((string) ($data['donor_name'] ?? ''));
            if ($donorName === '') {
                $this->fail('donor_name', 'Donor name is required for donation.');
            }
            $donationType = (string) ($data['donation_type'] ?? '');
            if (! in_array($donationType, AccountingIncomeEntry::DONATION_TYPES, true)) {
                $this->fail('donation_type', 'Donation type must be general, restricted, scholarship_fund, infrastructure_fund or custom_purpose.');
            }

            if ($donationType === AccountingIncomeEntry::DONATION_TYPE_GENERAL) {
                $incomeAccount = $this->ledger->resolveAccount($tenantId, 'donation', 'income');
            } else {
                $fund = $this->resolveDonationFund($tenantId, $donationType, $data, $userId);
                $incomeAccount = Account::where('tenant_id', $tenantId)->where('id', $fund->account_id)->first();
                if (! $incomeAccount) {
                    $this->fail('fund_id', 'Restricted fund account not found.');
                }
            }
        } elseif ($kind === AccountingIncomeEntry::KIND_GOVERNMENT_GRANT) {
            $grantAuthority = trim((string) ($data['grant_authority'] ?? ''));
            if ($grantAuthority === '') {
                $this->fail('grant_authority', 'Grant authority name is required.');
            }
            $grantPurpose = isset($data['grant_purpose']) ? trim((string) $data['grant_purpose']) : null;
            $documentationPath = isset($data['documentation_path']) ? trim((string) $data['documentation_path']) : null;
            $incomeAccount = $this->ledger->resolveAccount($tenantId, 'government_grant', 'income');
        } elseif ($kind === AccountingIncomeEntry::KIND_BANK_INTEREST) {
            $tdsAmount = round((float) ($data['tds_amount'] ?? 0), 2);
            if ($tdsAmount < 0 || $tdsAmount >= $amount) {
                $this->fail('tds_amount', 'TDS amount must be zero or positive and less than the gross interest amount.');
            }
            if ($tdsAmount > 0) {
                if (! empty($data['tds_account_id'])) {
                    $tdsAccount = Account::where('tenant_id', $tenantId)->where('id', $data['tds_account_id'])->first();
                    if (! $tdsAccount) {
                        $this->fail('tds_account_id', 'TDS account not found.');
                    }
                    if ($tdsAccount->account_group !== 'asset') {
                        $this->fail('tds_account_id', 'TDS account must be an asset account (TDS Receivable).');
                    }
                    if ($tdsAccount->status !== Account::STATUS_ACTIVE) {
                        $this->fail('tds_account_id', 'TDS account is inactive.');
                    }
                } else {
                    $tdsAccount = $this->ledger->resolveAccount($tenantId, 'tds_receivable', 'asset');
                }
            }
            $bankAccountId = ! empty($data['bank_account_id']) ? (string) $data['bank_account_id'] : null;
            $incomeAccount = $this->ledger->resolveAccount($tenantId, 'bank_interest', 'income');
        } elseif ($kind === AccountingIncomeEntry::KIND_EVENT) {
            $eventName = trim((string) ($data['event_name'] ?? ''));
            if ($eventName === '') {
                $this->fail('event_name', 'Event name is required for event income.');
            }
            $eventIncomeType = (string) ($data['event_income_type'] ?? '');
            if (! in_array($eventIncomeType, AccountingIncomeEntry::EVENT_INCOME_TYPES, true)) {
                $this->fail('event_income_type', 'Event income type must be ticket_sale, stall_rent, sponsorship or registration_fee.');
            }
            $incomeAccount = $this->ledger->resolveAccount($tenantId, 'event_income', 'income');
        } elseif ($kind === AccountingIncomeEntry::KIND_CUSTOM) {
            if (! $category) {
                $this->fail('income_category_id', 'Income category is required for custom income.');
            }
            $category->loadMissing('account');
            $incomeAccount = $category->account;
            if (! $incomeAccount) {
                $this->fail('income_category_id', 'Income category account not found.');
            }
        } else {
            // other
            if ($category) {
                $category->loadMissing('account');
                $incomeAccount = $category->account;
                if (! $incomeAccount) {
                    $this->fail('income_category_id', 'Income category account not found.');
                }
            } else {
                $incomeAccount = $this->ledger->resolveAccount($tenantId, 'other_income', 'income');
            }
        }

        if (! $incomeAccount) {
            $this->fail('income_account_id', 'Income account could not be resolved.');
        }

        // Explicit income account override (restricted fund donations must use the fund's equity account)
        if (! $fund && ! empty($data['income_account_id']) && $data['income_account_id'] !== $incomeAccount->id) {
            $override = Account::where('tenant_id', $tenantId)->where('id', $data['income_account_id'])->first();
            if (! $override) {
                $this->fail('income_account_id', 'Income account not found.');
            }
            if ($override->account_group !== 'income') {
                $this->fail('income_account_id', 'Income account must belong to the income group.');
            }
            if ($override->status !== Account::STATUS_ACTIVE) {
                $this->fail('income_account_id', 'Income account is inactive.');
            }
            $incomeAccount = $override;
        }

        if ($fund) {
            if ($incomeAccount->id !== $fund->account_id || $incomeAccount->account_group !== 'equity' || $incomeAccount->status !== Account::STATUS_ACTIVE) {
                $incomeAccount = Account::where('tenant_id', $tenantId)->where('id', $fund->account_id)->first();
                if (! $incomeAccount || $incomeAccount->account_group !== 'equity' || $incomeAccount->status !== Account::STATUS_ACTIVE) {
                    $this->fail('fund_id', 'Restricted fund account is inactive or invalid.');
                }
            }
        } else {
            if ($incomeAccount->account_group !== 'income') {
                $this->fail('income_account_id', 'Income account must belong to the income group.');
            }
            if ($incomeAccount->status !== Account::STATUS_ACTIVE) {
                $this->fail('income_account_id', 'Income account is inactive.');
            }
        }

        $narration = $this->buildNarration($kind, [
            'donor_name' => $data['donor_name'] ?? null,
            'grant_authority' => $grantAuthority,
            'event_name' => $eventName,
            'event_income_type' => $eventIncomeType,
            'category_name' => $category?->name,
        ]);

        return DB::transaction(function () use (
            $tenantId, $kind, $amount, $entryDate, $paymentMethod, $category, $receivedAccount, $recurringIncomeId,
            $incomeAccount, $fund, $donationType, $grantAuthority, $grantPurpose, $documentationPath,
            $eventName, $eventIncomeType, $bankAccountId, $tdsAmount, $tdsAccount, $narration, $data, $userId
        ) {
            $receiptNumber = isset($data['receipt_number']) ? trim((string) $data['receipt_number']) : '';
            if ($receiptNumber !== '') {
                if (AccountingIncomeEntry::where('tenant_id', $tenantId)->where('receipt_number', $receiptNumber)->exists()) {
                    $this->fail('receipt_number', 'Receipt number already exists.');
                }
            } else {
                $receiptNumber = $this->nextReceiptNumber($tenantId);
            }

            $entries = [];
            if ($kind === AccountingIncomeEntry::KIND_BANK_INTEREST && $tdsAmount > 0 && $tdsAccount) {
                $net = round($amount - $tdsAmount, 2);
                if ($net > 0) {
                    $entries[] = [
                        'account_id' => $receivedAccount->id,
                        'debit' => $net,
                        'credit' => 0,
                        'description' => 'Bank interest received (net of TDS)',
                    ];
                }
                $entries[] = [
                    'account_id' => $tdsAccount->id,
                    'debit' => $tdsAmount,
                    'credit' => 0,
                    'description' => 'TDS deducted on bank interest',
                ];
                $entries[] = [
                    'account_id' => $incomeAccount->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => 'Bank interest income',
                ];
            } else {
                $entries[] = [
                    'account_id' => $receivedAccount->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => $narration,
                ];
                $entries[] = [
                    'account_id' => $incomeAccount->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => $narration,
                ];
            }

            $entry = AccountingIncomeEntry::create([
                'tenant_id' => $tenantId,
                'income_kind' => $kind,
                'income_category_id' => in_array($kind, [AccountingIncomeEntry::KIND_CUSTOM, AccountingIncomeEntry::KIND_OTHER], true) ? $category?->id : null,
                'income_account_id' => $incomeAccount->id,
                'received_in_account_id' => $receivedAccount->id,
                'amount' => $amount,
                'tds_amount' => $tdsAmount,
                'tds_account_id' => $tdsAmount > 0 ? $tdsAccount?->id : null,
                'entry_date' => $entryDate,
                'payment_method' => $paymentMethod,
                'receipt_number' => $receiptNumber,
                'reference_number' => isset($data['reference_number']) ? trim((string) $data['reference_number']) : null,
                'donor_name' => $data['donor_name'] ?? null,
                'donor_info' => $data['donor_info'] ?? null,
                'donation_type' => $donationType,
                'fund_id' => $fund?->id,
                'grant_authority' => $grantAuthority,
                'grant_purpose' => $grantPurpose ?: null,
                'documentation_path' => $documentationPath ?: null,
                'utilization_amount' => 0,
                'event_name' => $eventName,
                'event_income_type' => $eventIncomeType,
                'bank_account_id' => $bankAccountId,
                'recurring_income_id' => $recurringIncomeId,
                'notes' => $data['notes'] ?? null,
                'is_demo' => false,
                'created_by' => $userId,
            ]);

            $module = match ($kind) {
                AccountingIncomeEntry::KIND_DONATION => 'donation',
                AccountingIncomeEntry::KIND_GOVERNMENT_GRANT => 'grant',
                AccountingIncomeEntry::KIND_BANK_INTEREST => 'bank_interest',
                AccountingIncomeEntry::KIND_EVENT => 'event',
                default => 'income',
            };

            $voucher = $this->ledger->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => AccountingVoucher::TYPE_RECEIPT,
                'voucher_date' => $entryDate,
                'narration' => $narration,
                'module' => $module,
                'reference_type' => 'accounting_income_entry',
                'reference_id' => $entry->id,
                'reference_action' => 'record',
                'entries' => $entries,
                'created_by' => $userId,
                'prepared_by' => $userId,
            ]);

            $entry->update(['voucher_id' => $voucher->id]);

            if ($fund) {
                $fund->refresh();
                $fund->total_received = round((float) $fund->total_received + $amount, 2);
                $fund->balance = round((float) $fund->total_received - (float) $fund->total_used, 2);
                $fund->save();
            }

            return $entry->fresh([
                'incomeAccount', 'receivedInAccount', 'tdsAccount', 'incomeCategory', 'fund', 'recurringIncome', 'voucher',
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveDonationFund(string $tenantId, string $donationType, array $data, ?string $userId): AccountingRestrictedFund
    {
        if (! empty($data['fund_id'])) {
            $fund = AccountingRestrictedFund::where('tenant_id', $tenantId)->where('id', $data['fund_id'])->first();
            if (! $fund) {
                $this->fail('fund_id', 'Restricted fund not found.');
            }
            if (! $fund->is_active) {
                $this->fail('fund_id', 'Restricted fund is inactive.');
            }

            return $fund;
        }

        $fundType = match ($donationType) {
            AccountingIncomeEntry::DONATION_TYPE_SCHOLARSHIP => AccountingRestrictedFund::TYPE_SCHOLARSHIP,
            AccountingIncomeEntry::DONATION_TYPE_INFRASTRUCTURE => AccountingRestrictedFund::TYPE_INFRASTRUCTURE,
            default => AccountingRestrictedFund::TYPE_CUSTOM,
        };

        $defaultName = match ($fundType) {
            AccountingRestrictedFund::TYPE_SCHOLARSHIP => 'Scholarship Fund',
            AccountingRestrictedFund::TYPE_INFRASTRUCTURE => 'Infrastructure Fund',
            default => trim(((string) ($data['donor_name'] ?? 'General')).' Restricted Fund'),
        };
        $name = trim((string) ($data['fund_name'] ?? ''));
        if ($name === '') {
            $name = $defaultName;
        }

        $existing = AccountingRestrictedFund::where('tenant_id', $tenantId)->where('name', $name)->first();
        if ($existing) {
            if (! $existing->is_active) {
                $this->fail('fund_name', 'Restricted fund is inactive.');
            }

            return $existing;
        }

        return $this->createFund($tenantId, [
            'name' => $name,
            'fund_type' => $fundType,
            'purpose' => $data['donor_info'] ?? $data['notes'] ?? null,
        ], $userId);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function buildNarration(string $kind, array $context): string
    {
        return match ($kind) {
            AccountingIncomeEntry::KIND_DONATION => 'Donation received'.(! empty($context['donor_name']) ? ' from '.$context['donor_name'] : ''),
            AccountingIncomeEntry::KIND_GOVERNMENT_GRANT => 'Government grant received'.(! empty($context['grant_authority']) ? ' from '.$context['grant_authority'] : ''),
            AccountingIncomeEntry::KIND_BANK_INTEREST => 'Bank interest income',
            AccountingIncomeEntry::KIND_EVENT => 'Event income - '.$context['event_name'].' ('.str_replace('_', ' ', (string) $context['event_income_type']).')',
            AccountingIncomeEntry::KIND_CUSTOM => 'Income - '.($context['category_name'] ?? 'Custom category'),
            default => 'Other income'.(! empty($context['category_name']) ? ' - '.$context['category_name'] : ''),
        };
    }

    private function nextReceiptNumber(string $tenantId): string
    {
        $prefix = 'INC-'.now()->format('Ym').'-';
        $last = AccountingIncomeEntry::where('tenant_id', $tenantId)
            ->where('receipt_number', 'like', $prefix.'%')
            ->orderByDesc('receipt_number')
            ->value('receipt_number');
        $seq = $last ? ((int) substr((string) $last, -4)) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateGrantUtilization(AccountingIncomeEntry $entry, array $data): AccountingIncomeEntry
    {
        if ($entry->income_kind !== AccountingIncomeEntry::KIND_GOVERNMENT_GRANT) {
            $this->fail('income_kind', 'Utilization report is only applicable for government grants.');
        }
        $utilization = round((float) ($data['utilization_amount'] ?? 0), 2);
        if ($utilization < 0) {
            $this->fail('utilization_amount', 'Utilization amount cannot be negative.');
        }
        if ($utilization > round((float) $entry->amount, 2)) {
            $this->fail('utilization_amount', 'Utilization amount cannot exceed the grant amount.');
        }

        $entry->update([
            'utilization_amount' => $utilization,
            'utilization_report' => $data['utilization_report'] ?? null,
            'utilization_submitted_at' => now(),
        ]);

        return $entry->fresh(['incomeAccount', 'receivedInAccount', 'voucher']);
    }

    /**
     * @return array<string, mixed>
     */
    public function acknowledgementLetter(AccountingIncomeEntry $entry): array
    {
        if ($entry->income_kind !== AccountingIncomeEntry::KIND_DONATION) {
            $this->fail('income_kind', 'Acknowledgement letter is only available for donation entries.');
        }
        $entry->loadMissing(['tenant', 'fund', 'incomeAccount']);
        $schoolName = $entry->tenant?->name_en ?: ($entry->tenant?->name_bn ?: 'School');
        $amount = number_format((float) $entry->amount, 2);
        $date = $entry->entry_date?->toDateString();
        $purpose = $entry->fund?->purpose ?: $entry->notes;

        return [
            'receipt_number' => $entry->receipt_number,
            'date' => $date,
            'school_name' => $schoolName,
            'donor_name' => $entry->donor_name,
            'donor_info' => $entry->donor_info,
            'amount' => (float) $entry->amount,
            'donation_type' => $entry->donation_type,
            'fund_name' => $entry->fund?->name,
            'purpose' => $purpose,
            'payment_method' => $entry->payment_method,
            'reference_number' => $entry->reference_number,
            'body' => "Dear {$entry->donor_name},\n\nOn behalf of {$schoolName}, we gratefully acknowledge your generous donation of BDT {$amount} received on {$date} (Receipt No: {$entry->receipt_number})."
                .($purpose ? " The donation is designated for: {$purpose}." : '')
                ."\n\nThank you for your kind support.",
            'issued_at' => now()->toDateTimeString(),
        ];
    }

    // ── Custom Income Categories ────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createCategory(string $tenantId, array $data, ?string $userId = null): AccountingIncomeCategory
    {
        $this->chart->ensureDefaults($tenantId);

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $this->fail('name', 'Category name is required.');
        }
        if (AccountingIncomeCategory::where('tenant_id', $tenantId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            $this->fail('name', 'Category name already exists.');
        }

        if (! empty($data['account_id'])) {
            $account = Account::where('tenant_id', $tenantId)->where('id', $data['account_id'])->first();
            if (! $account) {
                $this->fail('account_id', 'Account not found.');
            }
            if ($account->account_group !== 'income') {
                $this->fail('account_id', 'Category account must be an income account.');
            }
            if ($account->status !== Account::STATUS_ACTIVE) {
                $this->fail('account_id', 'Category account is inactive.');
            }
        } else {
            $root = Account::where('tenant_id', $tenantId)->where('code', '4000')->first()
                ?: Account::where('tenant_id', $tenantId)->where('account_group', 'income')->whereNull('parent_id')->orderBy('code')->first();
            $account = $this->chart->createAccount($tenantId, [
                'name_en' => $name,
                'account_group' => 'income',
                'parent_id' => $root?->id,
                'account_category' => 'Custom Income',
                'description' => $data['description'] ?? null,
                'status' => Account::STATUS_ACTIVE,
            ], $userId);
        }

        return AccountingIncomeCategory::create([
            'tenant_id' => $tenantId,
            'name' => $name,
            'description' => $data['description'] ?? null,
            'account_id' => $account->id,
            'is_active' => true,
            'is_demo' => false,
            'created_by' => $userId,
        ])->load('account');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateCategory(AccountingIncomeCategory $category, array $data): AccountingIncomeCategory
    {
        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                $this->fail('name', 'Category name is required.');
            }
            if (AccountingIncomeCategory::where('tenant_id', $category->tenant_id)
                ->where('id', '!=', $category->id)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->exists()) {
                $this->fail('name', 'Category name already exists.');
            }
            $category->name = $name;
        }

        if (! empty($data['account_id']) && $data['account_id'] !== $category->account_id) {
            $account = Account::where('tenant_id', $category->tenant_id)->where('id', $data['account_id'])->first();
            if (! $account) {
                $this->fail('account_id', 'Account not found.');
            }
            if ($account->account_group !== 'income') {
                $this->fail('account_id', 'Category account must be an income account.');
            }
            if ($account->status !== Account::STATUS_ACTIVE) {
                $this->fail('account_id', 'Category account is inactive.');
            }
            $category->account_id = $account->id;
        }

        if (array_key_exists('description', $data)) {
            $category->description = $data['description'];
        }
        if (array_key_exists('is_active', $data)) {
            $category->is_active = (bool) $data['is_active'];
        }

        $category->save();

        return $category->fresh('account');
    }

    // ── Restricted Funds ────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createFund(string $tenantId, array $data, ?string $userId = null): AccountingRestrictedFund
    {
        $this->chart->ensureDefaults($tenantId);

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $this->fail('name', 'Fund name is required.');
        }
        if (AccountingRestrictedFund::where('tenant_id', $tenantId)->where('name', $name)->exists()) {
            $this->fail('name', 'Restricted fund name already exists.');
        }

        $fundType = (string) ($data['fund_type'] ?? AccountingRestrictedFund::TYPE_CUSTOM);
        if (! in_array($fundType, AccountingRestrictedFund::TYPES, true)) {
            $this->fail('fund_type', 'Fund type must be scholarship, infrastructure or custom.');
        }

        if (! empty($data['account_id'])) {
            $account = Account::where('tenant_id', $tenantId)->where('id', $data['account_id'])->first();
            if (! $account) {
                $this->fail('account_id', 'Account not found.');
            }
            if ($account->account_group !== 'equity') {
                $this->fail('account_id', 'Restricted fund account must be an equity account.');
            }
            if ($account->status !== Account::STATUS_ACTIVE) {
                $this->fail('account_id', 'Restricted fund account is inactive.');
            }
        } else {
            $mappingKey = match ($fundType) {
                AccountingRestrictedFund::TYPE_SCHOLARSHIP => 'restricted_fund_scholarship',
                AccountingRestrictedFund::TYPE_INFRASTRUCTURE => 'restricted_fund_infrastructure',
                default => 'restricted_fund_custom',
            };
            $account = $this->ledger->resolveAccount($tenantId, $mappingKey, 'equity');
        }

        return AccountingRestrictedFund::create([
            'tenant_id' => $tenantId,
            'name' => $name,
            'fund_type' => $fundType,
            'account_id' => $account->id,
            'purpose' => $data['purpose'] ?? null,
            'total_received' => 0,
            'total_used' => 0,
            'balance' => 0,
            'is_active' => true,
            'is_demo' => false,
            'created_by' => $userId,
        ])->load('account');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateFund(AccountingRestrictedFund $fund, array $data): AccountingRestrictedFund
    {
        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                $this->fail('name', 'Fund name is required.');
            }
            if (AccountingRestrictedFund::where('tenant_id', $fund->tenant_id)->where('id', '!=', $fund->id)->where('name', $name)->exists()) {
                $this->fail('name', 'Restricted fund name already exists.');
            }
            $fund->name = $name;
        }

        if (array_key_exists('fund_type', $data) && $data['fund_type'] !== null) {
            if (! in_array($data['fund_type'], AccountingRestrictedFund::TYPES, true)) {
                $this->fail('fund_type', 'Fund type must be scholarship, infrastructure or custom.');
            }
            $fund->fund_type = $data['fund_type'];
        }

        if (! empty($data['account_id']) && $data['account_id'] !== $fund->account_id) {
            if ($fund->incomeEntries()->exists() || $fund->usages()->exists()) {
                $this->fail('account_id', 'Fund account cannot be changed after transactions exist.');
            }
            $account = Account::where('tenant_id', $fund->tenant_id)->where('id', $data['account_id'])->first();
            if (! $account) {
                $this->fail('account_id', 'Account not found.');
            }
            if ($account->account_group !== 'equity') {
                $this->fail('account_id', 'Restricted fund account must be an equity account.');
            }
            if ($account->status !== Account::STATUS_ACTIVE) {
                $this->fail('account_id', 'Restricted fund account is inactive.');
            }
            $fund->account_id = $account->id;
        }

        if (array_key_exists('purpose', $data)) {
            $fund->purpose = $data['purpose'];
        }
        if (array_key_exists('is_active', $data)) {
            $fund->is_active = (bool) $data['is_active'];
        }

        $fund->save();

        return $fund->fresh('account');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordFundUsage(AccountingRestrictedFund $fund, array $data, ?string $userId = null): AccountingRestrictedFundUsage
    {
        if (! $fund->is_active) {
            $this->fail('fund', 'Restricted fund is inactive.');
        }
        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Usage amount must be greater than zero.');
        }
        $usageDate = Carbon::parse($data['usage_date'] ?? now())->toDateString();
        $purpose = trim((string) ($data['purpose'] ?? ''));
        if ($purpose === '') {
            $this->fail('purpose', 'Usage purpose is required.');
        }

        $available = round((float) $fund->balance, 2);
        if ($amount > $available + 0.009) {
            $message = "Restriction violation: usage of ৳".number_format($amount, 2)." for fund '{$fund->name}' exceeds available balance of ৳".number_format($available, 2).".";
            $this->chart->alert($fund->tenant_id, 'restriction_violation', $message, AccountingAlert::SEVERITY_CRITICAL, [
                'fund_id' => $fund->id,
                'available_balance' => $available,
                'requested_amount' => $amount,
            ]);
            $this->fail('amount', $message);
        }

        if (! empty($data['payment_account_id'])) {
            $creditAccount = Account::where('tenant_id', $fund->tenant_id)->where('id', $data['payment_account_id'])->first();
            if (! $creditAccount) {
                $this->fail('payment_account_id', 'Payment account not found.');
            }
            if ($creditAccount->account_group !== 'asset') {
                $this->fail('payment_account_id', 'Payment account must be an asset account.');
            }
            if ($creditAccount->status !== Account::STATUS_ACTIVE) {
                $this->fail('payment_account_id', 'Payment account is inactive.');
            }
        } else {
            $creditAccount = $this->ledger->depositAccountFor($fund->tenant_id, $data['payment_method'] ?? 'cash');
        }

        $debitAccount = Account::where('tenant_id', $fund->tenant_id)->where('id', $fund->account_id)->first();
        if (! $debitAccount || $debitAccount->status !== Account::STATUS_ACTIVE) {
            $this->fail('fund', 'Restricted fund account is inactive or missing.');
        }

        return DB::transaction(function () use ($fund, $amount, $usageDate, $purpose, $data, $debitAccount, $creditAccount, $userId) {
            $usage = AccountingRestrictedFundUsage::create([
                'tenant_id' => $fund->tenant_id,
                'fund_id' => $fund->id,
                'amount' => $amount,
                'usage_date' => $usageDate,
                'purpose' => $purpose,
                'description' => $data['description'] ?? null,
                'is_demo' => false,
                'created_by' => $userId,
            ]);

            $voucher = $this->ledger->postVoucher([
                'tenant_id' => $fund->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_PAYMENT,
                'voucher_date' => $usageDate,
                'narration' => 'Restricted fund usage - '.$fund->name.' - '.$purpose,
                'module' => 'restricted_fund',
                'reference_type' => 'restricted_fund_usage',
                'reference_id' => $usage->id,
                'reference_action' => 'record',
                'entries' => [
                    [
                        'account_id' => $debitAccount->id,
                        'debit' => $amount,
                        'credit' => 0,
                        'description' => 'Restricted fund utilized - '.$purpose,
                    ],
                    [
                        'account_id' => $creditAccount->id,
                        'debit' => 0,
                        'credit' => $amount,
                        'description' => 'Payment from '.$creditAccount->name_en,
                    ],
                ],
                'created_by' => $userId,
                'prepared_by' => $userId,
            ]);

            $usage->update(['voucher_id' => $voucher->id]);

            $fund->refresh();
            $fund->total_used = round((float) $fund->total_used + $amount, 2);
            $fund->balance = round((float) $fund->total_received - (float) $fund->total_used, 2);
            $fund->save();

            return $usage->fresh(['fund', 'voucher']);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function fundReport(string $tenantId, array $filters = []): array
    {
        $fundQuery = AccountingRestrictedFund::where('tenant_id', $tenantId)->with('account')->orderBy('name');
        if (! empty($filters['fund_id'])) {
            $fundQuery->where('id', $filters['fund_id']);
        }
        $funds = $fundQuery->get();

        $usageQuery = AccountingRestrictedFundUsage::where('tenant_id', $tenantId)
            ->with(['fund:id,name', 'voucher:id,voucher_number']);
        if (! empty($filters['fund_id'])) {
            $usageQuery->where('fund_id', $filters['fund_id']);
        }
        if (! empty($filters['date_from'])) {
            $usageQuery->whereDate('usage_date', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $usageQuery->whereDate('usage_date', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        $usages = $usageQuery->orderByDesc('usage_date')->get();

        $byFund = $usages->groupBy('fund_id')->map(fn (Collection $rows) => round((float) $rows->sum('amount'), 2));

        return [
            'summary' => [
                'total_funds' => $funds->count(),
                'total_received' => round((float) $funds->sum('total_received'), 2),
                'total_used' => round((float) $funds->sum('total_used'), 2),
                'balance' => round((float) $funds->sum('balance'), 2),
                'period_usage' => round((float) $usages->sum('amount'), 2),
            ],
            'funds' => $funds->map(fn (AccountingRestrictedFund $fund) => [
                'id' => $fund->id,
                'name' => $fund->name,
                'fund_type' => $fund->fund_type,
                'account_id' => $fund->account_id,
                'account_code' => $fund->account?->code,
                'account_name' => $fund->account?->name_en,
                'purpose' => $fund->purpose,
                'total_received' => (float) $fund->total_received,
                'total_used' => (float) $fund->total_used,
                'balance' => (float) $fund->balance,
                'period_usage' => $byFund[$fund->id] ?? 0.0,
                'is_active' => $fund->is_active,
            ])->values()->all(),
            'usages' => $usages->map(fn (AccountingRestrictedFundUsage $usage) => [
                'id' => $usage->id,
                'fund_id' => $usage->fund_id,
                'fund_name' => $usage->fund?->name,
                'amount' => (float) $usage->amount,
                'usage_date' => $usage->usage_date?->toDateString(),
                'purpose' => $usage->purpose,
                'description' => $usage->description,
                'voucher_id' => $usage->voucher_id,
                'voucher_number' => $usage->voucher?->voucher_number,
            ])->all(),
        ];
    }

    // ── Recurring Incomes ───────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createRecurring(string $tenantId, array $data, ?string $userId = null): AccountingRecurringIncome
    {
        $this->chart->ensureDefaults($tenantId);

        $category = null;
        if (! empty($data['income_category_id'])) {
            $category = AccountingIncomeCategory::where('tenant_id', $tenantId)->where('id', $data['income_category_id'])->first();
            if (! $category) {
                $this->fail('income_category_id', 'Income category not found.');
            }
            if (! $category->is_active) {
                $this->fail('income_category_id', 'Income category is inactive.');
            }
        }

        $accountId = $data['income_account_id'] ?? $category?->account_id ?? null;
        if (! $accountId) {
            $this->fail('income_account_id', 'Income account is required.');
        }
        $account = Account::where('tenant_id', $tenantId)->where('id', $accountId)->first();
        if (! $account) {
            $this->fail('income_account_id', 'Income account not found.');
        }
        if ($account->account_group !== 'income') {
            $this->fail('income_account_id', 'Income account must be an income group account.');
        }
        if ($account->status !== Account::STATUS_ACTIVE) {
            $this->fail('income_account_id', 'Income account is inactive.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Amount must be greater than zero.');
        }
        $frequency = (string) ($data['frequency'] ?? '');
        if (! in_array($frequency, AccountingRecurringIncome::FREQUENCIES, true)) {
            $this->fail('frequency', 'Frequency must be monthly, quarterly or yearly.');
        }
        $startDate = Carbon::parse($data['start_date'] ?? now())->toDateString();
        $endDate = ! empty($data['end_date']) ? Carbon::parse($data['end_date'])->toDateString() : null;
        if ($endDate && $endDate < $startDate) {
            $this->fail('end_date', 'End date must be after or equal to start date.');
        }
        $nextRunDate = ! empty($data['next_run_date']) ? Carbon::parse($data['next_run_date'])->toDateString() : $startDate;
        if ($nextRunDate < $startDate) {
            $this->fail('next_run_date', 'Next run date cannot be before start date.');
        }

        return AccountingRecurringIncome::create([
            'tenant_id' => $tenantId,
            'income_account_id' => $account->id,
            'income_category_id' => $category?->id,
            'amount' => $amount,
            'frequency' => $frequency,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'auto_record' => array_key_exists('auto_record', $data) ? (bool) $data['auto_record'] : true,
            'next_run_date' => $nextRunDate,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'description' => $data['description'] ?? null,
            'is_demo' => false,
            'created_by' => $userId,
        ])->load(['incomeAccount', 'incomeCategory']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateRecurring(AccountingRecurringIncome $recurring, array $data): AccountingRecurringIncome
    {
        if (! empty($data['income_category_id']) && $data['income_category_id'] !== $recurring->income_category_id) {
            $category = AccountingIncomeCategory::where('tenant_id', $recurring->tenant_id)->where('id', $data['income_category_id'])->first();
            if (! $category) {
                $this->fail('income_category_id', 'Income category not found.');
            }
            if (! $category->is_active) {
                $this->fail('income_category_id', 'Income category is inactive.');
            }
            $recurring->income_category_id = $category->id;
        } elseif (array_key_exists('income_category_id', $data) && $data['income_category_id'] === null) {
            $recurring->income_category_id = null;
        }

        if (! empty($data['income_account_id']) && $data['income_account_id'] !== $recurring->income_account_id) {
            $account = Account::where('tenant_id', $recurring->tenant_id)->where('id', $data['income_account_id'])->first();
            if (! $account) {
                $this->fail('income_account_id', 'Income account not found.');
            }
            if ($account->account_group !== 'income') {
                $this->fail('income_account_id', 'Income account must be an income group account.');
            }
            if ($account->status !== Account::STATUS_ACTIVE) {
                $this->fail('income_account_id', 'Income account is inactive.');
            }
            $recurring->income_account_id = $account->id;
        }

        if (array_key_exists('amount', $data) && $data['amount'] !== null) {
            $amount = round((float) $data['amount'], 2);
            if ($amount <= 0) {
                $this->fail('amount', 'Amount must be greater than zero.');
            }
            $recurring->amount = $amount;
        }

        $scheduleChanged = false;
        if (array_key_exists('frequency', $data) && $data['frequency'] !== null) {
            if (! in_array($data['frequency'], AccountingRecurringIncome::FREQUENCIES, true)) {
                $this->fail('frequency', 'Frequency must be monthly, quarterly or yearly.');
            }
            if ($data['frequency'] !== $recurring->frequency) {
                $recurring->frequency = $data['frequency'];
                $scheduleChanged = true;
            }
        }
        if (array_key_exists('start_date', $data) && $data['start_date'] !== null) {
            $startDate = Carbon::parse($data['start_date'])->toDateString();
            if ($startDate !== $recurring->start_date?->toDateString()) {
                $recurring->start_date = $startDate;
                $scheduleChanged = true;
            }
        }
        if (array_key_exists('end_date', $data)) {
            $recurring->end_date = $data['end_date'] ? Carbon::parse($data['end_date'])->toDateString() : null;
        }
        if ($recurring->end_date && $recurring->start_date && $recurring->end_date->toDateString() < $recurring->start_date->toDateString()) {
            $this->fail('end_date', 'End date must be after or equal to start date.');
        }

        if (! empty($data['next_run_date'])) {
            $nextRunDate = Carbon::parse($data['next_run_date'])->toDateString();
            if ($recurring->start_date && $nextRunDate < $recurring->start_date->toDateString()) {
                $this->fail('next_run_date', 'Next run date cannot be before start date.');
            }
            $recurring->next_run_date = $nextRunDate;
        } elseif ($scheduleChanged && ! $recurring->last_processed_at) {
            $recurring->next_run_date = $recurring->start_date?->toDateString();
        }

        if (array_key_exists('auto_record', $data)) {
            $recurring->auto_record = (bool) $data['auto_record'];
        }
        if (array_key_exists('is_active', $data)) {
            $recurring->is_active = (bool) $data['is_active'];
        }
        if (array_key_exists('description', $data)) {
            $recurring->description = $data['description'];
        }

        $recurring->save();

        return $recurring->fresh(['incomeAccount', 'incomeCategory']);
    }

    /**
     * Process due recurring incomes: auto-post entries or create reminder alerts.
     *
     * @return array{tenants: int, posted: int, reminded: int, skipped: int}
     */
    public function processRecurring(?string $tenantId = null, ?Carbon $asOf = null): array
    {
        $today = ($asOf ?? now())->copy()->startOfDay();
        $query = AccountingRecurringIncome::where('is_active', true)
            ->whereNotNull('next_run_date')
            ->whereDate('next_run_date', '<=', $today->toDateString())
            ->orderBy('next_run_date');

        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $due = $query->get();
        $result = ['tenants' => [], 'posted' => 0, 'reminded' => 0, 'skipped' => 0];

        foreach ($due as $recurring) {
            $result['tenants'][$recurring->tenant_id] = true;
            try {
                $runDate = $recurring->next_run_date?->toDateString();
                if (! $runDate) {
                    continue;
                }
                if ($recurring->end_date && $recurring->end_date->toDateString() < $runDate) {
                    $recurring->update(['is_active' => false]);
                    $result['skipped']++;
                    continue;
                }

                $updates = [];
                if ($recurring->auto_record) {
                    $exists = AccountingIncomeEntry::where('tenant_id', $recurring->tenant_id)
                        ->where('recurring_income_id', $recurring->id)
                        ->whereDate('entry_date', $runDate)
                        ->exists();

                    if (! $exists) {
                        $this->createIncome($recurring->tenant_id, [
                            'income_kind' => $recurring->income_category_id
                                ? AccountingIncomeEntry::KIND_CUSTOM
                                : AccountingIncomeEntry::KIND_OTHER,
                            'income_category_id' => $recurring->income_category_id,
                            'income_account_id' => $recurring->income_account_id,
                            'amount' => (float) $recurring->amount,
                            'entry_date' => $runDate,
                            'payment_method' => 'cash',
                            'recurring_income_id' => $recurring->id,
                            'notes' => 'Auto-posted recurring income'.($recurring->description ? ': '.$recurring->description : ''),
                        ], $recurring->created_by);
                    }
                    $updates['last_processed_at'] = now();
                    $result['posted']++;
                } else {
                    $alreadyReminded = AccountingAlert::where('tenant_id', $recurring->tenant_id)
                        ->where('alert_type', 'recurring_income_due')
                        ->where('is_read', false)
                        ->get()
                        ->contains(fn (AccountingAlert $a) => ($a->context['recurring_income_id'] ?? null) === $recurring->id
                            && ($a->context['due_date'] ?? null) === $runDate);

                    if (! $alreadyReminded) {
                        $this->chart->alert(
                            $recurring->tenant_id,
                            'recurring_income_due',
                            'Recurring income due: ৳'.number_format((float) $recurring->amount, 2).' on '.$runDate
                                .($recurring->description ? ' ('.$recurring->description.')' : ''),
                            AccountingAlert::SEVERITY_INFO,
                            [
                                'recurring_income_id' => $recurring->id,
                                'due_date' => $runDate,
                                'amount' => (float) $recurring->amount,
                            ]
                        );
                    }
                    $updates['last_reminded_at'] = now();
                    $result['reminded']++;
                }

                $next = $this->advanceRecurringDate(Carbon::parse($runDate), $recurring->frequency);
                $updates['next_run_date'] = $next->toDateString();
                if ($recurring->end_date && $next->gt($recurring->end_date)) {
                    $updates['is_active'] = false;
                }
                $recurring->update($updates);
            } catch (\Throwable $e) {
                Log::error('Accounting recurring income processing failed', [
                    'tenant_id' => $recurring->tenant_id,
                    'recurring_income_id' => $recurring->id,
                    'error' => $e->getMessage(),
                ]);
                $this->chart->alert(
                    $recurring->tenant_id,
                    'recurring_income_failed',
                    'Recurring income processing failed: '.$e->getMessage(),
                    AccountingAlert::SEVERITY_CRITICAL,
                    ['recurring_income_id' => $recurring->id]
                );
                $result['skipped']++;
            }
        }

        $result['tenants'] = count($result['tenants']);

        return $result;
    }

    private function advanceRecurringDate(Carbon $date, string $frequency): Carbon
    {
        $months = match ($frequency) {
            AccountingRecurringIncome::FREQUENCY_QUARTERLY => 3,
            AccountingRecurringIncome::FREQUENCY_YEARLY => 12,
            default => 1,
        };

        $day = $date->day;
        $target = $date->copy()->startOfMonth()->addMonths($months);
        $target->day = min($day, $target->daysInMonth);

        return $target;
    }

    /**
     * @return array<string, mixed>
     */
    public function recurringDashboard(string $tenantId): array
    {
        $all = AccountingRecurringIncome::where('tenant_id', $tenantId)
            ->with(['incomeAccount:id,code,name_en', 'incomeCategory:id,name'])
            ->orderBy('next_run_date')
            ->get();

        $active = $all->where('is_active', true)->values();
        $today = now()->toDateString();

        $dueNow = $active->filter(fn (AccountingRecurringIncome $r) => $r->next_run_date && $r->next_run_date->toDateString() <= $today)->values();
        $upcoming = $active->filter(fn (AccountingRecurringIncome $r) => $r->next_run_date && $r->next_run_date->toDateString() > $today)->values();

        $monthlyEquivalent = 0.0;
        foreach ($active as $recurring) {
            $amount = (float) $recurring->amount;
            $monthlyEquivalent += match ($recurring->frequency) {
                AccountingRecurringIncome::FREQUENCY_QUARTERLY => $amount / 3,
                AccountingRecurringIncome::FREQUENCY_YEARLY => $amount / 12,
                default => $amount,
            };
        }

        return [
            'summary' => [
                'total_setups' => $all->count(),
                'active_setups' => $active->count(),
                'due_now' => $dueNow->count(),
                'total_active_amount' => round((float) $active->sum('amount'), 2),
                'monthly_equivalent' => round($monthlyEquivalent, 2),
                'auto_record_count' => $active->where('auto_record', true)->count(),
                'reminder_only_count' => $active->where('auto_record', false)->count(),
            ],
            'due_now' => $dueNow,
            'upcoming' => $upcoming,
            'all' => $all,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function upcomingRecurring(string $tenantId, int $windowMonths = 3): array
    {
        $active = AccountingRecurringIncome::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with(['incomeAccount:id,code,name_en', 'incomeCategory:id,name'])
            ->orderBy('next_run_date')
            ->get();

        $today = now()->copy()->startOfDay();
        $windowEnd = $today->copy()->addMonths($windowMonths);
        $occurrences = [];

        foreach ($active as $recurring) {
            $cursor = ($recurring->next_run_date ?? $recurring->start_date)?->copy();
            if (! $cursor) {
                continue;
            }
            $iterations = 0;
            while ($cursor->lt($today) && $iterations < 240) {
                $cursor = $this->advanceRecurringDate($cursor, $recurring->frequency);
                $iterations++;
            }
            while ($cursor->lte($windowEnd) && $iterations < 260) {
                if (! $recurring->end_date || $cursor->lte($recurring->end_date)) {
                    $occurrences[] = [
                        'recurring_income_id' => $recurring->id,
                        'description' => $recurring->description,
                        'amount' => (float) $recurring->amount,
                        'frequency' => $recurring->frequency,
                        'auto_record' => $recurring->auto_record,
                        'due_date' => $cursor->toDateString(),
                        'income_account' => $recurring->incomeAccount ? [
                            'id' => $recurring->incomeAccount->id,
                            'code' => $recurring->incomeAccount->code,
                            'name_en' => $recurring->incomeAccount->name_en,
                        ] : null,
                        'income_category' => $recurring->incomeCategory ? [
                            'id' => $recurring->incomeCategory->id,
                            'name' => $recurring->incomeCategory->name,
                        ] : null,
                    ];
                }
                $cursor = $this->advanceRecurringDate($cursor, $recurring->frequency);
                $iterations++;
            }
        }

        usort($occurrences, fn ($a, $b) => $a['due_date'] <=> $b['due_date']);

        return [
            'window_months' => $windowMonths,
            'upcoming' => $occurrences,
            'total_upcoming' => round((float) array_sum(array_column($occurrences, 'amount')), 2),
        ];
    }

    // ── Income Reports ──────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function feeIncomeSummary(string $tenantId, int $month, int $year, ?string $classId = null, ?string $sectionId = null): array
    {
        $query = StudentFeeBill::where('tenant_id', $tenantId)
            ->where('bill_month', $month)
            ->where('bill_year', $year)
            ->where('status', '!=', StudentFeeBill::STATUS_CANCELLED)
            ->when($classId, fn ($q) => $q->where('school_class_id', $classId))
            ->when($sectionId, fn ($q) => $q->where('school_section_id', $sectionId));

        $totals = (clone $query)->selectRaw(
            'COALESCE(SUM(total_amount), 0) as expected, COALESCE(SUM(paid_amount), 0) as collected, COALESCE(SUM(due_amount), 0) as outstanding'
        )->first();

        $expected = round((float) ($totals->expected ?? 0), 2);
        $collected = round((float) ($totals->collected ?? 0), 2);
        $outstanding = round((float) ($totals->outstanding ?? 0), 2);

        $byClassSection = (clone $query)
            ->with(['schoolClass:id,class_name', 'schoolSection:id,section_name'])
            ->selectRaw('school_class_id, school_section_id, COALESCE(SUM(total_amount), 0) as expected, COALESCE(SUM(paid_amount), 0) as collected, COALESCE(SUM(due_amount), 0) as outstanding')
            ->groupBy('school_class_id', 'school_section_id')
            ->orderBy('school_class_id')
            ->orderBy('school_section_id')
            ->get()
            ->map(fn ($row) => [
                'school_class_id' => $row->school_class_id,
                'class_name' => $row->schoolClass?->class_name,
                'school_section_id' => $row->school_section_id,
                'section_name' => $row->schoolSection?->section_name,
                'expected' => round((float) $row->expected, 2),
                'collected' => round((float) $row->collected, 2),
                'outstanding' => round((float) $row->outstanding, 2),
            ])->values()->all();

        $byCategory = DB::table('bill_items')
            ->join('student_fee_bills', 'student_fee_bills.id', '=', 'bill_items.bill_id')
            ->leftJoin('fee_heads', 'fee_heads.id', '=', 'bill_items.fee_head_id')
            ->where('bill_items.tenant_id', $tenantId)
            ->where('student_fee_bills.tenant_id', $tenantId)
            ->where('student_fee_bills.bill_month', $month)
            ->where('student_fee_bills.bill_year', $year)
            ->where('student_fee_bills.status', '!=', StudentFeeBill::STATUS_CANCELLED)
            ->when($classId, fn ($q) => $q->where('student_fee_bills.school_class_id', $classId))
            ->when($sectionId, fn ($q) => $q->where('student_fee_bills.school_section_id', $sectionId))
            ->groupBy('fee_heads.head_type')
            ->selectRaw("COALESCE(fee_heads.head_type, 'other') as fee_type, COALESCE(SUM(bill_items.amount), 0) as expected, COALESCE(SUM(bill_items.paid_amount), 0) as collected")
            ->orderByDesc('expected')
            ->get()
            ->map(function ($row) {
                $expectedCat = round((float) $row->expected, 2);
                $collectedCat = round((float) $row->collected, 2);

                return [
                    'fee_type' => $row->fee_type,
                    'fee_category' => ucwords(str_replace('_', ' ', (string) $row->fee_type)),
                    'expected' => $expectedCat,
                    'collected' => $collectedCat,
                    'outstanding' => round(max($expectedCat - $collectedCat, 0), 2),
                ];
            })->all();

        return [
            'period' => ['month' => $month, 'year' => $year],
            'filters' => ['class_id' => $classId, 'section_id' => $sectionId],
            'summary' => [
                'expected' => $expected,
                'collected' => $collected,
                'outstanding' => $outstanding,
                'collection_rate' => $expected > 0 ? round(($collected / $expected) * 100, 2) : 0.0,
            ],
            'by_class_section' => $byClassSection,
            'by_fee_category' => $byCategory,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function transportIncomeReport(string $tenantId, ?string $from = null, ?string $to = null): array
    {
        [$fromDate, $toDate] = $this->normalizeDateRange($from, $to);
        $this->chart->ensureDefaults($tenantId);

        $accounts = $this->moduleAccounts($tenantId, ['fee_transport', 'transport_student_fee', 'transport_charter', 'transport_rent']);
        $accountIds = array_map(fn (Account $a) => $a->id, $accounts);
        $net = $this->ledgerNetByAccounts($tenantId, $accountIds, $fromDate, $toDate);

        $byAccount = array_map(fn (Account $a) => [
            'account_id' => $a->id,
            'code' => $a->code,
            'name_en' => $a->name_en,
            'amount' => $net[$a->id]['net'] ?? 0.0,
        ], $accounts);
        $total = round((float) array_sum(array_column($byAccount, 'amount')), 2);

        $byRoute = DB::table('fee_payments')
            ->join('payment_allocations', 'payment_allocations.payment_id', '=', 'fee_payments.id')
            ->join('bill_items', 'bill_items.id', '=', 'payment_allocations.bill_item_id')
            ->join('fee_heads', 'fee_heads.id', '=', 'bill_items.fee_head_id')
            ->leftJoin('student_transport_assignments', function ($join) {
                $join->on('student_transport_assignments.student_id', '=', 'fee_payments.student_id')
                    ->where('student_transport_assignments.status', '=', 'active');
            })
            ->leftJoin('transport_routes', 'transport_routes.id', '=', 'student_transport_assignments.route_id')
            ->where('fee_payments.tenant_id', $tenantId)
            ->where('fee_payments.status', 'confirmed')
            ->where('fee_heads.head_type', 'transport')
            ->whereDate('fee_payments.paid_at', '>=', $fromDate)
            ->whereDate('fee_payments.paid_at', '<=', $toDate)
            ->groupBy('transport_routes.id', 'transport_routes.route_name')
            ->selectRaw("transport_routes.id as route_id, COALESCE(transport_routes.route_name, 'Unassigned') as route_name, COALESCE(SUM(payment_allocations.amount), 0) as amount")
            ->orderByDesc('amount')
            ->get()
            ->map(fn ($row) => [
                'route_id' => $row->route_id,
                'route_name' => $row->route_name,
                'amount' => round((float) $row->amount, 2),
            ])->all();

        $vehicles = [];
        $rentRows = DB::table('transport_rent_invoices')
            ->join('vehicle_rent_contracts', 'vehicle_rent_contracts.id', '=', 'transport_rent_invoices.contract_id')
            ->join('vehicles', 'vehicles.id', '=', 'vehicle_rent_contracts.vehicle_id')
            ->where('transport_rent_invoices.tenant_id', $tenantId)
            ->where('transport_rent_invoices.status', 'paid')
            ->whereDate('transport_rent_invoices.paid_at', '>=', $fromDate)
            ->whereDate('transport_rent_invoices.paid_at', '<=', $toDate)
            ->groupBy('vehicles.id', 'vehicles.vehicle_name', 'vehicles.registration_number')
            ->selectRaw('vehicles.id as vehicle_id, vehicles.vehicle_name as vehicle_name, vehicles.registration_number as registration_number, COALESCE(SUM(COALESCE(transport_rent_invoices.paid_amount, transport_rent_invoices.amount)), 0) as amount')
            ->get();
        foreach ($rentRows as $row) {
            $vehicles[$row->vehicle_id] = [
                'vehicle_id' => $row->vehicle_id,
                'vehicle_name' => $row->vehicle_name,
                'registration_number' => $row->registration_number,
                'rent_income' => round((float) $row->amount, 2),
                'charter_income' => 0.0,
            ];
        }

        $charterRows = DB::table('transport_charter_trips')
            ->join('vehicles', 'vehicles.id', '=', 'transport_charter_trips.vehicle_id')
            ->where('transport_charter_trips.tenant_id', $tenantId)
            ->where('transport_charter_trips.status', 'completed')
            ->whereDate('transport_charter_trips.trip_datetime', '>=', $fromDate)
            ->whereDate('transport_charter_trips.trip_datetime', '<=', $toDate)
            ->groupBy('vehicles.id', 'vehicles.vehicle_name', 'vehicles.registration_number')
            ->selectRaw('vehicles.id as vehicle_id, vehicles.vehicle_name as vehicle_name, vehicles.registration_number as registration_number, COALESCE(SUM(GREATEST(transport_charter_trips.agreed_amount - transport_charter_trips.balance_amount, 0)), 0) as amount')
            ->get();
        foreach ($charterRows as $row) {
            if (! isset($vehicles[$row->vehicle_id])) {
                $vehicles[$row->vehicle_id] = [
                    'vehicle_id' => $row->vehicle_id,
                    'vehicle_name' => $row->vehicle_name,
                    'registration_number' => $row->registration_number,
                    'rent_income' => 0.0,
                    'charter_income' => 0.0,
                ];
            }
            $vehicles[$row->vehicle_id]['charter_income'] = round((float) $row->amount, 2);
        }
        $byVehicle = array_values(array_map(function ($v) {
            $v['total_income'] = round($v['rent_income'] + $v['charter_income'], 2);

            return $v;
        }, $vehicles));

        return [
            'from' => $fromDate,
            'to' => $toDate,
            'total_income' => $total,
            'by_account' => $byAccount,
            'by_route' => $byRoute,
            'by_vehicle' => $byVehicle,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function canteenIncomeReport(string $tenantId, ?string $from = null, ?string $to = null): array
    {
        [$fromDate, $toDate] = $this->normalizeDateRange($from, $to);
        $this->chart->ensureDefaults($tenantId);

        $accounts = $this->moduleAccounts($tenantId, [
            'canteen_sale', 'canteen_wallet_recharge_commission', 'canteen_vendor_rent', 'canteen_revenue_share',
        ]);
        $accountIds = array_map(fn (Account $a) => $a->id, $accounts);
        $net = $this->ledgerNetByAccounts($tenantId, $accountIds, $fromDate, $toDate, ['canteen']);

        $byAccount = array_map(fn (Account $a) => [
            'account_id' => $a->id,
            'code' => $a->code,
            'name_en' => $a->name_en,
            'amount' => $net[$a->id]['net'] ?? 0.0,
        ], $accounts);
        $total = round((float) array_sum(array_column($byAccount, 'amount')), 2);

        $salesByPaymentMethod = DB::table('canteen_pos_sale_payments as p')
            ->join('canteen_pos_sales as s', 's.id', '=', 'p.pos_sale_id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.status', 'completed')
            ->whereDate('s.created_at', '>=', $fromDate)
            ->whereDate('s.created_at', '<=', $toDate)
            ->groupBy('p.payment_method')
            ->selectRaw('p.payment_method as payment_method, COALESCE(SUM(p.amount), 0) as amount, COUNT(DISTINCT s.id) as sale_count')
            ->get()
            ->map(fn ($row) => [
                'payment_method' => $row->payment_method,
                'amount' => round((float) $row->amount, 2),
                'sale_count' => (int) $row->sale_count,
            ])->all();

        $dailySales = DB::table('canteen_pos_sales')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->whereDate('created_at', '>=', $fromDate)
            ->whereDate('created_at', '<=', $toDate)
            ->groupByRaw('DATE(created_at)')
            ->selectRaw('DATE(created_at) as sale_date, COALESCE(SUM(total_amount), 0) as total_amount, COUNT(*) as sale_count')
            ->orderBy('sale_date')
            ->get()
            ->map(fn ($row) => [
                'sale_date' => (string) $row->sale_date,
                'total_amount' => round((float) $row->total_amount, 2),
                'sale_count' => (int) $row->sale_count,
            ])->all();

        return [
            'from' => $fromDate,
            'to' => $toDate,
            'total_income' => $total,
            'by_account' => $byAccount,
            'sales_by_payment_method' => $salesByPaymentMethod,
            'daily_sales' => $dailySales,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function hostelIncomeReport(string $tenantId, ?string $from = null, ?string $to = null): array
    {
        [$fromDate, $toDate] = $this->normalizeDateRange($from, $to);
        $this->chart->ensureDefaults($tenantId);

        $accounts = $this->moduleAccounts($tenantId, [
            'hostel_room_rent', 'fee_residential', 'hostel_meal', 'fee_meal', 'hostel_utility', 'hostel_damage_recovery',
        ]);
        $accountIds = array_map(fn (Account $a) => $a->id, $accounts);
        $net = $this->ledgerNetByAccounts($tenantId, $accountIds, $fromDate, $toDate);

        $byAccount = array_map(fn (Account $a) => [
            'account_id' => $a->id,
            'code' => $a->code,
            'name_en' => $a->name_en,
            'amount' => $net[$a->id]['net'] ?? 0.0,
        ], $accounts);
        $totalIncome = round((float) array_sum(array_column($byAccount, 'amount')), 2);

        $depositQuery = HostelSecurityDeposit::where('tenant_id', $tenantId)
            ->whereNotNull('paid_at')
            ->whereDate('paid_at', '>=', $fromDate)
            ->whereDate('paid_at', '<=', $toDate);
        $depositsReceived = round((float) (clone $depositQuery)->sum('amount'), 2);

        $refundsPaid = round((float) HostelDepositRefund::where('tenant_id', $tenantId)
            ->where('status', HostelDepositRefund::STATUS_PAID)
            ->whereNotNull('paid_at')
            ->whereDate('paid_at', '>=', $fromDate)
            ->whereDate('paid_at', '<=', $toDate)
            ->sum('net_amount'), 2);

        return [
            'from' => $fromDate,
            'to' => $toDate,
            'total_income' => $totalIncome,
            'by_account' => $byAccount,
            'security_deposits_received' => $depositsReceived,
            'deposit_refunds_paid' => $refundsPaid,
            'note' => 'Security deposit is a liability, not income.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function bankInterestSummary(string $tenantId, int $year, ?string $bankAccountId = null): array
    {
        $entries = AccountingIncomeEntry::where('tenant_id', $tenantId)
            ->where('income_kind', AccountingIncomeEntry::KIND_BANK_INTEREST)
            ->when($bankAccountId, fn ($q) => $q->where('bank_account_id', $bankAccountId))
            ->whereYear('entry_date', $year)
            ->orderBy('entry_date')
            ->get();

        $monthly = [];
        for ($m = 1; $m <= 12; $m++) {
            $monthly[$m] = ['month' => $m, 'gross' => 0.0, 'tds' => 0.0, 'net' => 0.0, 'count' => 0];
        }
        $byBank = [];
        $totals = ['gross' => 0.0, 'tds' => 0.0, 'net' => 0.0, 'count' => 0];

        foreach ($entries as $entry) {
            $gross = round((float) $entry->amount, 2);
            $tds = round((float) $entry->tds_amount, 2);
            $net = round($gross - $tds, 2);
            $month = (int) $entry->entry_date->format('n');

            $monthly[$month]['gross'] = round($monthly[$month]['gross'] + $gross, 2);
            $monthly[$month]['tds'] = round($monthly[$month]['tds'] + $tds, 2);
            $monthly[$month]['net'] = round($monthly[$month]['net'] + $net, 2);
            $monthly[$month]['count']++;

            $key = $entry->bank_account_id ?: 'unassigned';
            if (! isset($byBank[$key])) {
                $byBank[$key] = [
                    'bank_account_id' => $entry->bank_account_id,
                    'gross' => 0.0,
                    'tds' => 0.0,
                    'net' => 0.0,
                    'count' => 0,
                ];
            }
            $byBank[$key]['gross'] = round($byBank[$key]['gross'] + $gross, 2);
            $byBank[$key]['tds'] = round($byBank[$key]['tds'] + $tds, 2);
            $byBank[$key]['net'] = round($byBank[$key]['net'] + $net, 2);
            $byBank[$key]['count']++;

            $totals['gross'] = round($totals['gross'] + $gross, 2);
            $totals['tds'] = round($totals['tds'] + $tds, 2);
            $totals['net'] = round($totals['net'] + $net, 2);
            $totals['count']++;
        }

        return [
            'year' => $year,
            'monthly' => array_values($monthly),
            'by_bank_account' => array_values($byBank),
            'totals' => $totals,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function eventIncomeReport(string $tenantId, ?string $eventName = null, ?string $from = null, ?string $to = null): array
    {
        $query = AccountingIncomeEntry::where('tenant_id', $tenantId)
            ->where('income_kind', AccountingIncomeEntry::KIND_EVENT)
            ->when($eventName, fn ($q) => $q->where('event_name', 'like', '%'.$eventName.'%'));
        if ($from) {
            $query->whereDate('entry_date', '>=', Carbon::parse($from)->toDateString());
        }
        if ($to) {
            $query->whereDate('entry_date', '<=', Carbon::parse($to)->toDateString());
        }
        $entries = $query->orderBy('entry_date')->get();

        $events = [];
        $byType = [];
        foreach ($entries as $entry) {
            $name = $entry->event_name ?: 'Unnamed Event';
            $type = $entry->event_income_type ?: 'other';
            $amount = round((float) $entry->amount, 2);
            if (! isset($events[$name])) {
                $events[$name] = ['event_name' => $name, 'total_amount' => 0.0, 'by_type' => []];
            }
            $events[$name]['total_amount'] = round($events[$name]['total_amount'] + $amount, 2);
            $events[$name]['by_type'][$type] = round(($events[$name]['by_type'][$type] ?? 0) + $amount, 2);
            $byType[$type] = round(($byType[$type] ?? 0) + $amount, 2);
        }

        $eventList = array_values($events);
        usort($eventList, fn ($a, $b) => $b['total_amount'] <=> $a['total_amount']);

        return [
            'from' => $from ? Carbon::parse($from)->toDateString() : null,
            'to' => $to ? Carbon::parse($to)->toDateString() : null,
            'total_amount' => round((float) $entries->sum('amount'), 2),
            'by_type' => $byType,
            'events' => $eventList,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function customCategoryReport(string $tenantId, ?string $from = null, ?string $to = null, ?string $categoryId = null): array
    {
        $categories = AccountingIncomeCategory::where('tenant_id', $tenantId)
            ->with('account:id,code,name_en')
            ->when($categoryId, fn ($q) => $q->where('id', $categoryId))
            ->orderBy('name')
            ->get();

        $query = AccountingIncomeEntry::where('tenant_id', $tenantId)
            ->whereNotNull('income_category_id')
            ->when($categoryId, fn ($q) => $q->where('income_category_id', $categoryId));
        if ($from) {
            $query->whereDate('entry_date', '>=', Carbon::parse($from)->toDateString());
        }
        if ($to) {
            $query->whereDate('entry_date', '<=', Carbon::parse($to)->toDateString());
        }
        $entries = $query->get(['income_category_id', 'amount']);

        $totals = $entries->groupBy('income_category_id')->map(fn (Collection $rows) => round((float) $rows->sum('amount'), 2));
        $counts = $entries->groupBy('income_category_id')->map(fn (Collection $rows) => $rows->count());

        $rows = $categories->map(fn (AccountingIncomeCategory $c) => [
            'category_id' => $c->id,
            'name' => $c->name,
            'account_id' => $c->account_id,
            'account_code' => $c->account?->code,
            'account_name' => $c->account?->name_en,
            'is_active' => $c->is_active,
            'entry_count' => $counts[$c->id] ?? 0,
            'total_amount' => $totals[$c->id] ?? 0.0,
        ])->sortByDesc('total_amount')->values()->all();

        return [
            'from' => $from ? Carbon::parse($from)->toDateString() : null,
            'to' => $to ? Carbon::parse($to)->toDateString() : null,
            'total_amount' => round((float) $entries->sum('amount'), 2),
            'categories' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function grantUtilizationReport(string $tenantId, ?int $year = null): array
    {
        $query = AccountingIncomeEntry::where('tenant_id', $tenantId)
            ->where('income_kind', AccountingIncomeEntry::KIND_GOVERNMENT_GRANT)
            ->with(['incomeAccount:id,code,name_en', 'receivedInAccount:id,code,name_en']);
        if ($year) {
            $query->whereYear('entry_date', $year);
        }
        $entries = $query->orderBy('entry_date')->get();

        $rows = $entries->map(function (AccountingIncomeEntry $entry) {
            $amount = round((float) $entry->amount, 2);
            $utilized = round((float) $entry->utilization_amount, 2);

            return [
                'id' => $entry->id,
                'receipt_number' => $entry->receipt_number,
                'entry_date' => $entry->entry_date?->toDateString(),
                'grant_authority' => $entry->grant_authority,
                'grant_purpose' => $entry->grant_purpose,
                'documentation_path' => $entry->documentation_path,
                'amount' => $amount,
                'utilization_amount' => $utilized,
                'unutilized_amount' => round($amount - $utilized, 2),
                'utilization_report' => $entry->utilization_report,
                'utilization_submitted_at' => $entry->utilization_submitted_at?->toDateTimeString(),
                'income_account' => $entry->incomeAccount ? [
                    'id' => $entry->incomeAccount->id,
                    'code' => $entry->incomeAccount->code,
                    'name_en' => $entry->incomeAccount->name_en,
                ] : null,
            ];
        })->all();

        $totalGrant = round((float) $entries->sum('amount'), 2);
        $totalUtilized = round((float) $entries->sum('utilization_amount'), 2);

        return [
            'year' => $year,
            'summary' => [
                'total_grant' => $totalGrant,
                'total_utilized' => $totalUtilized,
                'total_unutilized' => round($totalGrant - $totalUtilized, 2),
                'pending_report_count' => $entries->filter(fn (AccountingIncomeEntry $e) => $e->utilization_submitted_at === null)->count(),
            ],
            'grants' => $rows,
        ];
    }

    // ── Helpers ─────────────────────────────────────────────────────

    /**
     * @param  array<int, string>  $mappingKeys
     * @return array<int, Account>
     */
    private function moduleAccounts(string $tenantId, array $mappingKeys): array
    {
        $accounts = [];
        foreach ($mappingKeys as $key) {
            try {
                $account = $this->ledger->resolveAccount($tenantId, $key, 'income');
                $accounts[$account->id] = $account;
            } catch (\Throwable) {
                continue;
            }
        }

        return array_values($accounts);
    }

    /**
     * @param  array<int, string>  $accountIds
     * @param  array<int, string>|null  $modules
     * @return array<string, array{debit: float, credit: float, net: float}>
     */
    private function ledgerNetByAccounts(string $tenantId, array $accountIds, string $from, string $to, ?array $modules = null): array
    {
        if (empty($accountIds)) {
            return [];
        }

        $rows = DB::table('accounting_voucher_entries as e')
            ->join('accounting_vouchers as v', 'v.id', '=', 'e.voucher_id')
            ->where('e.tenant_id', $tenantId)
            ->whereIn('e.account_id', $accountIds)
            ->whereDate('v.voucher_date', '>=', $from)
            ->whereDate('v.voucher_date', '<=', $to)
            ->when($modules, fn ($q) => $q->whereIn('v.module', $modules))
            ->groupBy('e.account_id')
            ->selectRaw('e.account_id as account_id, COALESCE(SUM(e.debit), 0) as total_debit, COALESCE(SUM(e.credit), 0) as total_credit')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $debit = round((float) $row->total_debit, 2);
            $credit = round((float) $row->total_credit, 2);
            $out[$row->account_id] = [
                'debit' => $debit,
                'credit' => $credit,
                'net' => round($credit - $debit, 2),
            ];
        }

        return $out;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function normalizeDateRange(?string $from, ?string $to): array
    {
        $fromDate = $from ? Carbon::parse($from) : now()->startOfMonth();
        $toDate = $to ? Carbon::parse($to) : now();
        if ($fromDate->gt($toDate)) {
            $this->fail('date_from', 'Date from must be before or equal to date to.');
        }

        return [$fromDate->toDateString(), $toDate->toDateString()];
    }
}
