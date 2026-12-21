<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAssetDepreciation;
use App\Models\AccountingBankAccount;
use App\Models\AccountingBankReconciliation;
use App\Models\AccountingFixedAsset;
use App\Models\AccountingMonthClosing;
use App\Models\AccountingMonthClosingLog;
use App\Models\AccountingPettyCashFund;
use App\Models\AccountingPettyCashReconciliation;
use App\Models\AccountingSalaryExpense;
use App\Models\AccountingVoucher;
use App\Models\AccountingYearClosing;
use App\Models\FeePayment;
use App\Models\PayrollProcess;
use App\Models\User;
use App\Models\VendorInvoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class AccountingPeriodService
{
    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingLedgerService $ledger,
        protected AccountingStatementService $statements
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public function isCloseAuthority(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if (in_array($user->user_type, ['super_admin', 'tenant_admin', 'principal', 'admin'], true)) {
            return true;
        }

        return $user->roles()->whereIn('slug', ['super_admin', 'tenant_admin', 'school_admin', 'principal', 'admin'])->exists();
    }

    public function isReopenAuthority(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if (in_array($user->user_type, ['super_admin', 'tenant_admin', 'principal'], true)) {
            return true;
        }

        return $user->roles()->whereIn('slug', ['super_admin', 'tenant_admin', 'school_admin', 'principal'])->exists();
    }

    // ── Monthly closing ────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function monthChecklist(string $tenantId, int $year, int $month): array
    {
        $date = $this->statements->parsePeriod($year, $month);
        $periodMonth = $date->format('Y-m');
        $start = $date->copy()->startOfMonth()->toDateString();
        $end = $date->copy()->endOfMonth()->toDateString();

        // 1. Bank reconciliation done (locked for every active bank account)
        $bankAccounts = AccountingBankAccount::where('tenant_id', $tenantId)
            ->where('status', AccountingBankAccount::STATUS_ACTIVE)
            ->get(['id', 'bank_name', 'account_number']);
        $missingBanks = [];
        foreach ($bankAccounts as $bank) {
            $locked = AccountingBankReconciliation::where('tenant_id', $tenantId)
                ->where('bank_account_id', $bank->id)
                ->where('period_month', $periodMonth)
                ->where('status', AccountingBankReconciliation::STATUS_LOCKED)
                ->exists();
            if (! $locked) {
                $missingBanks[] = $bank->bank_name;
            }
        }
        $bankDone = count($missingBanks) === 0;

        // 2. Vendor invoices entered (no pending/discrepancy invoices in month)
        $pendingInvoices = VendorInvoice::where('tenant_id', $tenantId)
            ->whereDate('invoice_date', '>=', $start)
            ->whereDate('invoice_date', '<=', $end)
            ->whereIn('status', [VendorInvoice::STATUS_PENDING_MATCHING, VendorInvoice::STATUS_DISCREPANCY])
            ->count();
        $vendorDone = $pendingInvoices === 0;

        // 3. Salary processed
        $payrollDone = PayrollProcess::where('tenant_id', $tenantId)
            ->where('month', $periodMonth)
            ->whereIn('status', ['processed', 'locked'])
            ->exists();
        $salaryExpenseExists = AccountingSalaryExpense::where('tenant_id', $tenantId)
            ->whereDate('expense_date', '>=', $start)
            ->whereDate('expense_date', '<=', $end)
            ->exists();
        $salaryDone = $payrollDone || $salaryExpenseExists;

        // 4. Depreciation posted for assets requiring it
        $assets = AccountingFixedAsset::where('tenant_id', $tenantId)
            ->where('status', '!=', AccountingFixedAsset::STATUS_DISPOSED)
            ->whereDate('purchase_date', '<=', $end)
            ->where(function ($q) use ($end) {
                $q->whereNull('depreciation_start_date')->orWhereDate('depreciation_start_date', '<=', $end);
            })
            ->where('is_fully_depreciated', false)
            ->get(['id', 'asset_code', 'name']);
        $missingDepreciation = [];
        foreach ($assets as $asset) {
            $posted = AccountingAssetDepreciation::where('tenant_id', $tenantId)
                ->where('asset_id', $asset->id)
                ->where('period_month', $periodMonth)
                ->exists();
            if (! $posted) {
                $missingDepreciation[] = $asset->asset_code.' - '.$asset->name;
            }
        }
        $depreciationDone = count($missingDepreciation) === 0;

        // 5. Petty cash reconciled
        $funds = AccountingPettyCashFund::where('tenant_id', $tenantId)
            ->where('status', AccountingPettyCashFund::STATUS_ACTIVE)
            ->get(['id', 'name']);
        $missingFunds = [];
        foreach ($funds as $fund) {
            $reconciled = AccountingPettyCashReconciliation::where('tenant_id', $tenantId)
                ->where('fund_id', $fund->id)
                ->whereDate('reconciliation_date', '>=', $start)
                ->whereDate('reconciliation_date', '<=', $end)
                ->exists();
            if (! $reconciled) {
                $missingFunds[] = $fund->name;
            }
        }
        $pettyDone = count($missingFunds) === 0;

        // 6. All fee income recorded (confirmed payments have posted vouchers)
        $payments = FeePayment::where('tenant_id', $tenantId)
            ->where('status', FeePayment::STATUS_CONFIRMED)
            ->where(function ($q) use ($start, $end) {
                $q->where(function ($w) use ($start, $end) {
                    $w->whereDate('paid_at', '>=', $start)->whereDate('paid_at', '<=', $end);
                })->orWhere(function ($w) use ($start, $end) {
                    $w->whereNull('paid_at')->whereDate('created_at', '>=', $start)->whereDate('created_at', '<=', $end);
                });
            })
            ->pluck('id')
            ->all();
        $missingFeeVoucher = 0;
        if (count($payments) > 0) {
            $postedRefs = AccountingVoucher::where('tenant_id', $tenantId)
                ->where('reference_type', 'fee_payment')
                ->whereIn('reference_id', $payments)
                ->where('status', AccountingVoucher::STATUS_POSTED)
                ->pluck('reference_id')
                ->all();
            $postedRefs = array_flip($postedRefs);
            foreach ($payments as $paymentId) {
                if (! isset($postedRefs[$paymentId])) {
                    $missingFeeVoucher++;
                }
            }
        }
        $feeDone = $missingFeeVoucher === 0;

        // 7. Advance / prepaid adjusted
        $snapshot = $this->statements->balancesSnapshot($tenantId, $end);
        $openAdvances = [];
        foreach ($snapshot as $row) {
            if (in_array((string) $row['code'], ['1150', '1160'], true) && abs((float) $row['balance']) > 0.01) {
                $openAdvances[] = $row['code'].' - '.$row['name'].' ('.number_format((float) $row['balance'], 2).')';
            }
        }
        $advanceDone = true;
        if (count($openAdvances) > 0) {
            $advanceAccountIds = Account::where('tenant_id', $tenantId)->whereIn('code', ['1150', '1160'])->pluck('id')->all();
            $adjusted = false;
            if (count($advanceAccountIds) > 0) {
                $adjusted = DB::table('accounting_voucher_entries as e')
                    ->join('accounting_vouchers as v', 'v.id', '=', 'e.voucher_id')
                    ->where('v.tenant_id', $tenantId)
                    ->where('v.status', AccountingVoucher::STATUS_POSTED)
                    ->whereDate('v.voucher_date', '>=', $start)
                    ->whereDate('v.voucher_date', '<=', $end)
                    ->whereIn('e.account_id', $advanceAccountIds)
                    ->exists();
            }
            $advanceDone = $adjusted;
        }

        $items = [
            [
                'key' => 'bank_reconciliation',
                'label' => 'Bank Reconciliation Done',
                'completed' => $bankDone,
                'details' => $bankDone ? null : ['missing_bank_accounts' => $missingBanks],
            ],
            [
                'key' => 'vendor_invoice_entered',
                'label' => 'Vendor Invoice Entered',
                'completed' => $vendorDone,
                'details' => $vendorDone ? null : ['pending_or_discrepancy_invoices' => $pendingInvoices],
            ],
            [
                'key' => 'salary_processed',
                'label' => 'Salary Processed',
                'completed' => $salaryDone,
                'details' => $salaryDone ? null : ['payroll_period' => $periodMonth],
            ],
            [
                'key' => 'depreciation_posted',
                'label' => 'Depreciation Posted',
                'completed' => $depreciationDone,
                'details' => $depreciationDone ? null : ['assets_pending' => $missingDepreciation],
            ],
            [
                'key' => 'petty_cash_reconciled',
                'label' => 'Petty Cash Reconciled',
                'completed' => $pettyDone,
                'details' => $pettyDone ? null : ['funds_pending' => $missingFunds],
            ],
            [
                'key' => 'fee_income_recorded',
                'label' => 'All Fee Income Recorded',
                'completed' => $feeDone,
                'details' => $feeDone ? null : ['confirmed_payments_without_voucher' => $missingFeeVoucher],
            ],
            [
                'key' => 'advance_prepaid_adjusted',
                'label' => 'Advance/Prepaid Adjusted',
                'completed' => $advanceDone,
                'details' => $advanceDone ? null : ['open_advance_prepaid_balances' => $openAdvances],
            ],
        ];

        $completed = count(array_filter($items, fn ($i) => $i['completed']));

        return [
            'period_month' => $periodMonth,
            'year' => $year,
            'month' => $month,
            'period_start' => $start,
            'period_end' => $end,
            'items' => $items,
            'completed_count' => $completed,
            'total_count' => count($items),
            'complete' => $completed === count($items),
            'missing_items' => array_values(array_map(
                fn ($i) => ['key' => $i['key'], 'label' => $i['label'], 'details' => $i['details']],
                array_filter($items, fn ($i) => ! $i['completed'])
            )),
        ];
    }

    public function closeMonth(
        string $tenantId,
        int $year,
        int $month,
        ?string $userId = null,
        bool $override = false,
        ?string $overrideReason = null
    ): AccountingMonthClosing {
        $date = $this->statements->parsePeriod($year, $month);
        $periodMonth = $date->format('Y-m');
        $start = $date->copy()->startOfMonth()->toDateString();
        $end = $date->copy()->endOfMonth()->toDateString();

        $existing = AccountingMonthClosing::where('tenant_id', $tenantId)
            ->where('period_month', $periodMonth)
            ->first();
        if ($existing && $existing->status === AccountingMonthClosing::STATUS_CLOSED) {
            $this->fail('period_month', "Accounting period {$periodMonth} is already closed.");
        }

        $checklist = $this->monthChecklist($tenantId, $year, $month);

        if (! $checklist['complete']) {
            if (! $override) {
                AccountingMonthClosingLog::create([
                    'tenant_id' => $tenantId,
                    'closing_id' => $existing?->id,
                    'action' => 'close_blocked',
                    'reason' => 'Checklist incomplete',
                    'user_id' => $userId,
                    'metadata' => [
                        'period_month' => $periodMonth,
                        'missing_items' => $checklist['missing_items'],
                    ],
                ]);

                $missing = implode(', ', array_column($checklist['missing_items'], 'label'));
                $this->fail('checklist', "Month end checklist incomplete. Pending: {$missing}. Complete all items or use an admin override with a reason.");
            }

            $overrideReason = trim((string) $overrideReason);
            if ($overrideReason === '') {
                $this->fail('override_reason', 'Override reason is mandatory when closing with an incomplete checklist.');
            }
            $actor = $userId ? User::find($userId) : null;
            if (! $this->isCloseAuthority($actor)) {
                $this->fail('override', 'Only an administrator can override an incomplete month end checklist.');
            }
        }

        $actor = $userId ? User::find($userId) : null;

        $reportSnapshot = [
            'income_statement' => $this->statements->monthlyIncomeStatement($tenantId, $year, $month),
            'comparative' => $this->statements->monthlyComparative($tenantId, $year, $month),
            'trial_balance' => $this->statements->trialBalance($tenantId, $year, $month),
            'balance_sheet' => $this->statements->balanceSheet($tenantId, $end),
            'cash_flow' => $this->statements->cashFlowStatement($tenantId, $start, $end),
        ];
        $nextMonthDate = $date->copy()->addMonth();
        $openingSnapshot = [
            'next_period_month' => $nextMonthDate->format('Y-m'),
            'as_of' => $end,
            'accounts' => $this->statements->balancesSnapshot($tenantId, $end),
        ];

        $archivePath = "accounting/month-closings/{$tenantId}/{$periodMonth}.json";
        Storage::disk('local')->put($archivePath, json_encode([
            'tenant_id' => $tenantId,
            'period_month' => $periodMonth,
            'period_start' => $start,
            'period_end' => $end,
            'closed_at' => now()->toIso8601String(),
            'checklist' => $checklist,
            'override_used' => $override && ! $checklist['complete'],
            'override_reason' => $override && ! $checklist['complete'] ? $overrideReason : null,
            'report_snapshot' => $reportSnapshot,
            'next_month_opening_balances' => $openingSnapshot,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $closing = DB::transaction(function () use (
            $tenantId, $periodMonth, $start, $end, $checklist, $override, $overrideReason,
            $userId, $reportSnapshot, $openingSnapshot, $archivePath, $existing
        ) {
            $overrideUsed = $override && ! $checklist['complete'];
            $data = [
                'tenant_id' => $tenantId,
                'period_month' => $periodMonth,
                'period_start' => $start,
                'period_end' => $end,
                'status' => AccountingMonthClosing::STATUS_CLOSED,
                'checklist' => $checklist,
                'checklist_complete' => $checklist['complete'],
                'override_used' => $overrideUsed,
                'override_reason' => $overrideUsed ? $overrideReason : null,
                'override_by' => $overrideUsed ? $userId : null,
                'closed_at' => now(),
                'closed_by' => $userId,
                'archive_path' => $archivePath,
                'report_snapshot' => $reportSnapshot,
                'opening_balance_snapshot' => $openingSnapshot,
                'reopened_at' => null,
                'reopened_by' => null,
                'reopen_reason' => null,
                'created_by' => $existing?->created_by ?? $userId,
            ];

            if ($existing) {
                $existing->update($data);
                $closing = $existing->fresh();
            } else {
                $closing = AccountingMonthClosing::create($data);
            }

            AccountingMonthClosingLog::create([
                'tenant_id' => $tenantId,
                'closing_id' => $closing->id,
                'action' => $overrideUsed ? 'override' : 'closed',
                'reason' => $overrideUsed ? $overrideReason : null,
                'user_id' => $userId,
                'metadata' => [
                    'period_month' => $periodMonth,
                    'checklist_complete' => $checklist['complete'],
                    'completed_count' => $checklist['completed_count'],
                    'total_count' => $checklist['total_count'],
                    'archive_path' => $archivePath,
                ],
            ]);

            return $closing;
        });

        return $closing->fresh(['logs', 'closedBy:id,name_en,name_bn']);
    }

    public function reopenMonth(AccountingMonthClosing $closing, ?User $actor, string $reason): AccountingMonthClosing
    {
        if ($closing->status === AccountingMonthClosing::STATUS_REOPENED) {
            $this->fail('status', 'This accounting period is already reopened.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Reopening reason is mandatory.');
        }

        if (! $this->isReopenAuthority($actor)) {
            $this->fail('authority', 'Only senior admin or principal can reopen a closed period.');
        }

        $laterClosed = AccountingMonthClosing::where('tenant_id', $closing->tenant_id)
            ->where('period_month', '>', $closing->period_month)
            ->where('status', AccountingMonthClosing::STATUS_CLOSED)
            ->orderBy('period_month')
            ->first();
        if ($laterClosed) {
            $this->fail('period_month', "Cannot reopen {$closing->period_month}; a later period ({$laterClosed->period_month}) is closed.");
        }

        $year = (int) substr((string) $closing->period_month, 0, 4);
        $yearClosed = AccountingYearClosing::where('tenant_id', $closing->tenant_id)
            ->where('fiscal_year', $year)
            ->where('status', AccountingYearClosing::STATUS_CLOSED)
            ->exists();
        if ($yearClosed) {
            $this->fail('period_month', "Cannot reopen {$closing->period_month}; fiscal year {$year} is closed.");
        }

        DB::transaction(function () use ($closing, $actor, $reason) {
            $closing->update([
                'status' => AccountingMonthClosing::STATUS_REOPENED,
                'reopened_at' => now(),
                'reopened_by' => $actor?->id,
                'reopen_reason' => $reason,
            ]);

            AccountingMonthClosingLog::create([
                'tenant_id' => $closing->tenant_id,
                'closing_id' => $closing->id,
                'action' => 'reopened',
                'reason' => $reason,
                'user_id' => $actor?->id,
                'metadata' => ['period_month' => $closing->period_month],
            ]);
        });

        return $closing->fresh(['logs', 'reopenedBy:id,name_en,name_bn']);
    }

    // ── Year end closing ───────────────────────────────────────────────

    /**
     * @param  array<int, string>  $confirmedItems
     * @return array<string, mixed>
     */
    public function yearChecklist(string $tenantId, int $year, array $confirmedItems = []): array
    {
        if ($year < 2000 || $year > 2100) {
            $this->fail('year', 'Invalid fiscal year.');
        }
        $confirmedItems = array_values(array_unique(array_map('strval', $confirmedItems)));

        $closedMonths = AccountingMonthClosing::where('tenant_id', $tenantId)
            ->where('period_month', 'like', "{$year}-%")
            ->where('status', AccountingMonthClosing::STATUS_CLOSED)
            ->pluck('period_month')
            ->all();
        $missingMonths = [];
        for ($m = 1; $m <= 12; $m++) {
            $pm = sprintf('%04d-%02d', $year, $m);
            if (! in_array($pm, $closedMonths, true)) {
                $missingMonths[] = $pm;
            }
        }
        $allMonthsClosed = count($missingMonths) === 0;

        $bankAccounts = AccountingBankAccount::where('tenant_id', $tenantId)
            ->where('status', AccountingBankAccount::STATUS_ACTIVE)
            ->get(['id', 'bank_name']);
        $missingBanks = [];
        foreach ($bankAccounts as $bank) {
            $isReconciled = AccountingBankReconciliation::where('tenant_id', $tenantId)
                ->where('bank_account_id', $bank->id)
                ->where('period_month', sprintf('%04d-12', $year))
                ->where('status', AccountingBankReconciliation::STATUS_LOCKED)
                ->exists();
            if (! $isReconciled) {
                $yearRecon = AccountingBankReconciliation::where('tenant_id', $tenantId)
                    ->where('bank_account_id', $bank->id)
                    ->where('period_month', 'like', "{$year}-%")
                    ->where('status', AccountingBankReconciliation::STATUS_LOCKED)
                    ->orderByDesc('period_month')
                    ->first();
                if (! $yearRecon) {
                    $missingBanks[] = $bank->bank_name;
                }
            }
        }
        $bankReconDone = count($missingBanks) === 0;

        $yearEnd = "{$year}-12-31";
        $assets = AccountingFixedAsset::where('tenant_id', $tenantId)
            ->where('status', '!=', AccountingFixedAsset::STATUS_DISPOSED)
            ->whereDate('purchase_date', '<=', $yearEnd)
            ->where(function ($q) use ($yearEnd) {
                $q->whereNull('depreciation_start_date')->orWhereDate('depreciation_start_date', '<=', $yearEnd);
            })
            ->where('is_fully_depreciated', false)
            ->get(['id', 'asset_code', 'name', 'depreciation_start_date']);
        $missingDepreciation = [];
        foreach ($assets as $asset) {
            $startMonth = $asset->depreciation_start_date
                ? Carbon::parse($asset->depreciation_start_date)->format('Y-m')
                : Carbon::parse("{$year}-01-01")->format('Y-m');
            if (strcmp($startMonth, "{$year}-12") > 0) {
                continue;
            }
            $dep = AccountingAssetDepreciation::where('tenant_id', $tenantId)
                ->where('asset_id', $asset->id)
                ->where('period_month', "{$year}-12")
                ->exists();
            if (! $dep) {
                $missingDepreciation[] = $asset->asset_code.' - '.$asset->name;
            }
        }
        $depreciationDone = count($missingDepreciation) === 0;

        $manual = [
            'prepaid_expense_adjusted' => 'Prepaid Expense Adjusted',
            'accrued_income_recorded' => 'Accrued Income Recorded',
            'accrued_expense_recorded' => 'Accrued Expense Recorded',
            'inventory_counted_adjusted' => 'Inventory Counted & Adjusted',
            'pf_gratuity_calculated' => 'PF & Gratuity Liability Calculated',
            'final_accounts_reviewed' => 'Final Accounts Reviewed',
            'management_approved' => 'Management Approved',
        ];

        $items = [
            [
                'key' => 'all_months_closed',
                'label' => 'All Month End Done',
                'source' => 'auto',
                'completed' => $allMonthsClosed,
                'details' => $allMonthsClosed ? null : ['missing_months' => $missingMonths],
            ],
            [
                'key' => 'bank_reconciliation_complete',
                'label' => 'Bank Reconciliation Complete',
                'source' => 'auto',
                'completed' => $bankReconDone,
                'details' => $bankReconDone ? null : ['missing_banks' => $missingBanks],
            ],
            [
                'key' => 'fixed_asset_depreciation_posted',
                'label' => 'Fixed Asset Depreciation Posted',
                'source' => 'auto',
                'completed' => $depreciationDone,
                'details' => $depreciationDone ? null : ['assets_pending' => $missingDepreciation],
            ],
        ];

        foreach ($manual as $key => $label) {
            $items[] = [
                'key' => $key,
                'label' => $label,
                'source' => 'manual',
                'completed' => in_array($key, $confirmedItems, true),
                'details' => in_array($key, $confirmedItems, true) ? null : ['confirmation_required' => true],
            ];
        }

        $completed = count(array_filter($items, fn ($i) => $i['completed']));

        return [
            'fiscal_year' => $year,
            'period_start' => "{$year}-01-01",
            'period_end' => $yearEnd,
            'items' => $items,
            'confirmed_items' => $confirmedItems,
            'completed_count' => $completed,
            'total_count' => count($items),
            'complete' => $completed === count($items),
            'missing_items' => array_values(array_map(
                fn ($i) => ['key' => $i['key'], 'label' => $i['label'], 'source' => $i['source'] ?? 'auto', 'details' => $i['details']],
                array_filter($items, fn ($i) => ! $i['completed'])
            )),
        ];
    }

    /**
     * @param  array<int, string>  $confirmedItems
     */
    public function closeYear(string $tenantId, int $year, array $confirmedItems = [], ?string $userId = null): AccountingYearClosing
    {
        if ($year < 2000 || $year > 2100) {
            $this->fail('year', 'Invalid fiscal year.');
        }

        $existing = AccountingYearClosing::where('tenant_id', $tenantId)->where('fiscal_year', $year)->first();
        if ($existing && $existing->status === AccountingYearClosing::STATUS_CLOSED) {
            $this->fail('fiscal_year', "Fiscal year {$year} is already closed.");
        }

        $checklist = $this->yearChecklist($tenantId, $year, $confirmedItems);
        if (! $checklist['complete']) {
            $missing = implode(', ', array_column($checklist['missing_items'], 'label'));
            throw ValidationException::withMessages([
                'checklist' => "Year end checklist incomplete. Pending: {$missing}.",
                'missing_items' => $checklist['missing_items'],
            ]);
        }

        $this->chart->ensureDefaults($tenantId);
        $incomeSummary = $this->ledger->resolveAccount($tenantId, 'income_summary', 'equity');
        $retainedSurplus = $this->ledger->resolveAccount($tenantId, 'retained_surplus', 'equity');

        $from = "{$year}-01-01";
        $to = "{$year}-12-31";

        $closing = DB::transaction(function () use (
            $tenantId, $year, $from, $to, $checklist, $confirmedItems, $userId,
            $incomeSummary, $retainedSurplus, $existing
        ) {
            $incomeStatement = $this->statements->annualIncomeStatement($tenantId, $year);
            $totalIncome = (float) $incomeStatement['total_income'];
            $totalExpense = (float) $incomeStatement['total_expense'];
            $netSurplus = round($totalIncome - $totalExpense, 2);

            $base = [
                'tenant_id' => $tenantId,
                'fiscal_year' => $year,
                'period_start' => $from,
                'period_end' => $to,
                'checklist' => $checklist,
                'checklist_complete' => true,
                'total_income' => $totalIncome,
                'total_expense' => $totalExpense,
                'net_surplus' => $netSurplus,
                'income_summary_account_id' => $incomeSummary->id,
                'retained_surplus_account_id' => $retainedSurplus->id,
                'created_by' => $existing?->created_by ?? $userId,
            ];

            if ($existing) {
                $existing->update(array_merge($base, ['status' => AccountingYearClosing::STATUS_PROCESSING]));
                $closing = $existing->fresh();
            } else {
                $closing = AccountingYearClosing::create(array_merge($base, ['status' => AccountingYearClosing::STATUS_PROCESSING]));
            }

            $entries = [];
            $plBalances = $this->statements->profitAndLossBalancesForRange($tenantId, $from, $to);

            foreach ($plBalances as $row) {
                $balance = round((float) $row['balance'], 2);
                if (abs($balance) < 0.005) {
                    continue;
                }
                $accountId = $row['account_id'];
                if ($row['account_group'] === 'income') {
                    // Normal income balance: credit - debit positive => debit income to close
                    if ($balance > 0) {
                        $entries[] = ['account_id' => $accountId, 'debit' => $balance, 'credit' => 0, 'description' => 'Close income - '.$row['name_en']];
                        $entries[] = ['account_id' => $incomeSummary->id, 'debit' => 0, 'credit' => $balance, 'description' => 'Income summary - '.$row['name_en']];
                    } else {
                        $abs = abs($balance);
                        $entries[] = ['account_id' => $incomeSummary->id, 'debit' => $abs, 'credit' => 0, 'description' => 'Income summary - '.$row['name_en']];
                        $entries[] = ['account_id' => $accountId, 'debit' => 0, 'credit' => $abs, 'description' => 'Close income - '.$row['name_en']];
                    }
                } else {
                    // Normal expense balance: debit - credit positive => credit expense to close
                    if ($balance > 0) {
                        $entries[] = ['account_id' => $incomeSummary->id, 'debit' => $balance, 'credit' => 0, 'description' => 'Income summary - '.$row['name_en']];
                        $entries[] = ['account_id' => $accountId, 'debit' => 0, 'credit' => $balance, 'description' => 'Close expense - '.$row['name_en']];
                    } else {
                        $abs = abs($balance);
                        $entries[] = ['account_id' => $accountId, 'debit' => $abs, 'credit' => 0, 'description' => 'Close expense - '.$row['name_en']];
                        $entries[] = ['account_id' => $incomeSummary->id, 'debit' => 0, 'credit' => $abs, 'description' => 'Income summary - '.$row['name_en']];
                    }
                }
            }

            if ($netSurplus > 0.004) {
                $entries[] = ['account_id' => $incomeSummary->id, 'debit' => $netSurplus, 'credit' => 0, 'description' => 'Transfer net surplus to retained surplus'];
                $entries[] = ['account_id' => $retainedSurplus->id, 'debit' => 0, 'credit' => $netSurplus, 'description' => "Net surplus FY {$year}"];
            } elseif ($netSurplus < -0.004) {
                $abs = abs($netSurplus);
                $entries[] = ['account_id' => $retainedSurplus->id, 'debit' => $abs, 'credit' => 0, 'description' => "Net deficit FY {$year}"];
                $entries[] = ['account_id' => $incomeSummary->id, 'debit' => 0, 'credit' => $abs, 'description' => 'Transfer net deficit to retained surplus'];
            }

            // Merge duplicate account lines (same account+description) is not required; ledger accepts repeated accounts.
            // Remove zero lines just in case.
            $entries = array_values(array_filter($entries, fn ($e) => ((float) $e['debit'] > 0) || ((float) $e['credit'] > 0)));

            $voucher = null;
            if (count($entries) >= 2) {
                $voucher = $this->ledger->postVoucher([
                    'tenant_id' => $tenantId,
                    'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                    'voucher_date' => $to,
                    'narration' => "Year-end closing entries - FY {$year}",
                    'module' => 'accounting_year_end',
                    'reference_type' => 'accounting_year_end',
                    'reference_id' => $closing->id,
                    'reference_action' => 'year_end_close',
                    'entries' => $entries,
                    'created_by' => $userId,
                    'prepared_by' => $userId,
                    'approved_by' => $userId,
                    'bypass_period_lock' => true,
                ]);
            }

            $openingSnapshot = [
                'next_fiscal_year' => $year + 1,
                'as_of' => $to,
                'accounts' => $this->statements->balancesSnapshot($tenantId, $to),
            ];

            $trialBalance = $this->statements->trialBalance($tenantId, $year, 12);
            $balanceSheet = $this->statements->balanceSheet($tenantId, $to);
            $cashFlow = $this->statements->annualCashFlow($tenantId, $year);

            $reportSnapshot = [
                'income_statement' => $incomeStatement,
                'balance_sheet' => $balanceSheet,
                'cash_flow' => $cashFlow,
                'trial_balance' => $trialBalance,
                'closing_entries' => $entries,
                'generated_at' => now()->toIso8601String(),
            ];

            $archivePath = "accounting/year-closings/{$tenantId}/{$year}.json";
            $auditPackagePath = "accounting/year-closings/{$tenantId}/{$year}-audit-package.zip";

            Storage::disk('local')->put($archivePath, json_encode([
                'tenant_id' => $tenantId,
                'fiscal_year' => $year,
                'period_start' => $from,
                'period_end' => $to,
                'closed_at' => now()->toIso8601String(),
                'checklist' => $checklist,
                'confirmed_items' => $confirmedItems,
                'total_income' => $totalIncome,
                'total_expense' => $totalExpense,
                'net_surplus' => $netSurplus,
                'closing_voucher_id' => $voucher?->id,
                'report_snapshot' => $reportSnapshot,
                'opening_balance_snapshot' => $openingSnapshot,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            $closing->update([
                'status' => AccountingYearClosing::STATUS_CLOSED,
                'closing_voucher_id' => $voucher?->id,
                'closed_at' => now(),
                'closed_by' => $userId,
                'archive_path' => $archivePath,
                'audit_package_path' => $auditPackagePath,
                'report_snapshot' => $reportSnapshot,
                'closing_entries' => $entries,
                'opening_balance_snapshot' => $openingSnapshot,
            ]);

            $this->writeAuditPackage($tenantId, $year, $closing, $reportSnapshot, $openingSnapshot, $auditPackagePath);

            return $closing->fresh();
        });

        return $closing->fresh(['closingVoucher', 'incomeSummaryAccount:id,code,name_en', 'retainedSurplusAccount:id,code,name_en', 'closedBy:id,name_en,name_bn']);
    }

    /**
     * @param  array<string, mixed>  $reportSnapshot
     * @param  array<string, mixed>  $openingSnapshot
     */
    private function writeAuditPackage(
        string $tenantId,
        int $year,
        AccountingYearClosing $closing,
        array $reportSnapshot,
        array $openingSnapshot,
        string $auditPackagePath
    ): bool {
        if (! class_exists(ZipArchive::class)) {
            return false;
        }
        try {
            $dir = dirname($auditPackagePath);
            Storage::disk('local')->makeDirectory($dir);
            $abs = Storage::disk('local')->path($auditPackagePath);
            $zip = new ZipArchive();
            if ($zip->open($abs, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                return false;
            }

            $vouchers = AccountingVoucher::where('tenant_id', $tenantId)
                ->whereDate('voucher_date', '>=', "{$year}-01-01")
                ->whereDate('voucher_date', '<=', "{$year}-12-31")
                ->orderBy('voucher_date')
                ->orderBy('voucher_number')
                ->get(['id', 'voucher_number', 'voucher_type', 'voucher_date', 'narration', 'module', 'reference_type', 'reference_id', 'status', 'total_debit', 'total_credit']);

            $auditTrail = [
                'tenant_id' => $tenantId,
                'fiscal_year' => $year,
                'generated_at' => now()->toIso8601String(),
                'voucher_count' => $vouchers->count(),
                'vouchers' => $vouchers->map(fn ($v) => [
                    'id' => $v->id,
                    'voucher_number' => $v->voucher_number,
                    'voucher_type' => $v->voucher_type,
                    'voucher_date' => $v->voucher_date?->toDateString(),
                    'narration' => $v->narration,
                    'module' => $v->module,
                    'reference_type' => $v->reference_type,
                    'reference_id' => $v->reference_id,
                    'status' => $v->status,
                    'total_debit' => round((float) $v->total_debit, 2),
                    'total_credit' => round((float) $v->total_credit, 2),
                ])->all(),
            ];

            $zip->addFromString('README.txt', "Year End Audit Package\nTenant: {$tenantId}\nFiscal Year: {$year}\nGenerated: ".now()->toDateTimeString()."\n");
            $zip->addFromString('checklist.json', json_encode($closing->checklist, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $zip->addFromString('financial-statements.json', json_encode($reportSnapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $zip->addFromString('trial-balance.json', json_encode($reportSnapshot['trial_balance'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $zip->addFromString('closing-entries.json', json_encode($closing->closing_entries ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $zip->addFromString('opening-balances.json', json_encode($openingSnapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $zip->addFromString('audit-trail.json', json_encode($auditTrail, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $zip->close();

            return true;
        } catch (\Throwable $e) {
            Log::warning('Failed to build year-end audit package', [
                'tenant_id' => $tenantId,
                'year' => $year,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function ensureAuditPackage(AccountingYearClosing $closing): ?string
    {
        $path = $closing->audit_package_path ?: "accounting/year-closings/{$closing->tenant_id}/{$closing->fiscal_year}-audit-package.zip";
        if (! Storage::disk('local')->exists($path)) {
            $ok = $this->writeAuditPackage(
                $closing->tenant_id,
                (int) $closing->fiscal_year,
                $closing,
                is_array($closing->report_snapshot) ? $closing->report_snapshot : [],
                is_array($closing->opening_balance_snapshot) ? $closing->opening_balance_snapshot : [],
                $path
            );
            if (! $ok) {
                return null;
            }
            if (! $closing->audit_package_path) {
                $closing->update(['audit_package_path' => $path]);
            }
        }

        return $path;
    }
}
