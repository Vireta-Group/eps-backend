<?php

namespace App\Services\Accounting;

use App\Models\AccountingAlert;
use App\Models\AccountingBankReconciliation;
use App\Models\AccountingDailyCashbook;
use App\Models\AccountingExpense;
use App\Models\AccountingVoucher;
use App\Models\Department;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Module 12 (Accounting & Finance) - Phase 4:
 * Reporting & Analytics (financial dashboard, daily/weekly/monthly reports,
 * management reports and KPI dashboard).
 */
class AccountingReportService
{
    public function __construct(
        protected AccountingStatementService $statements,
        protected AccountingCashbookService $cashbook,
        protected AccountingBankService $bank,
        protected AccountingVendorService $vendors,
        protected AccountingBudgetService $budget,
        protected AccountingChartService $chart
    ) {
    }

    /**
     * Natural balances keyed by account code as of a date.
     *
     * @return array<string, float>
     */
    private function balanceMap(string $tenantId, string $asOf): array
    {
        $map = [];
        foreach ($this->statements->balancesSnapshot($tenantId, $asOf) as $row) {
            $map[(string) $row['code']] = round((float) $row['balance'], 2);
        }

        return $map;
    }

    private function sumCodes(array $map, callable $predicate): float
    {
        $total = 0.0;
        foreach ($map as $code => $amount) {
            if ($predicate((string) $code)) {
                $total += $amount;
            }
        }

        return round($total, 2);
    }

    private function percent(?float $value, ?float $base): ?float
    {
        if ($base === null || abs($base) < 0.001) {
            return null;
        }

        return round(((float) $value / abs($base)) * 100, 2);
    }

    private function liquidSummary(string $tenantId, ?string $asOf = null): array
    {
        $asOf = $asOf ? Carbon::parse($asOf)->toDateString() : now()->toDateString();
        $map = $this->balanceMap($tenantId, $asOf);

        $cashInHand = $this->sumCodes($map, fn ($c) => in_array((int) $c, [1111, 1112, 1113], true));
        $bankAccounts = $this->sumCodes($map, fn ($c) => (int) $c >= 1121 && (int) $c <= 1129);
        $mobileBanking = $this->sumCodes($map, fn ($c) => (int) $c >= 1131 && (int) $c <= 1139);
        $receivable = $this->sumCodes($map, fn ($c) => (int) $c >= 1140 && (int) $c <= 1149);

        return [
            'as_of' => $asOf,
            'cash_in_hand' => $cashInHand,
            'bank_accounts' => $bankAccounts,
            'mobile_banking' => $mobileBanking,
            'cash_balance' => round($cashInHand + $bankAccounts + $mobileBanking, 2),
            'outstanding_receivable' => $receivable,
        ];
    }

    private function alertSummary(string $tenantId): array
    {
        $unreadQuery = AccountingAlert::where('tenant_id', $tenantId)->where('is_read', false);

        $bySeverity = [];
        foreach ((clone $unreadQuery)->selectRaw('severity, COUNT(*) as cnt')->groupBy('severity')->get() as $row) {
            $bySeverity[(string) $row->severity] = (int) $row->cnt;
        }
        foreach (AccountingAlert::SEVERITIES as $sev) {
            $bySeverity[$sev] = $bySeverity[$sev] ?? 0;
        }

        $byType = [];
        foreach ((clone $unreadQuery)->selectRaw('alert_type, COUNT(*) as cnt')->groupBy('alert_type')->orderByDesc('cnt')->get() as $row) {
            $byType[(string) $row->alert_type] = (int) $row->cnt;
        }

        $recent = (clone $unreadQuery)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['id', 'alert_type', 'severity', 'message', 'context', 'created_at']);

        return [
            'unread_total' => (clone $unreadQuery)->count(),
            'by_severity' => $bySeverity,
            'by_type' => $byType,
            'recent' => $recent,
        ];
    }

    // �� Financial Dashboard ����������������������������������������������

    public function dashboard(string $tenantId, ?int $year = null, ?int $month = null): array
    {
        $this->chart->ensureDefaults($tenantId);
        $year = $year ?: (int) now()->year;
        $month = $month ?: (int) now()->month;
        $date = Carbon::create($year, $month, 1);
        $monthEnd = $date->copy()->endOfMonth()->toDateString();

        $current = $this->statements->monthlyIncomeStatement($tenantId, $year, $month);
        $prevDate = $date->copy()->subMonth();
        $previous = $this->statements->monthlyIncomeStatement($tenantId, $prevDate->year, $prevDate->month);

        $liquid = $this->liquidSummary($tenantId, now()->toDateString());
        $payable = $this->vendors->agingReport($tenantId);
        $budgetVsActual = $this->budget->budgetVsActual($tenantId, ['fiscal_year' => $year]);

        $revenue = (float) $current['total_income'];
        $expense = (float) $current['total_expense'];
        $net = (float) $current['net_surplus'];
        $prevRevenue = (float) $previous['total_income'];
        $prevExpense = (float) $previous['total_expense'];

        $trends = [];
        for ($i = 5; $i >= 0; $i--) {
            $d = $date->copy()->subMonths($i);
            $is = $this->statements->monthlyIncomeStatement($tenantId, $d->year, $d->month);
            $trends[] = [
                'month' => $d->format('Y-m'),
                'label' => $d->format('M Y'),
                'revenue' => (float) $is['total_income'],
                'expense' => (float) $is['total_expense'],
                'net_surplus' => (float) $is['net_surplus'],
            ];
        }

        $pendingExpenseApprovals = AccountingExpense::where('tenant_id', $tenantId)
            ->where('status', AccountingExpense::STATUS_PENDING_APPROVAL)
            ->count();

        $alertSummary = $this->alertSummary($tenantId);

        return [
            'title' => 'Financial Dashboard',
            'period' => [
                'year' => $year,
                'month' => $month,
                'month_name' => $date->format('F'),
                'label' => $date->format('F Y'),
                'start' => $date->copy()->startOfMonth()->toDateString(),
                'end' => $monthEnd,
            ],
            'generated_at' => now()->toDateTimeString(),
            'metrics' => [
                'monthly_revenue' => round($revenue, 2),
                'monthly_expense' => round($expense, 2),
                'net_surplus' => round($net, 2),
                'is_surplus' => $net >= 0,
                'surplus_margin_percent' => $revenue > 0 ? round(($net / $revenue) * 100, 2) : null,
                'cash_balance' => $liquid['cash_balance'],
                'cash_in_hand' => $liquid['cash_in_hand'],
                'bank_balance' => $liquid['bank_accounts'],
                'mobile_banking_balance' => $liquid['mobile_banking'],
                'outstanding_receivable' => $liquid['outstanding_receivable'],
                'outstanding_payable' => (float) ($payable['totals']['total_outstanding'] ?? 0),
                'critical_payable_vendors' => (int) ($payable['totals']['critical_vendor_count'] ?? 0),
                'budget_utilization_percent' => (float) ($budgetVsActual['summary']['budget_utilization_percent'] ?? 0),
                'budget_expense_total' => (float) ($budgetVsActual['summary']['expense_budget'] ?? 0),
                'budget_expense_actual' => (float) ($budgetVsActual['summary']['expense_actual'] ?? 0),
                'revenue_change_amount' => round($revenue - $prevRevenue, 2),
                'revenue_change_percent' => $this->percent(round($revenue - $prevRevenue, 2), $prevRevenue),
                'expense_change_amount' => round($expense - $prevExpense, 2),
                'expense_change_percent' => $this->percent(round($expense - $prevExpense, 2), $prevExpense),
                'pending_expense_approvals' => $pendingExpenseApprovals,
                'cash_as_of' => $liquid['as_of'],
            ],
            'trend_charts' => [
                'labels' => array_column($trends, 'label'),
                'months' => array_column($trends, 'month'),
                'revenue' => array_column($trends, 'revenue'),
                'expense' => array_column($trends, 'expense'),
                'net_surplus' => array_column($trends, 'net_surplus'),
                'rows' => $trends,
            ],
            'alert_summary' => $alertSummary,
            'budget_summary' => [
                'fiscal_year' => $year,
                'expense_budget' => (float) ($budgetVsActual['summary']['expense_budget'] ?? 0),
                'expense_actual' => (float) ($budgetVsActual['summary']['expense_actual'] ?? 0),
                'income_budget' => (float) ($budgetVsActual['summary']['income_budget'] ?? 0),
                'income_actual' => (float) ($budgetVsActual['summary']['income_actual'] ?? 0),
                'utilization_percent' => (float) ($budgetVsActual['summary']['budget_utilization_percent'] ?? 0),
                'color_counts' => $budgetVsActual['summary']['color_counts'] ?? [],
            ],
        ];
    }

    // �� Daily Cashbook Report ��������������������������������������������

    public function dailyCashbook(string $tenantId, ?string $date = null): array
    {
        $this->chart->ensureDefaults($tenantId);
        $dayDate = $date ? Carbon::parse($date)->toDateString() : now()->toDateString();
        $day = AccountingDailyCashbook::where('tenant_id', $tenantId)
            ->whereDate('cashbook_date', $dayDate)
            ->first();

        if ($day) {
            $report = $this->cashbook->dayReport($day);
            $report['source'] = 'cashbook_day';
            $report['day_exists'] = true;

            return $report;
        }

        $opening = $this->cashbook->openingBalance($tenantId, $dayDate);
        $vouchers = AccountingVoucher::where('tenant_id', $tenantId)
            ->where('status', AccountingVoucher::STATUS_POSTED)
            ->whereDate('voucher_date', $dayDate)
            ->with(['entries.account:id,code,name_en,account_group,account_type', 'creator:id,name_en,name_bn'])
            ->orderBy('created_at')
            ->get();

        $transactions = [];
        $totalReceipts = 0.0;
        $totalPayments = 0.0;
        $voucherIds = [];
        foreach ($vouchers as $voucher) {
            foreach ($voucher->entries as $entry) {
                $account = $entry->account;
                if (! $account || $account->account_group !== 'asset') {
                    continue;
                }
                $code = (string) $account->code;
                if (! (str_starts_with($code, '111') || str_starts_with($code, '112') || str_starts_with($code, '113'))) {
                    continue;
                }
                $debit = round((float) $entry->debit, 2);
                $credit = round((float) $entry->credit, 2);
                $net = round($debit - $credit, 2);
                $totalReceipts = round($totalReceipts + $debit, 2);
                $totalPayments = round($totalPayments + $credit, 2);
                $voucherIds[$voucher->id] = true;
                $transactions[] = [
                    'voucher_id' => $voucher->id,
                    'voucher_number' => $voucher->voucher_number,
                    'voucher_type' => $voucher->voucher_type,
                    'module' => $voucher->module,
                    'narration' => $voucher->narration,
                    'account_id' => $account->id,
                    'account_code' => $account->code,
                    'account_name' => $account->name_en,
                    'debit' => $debit,
                    'credit' => $credit,
                    'net' => $net,
                    'created_by' => $voucher->creator?->name_en,
                ];
            }
        }

        return [
            'title' => 'Daily Cashbook Report',
            'source' => 'ledger_fallback',
            'day_exists' => false,
            'generated_at' => now()->toDateTimeString(),
            'cashbook_date' => $dayDate,
            'opening' => $opening,
            'closing' => [
                'cash_in_hand' => $this->cashbook->cashBalanceAsOf($tenantId, $dayDate),
                'bank_balance' => $this->cashbook->bankBalanceAsOf($tenantId, $dayDate),
                'total_liquid' => $this->cashbook->totalLiquidBalanceAsOf($tenantId, $dayDate),
            ],
            'summary' => [
                'voucher_count' => count($voucherIds),
                'transaction_count' => count($transactions),
                'total_receipts' => $totalReceipts,
                'total_payments' => $totalPayments,
                'net_flow' => round($totalReceipts - $totalPayments, 2),
            ],
            'transactions' => $transactions,
        ];
    }

    // �� Weekly Summary ������������������������������������������������

    private function dailyPnl(string $tenantId, string $from, string $to): array
    {
        $rows = DB::table('accounting_voucher_entries as e')
            ->join('accounting_vouchers as v', 'v.id', '=', 'e.voucher_id')
            ->join('accounts as a', 'a.id', '=', 'e.account_id')
            ->where('v.tenant_id', $tenantId)
            ->where('v.status', AccountingVoucher::STATUS_POSTED)
            ->whereDate('v.voucher_date', '>=', $from)
            ->whereDate('v.voucher_date', '<=', $to)
            ->where(function ($q) {
                $q->whereNull('v.reference_type')->orWhere('v.reference_type', '!=', 'accounting_year_end');
            })
            ->whereIn('a.account_group', ['income', 'expense'])
            ->groupByRaw('DATE(v.voucher_date), a.account_group')
            ->selectRaw('DATE(v.voucher_date) as pdate, a.account_group as account_group, COALESCE(SUM(e.debit),0) as debit, COALESCE(SUM(e.credit),0) as credit')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $date = (string) $row->pdate;
            if (! isset($map[$date])) {
                $map[$date] = ['income' => 0.0, 'expense' => 0.0];
            }
            $amount = $row->account_group === 'income'
                ? (float) $row->credit - (float) $row->debit
                : (float) $row->debit - (float) $row->credit;
            $map[$date][$row->account_group] = round($map[$date][$row->account_group] + $amount, 2);
        }

        return $map;
    }

    public function weeklySummary(string $tenantId, ?string $endDate = null): array
    {
        $this->chart->ensureDefaults($tenantId);
        $end = ($endDate ? Carbon::parse($endDate) : now())->startOfDay();
        $start = $end->copy()->startOfWeek(Carbon::MONDAY);
        $end = $start->copy()->endOfWeek(Carbon::SUNDAY);
        $from = $start->toDateString();
        $to = $end->toDateString();

        $statement = $this->statements->periodIncomeStatement($tenantId, $from, $to, [
            'label' => 'Week '.$start->format('d M Y').' - '.$end->format('d M Y'),
        ]);

        $prevStart = $start->copy()->subWeek();
        $prevEnd = $prevStart->copy()->endOfWeek(Carbon::SUNDAY);
        $prevStatement = $this->statements->periodIncomeStatement(
            $tenantId,
            $prevStart->toDateString(),
            $prevEnd->toDateString(),
            ['label' => 'Previous Week']
        );

        $dailyPnl = $this->dailyPnl($tenantId, $from, $to);
        $daily = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $key = $d->toDateString();
            $income = (float) ($dailyPnl[$key]['income'] ?? 0);
            $expense = (float) ($dailyPnl[$key]['expense'] ?? 0);
            $daily[] = [
                'date' => $key,
                'day' => $d->format('D'),
                'income' => round($income, 2),
                'expense' => round($expense, 2),
                'net_surplus' => round($income - $expense, 2),
            ];
        }

        $expenseSummary = $this->statements->expenseSummary($tenantId, null, null, $from, $to);
        $voucherCount = AccountingVoucher::where('tenant_id', $tenantId)
            ->where('status', AccountingVoucher::STATUS_POSTED)
            ->whereDate('voucher_date', '>=', $from)
            ->whereDate('voucher_date', '<=', $to)
            ->count();

        return [
            'title' => 'Weekly Financial Summary',
            'week' => [
                'start' => $from,
                'end' => $to,
                'label' => $start->format('d M Y').' - '.$end->format('d M Y'),
            ],
            'generated_at' => now()->toDateTimeString(),
            'income_statement' => $statement,
            'comparison' => [
                'previous_week' => ['start' => $prevStart->toDateString(), 'end' => $prevEnd->toDateString()],
                'income_change' => round((float) $statement['total_income'] - (float) $prevStatement['total_income'], 2),
                'expense_change' => round((float) $statement['total_expense'] - (float) $prevStatement['total_expense'], 2),
                'net_change' => round((float) $statement['net_surplus'] - (float) $prevStatement['net_surplus'], 2),
            ],
            'daily_breakdown' => $daily,
            'expense_categories' => $expenseSummary['by_category'],
            'top_expenses' => array_slice($expenseSummary['by_account'], 0, 10),
            'voucher_count' => $voucherCount,
            'cash_position' => $this->liquidSummary($tenantId, $to),
        ];
    }

    // �� Monthly P&L and Balance Sheet ��������������������������������

    public function monthlyProfitLoss(string $tenantId, int $year, int $month): array
    {
        $statement = $this->statements->monthlyIncomeStatement($tenantId, $year, $month);
        $expenseSummary = $this->statements->expenseSummary($tenantId, $year, $month);
        $comparative = $this->statements->monthlyComparative($tenantId, $year, $month);

        return [
            'title' => 'Monthly Profit & Loss',
            'income_statement' => $statement,
            'expense_summary' => [
                'by_category' => $expenseSummary['by_category'],
                'top_10_expense_categories' => $expenseSummary['top_10_expense_categories'],
            ],
            'comparative' => $comparative,
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    public function monthlyBalanceSheet(string $tenantId, int $year, int $month): array
    {
        $date = Carbon::create($year, $month, 1);
        $asOf = $date->copy()->endOfMonth()->toDateString();
        $prevAsOf = $date->copy()->startOfMonth()->subDay()->toDateString();

        $sheet = $this->statements->balanceSheet($tenantId, $asOf);
        $previous = $this->statements->balanceSheet($tenantId, $prevAsOf);

        return [
            'title' => 'Monthly Balance Sheet',
            'period' => [
                'year' => $year,
                'month' => $month,
                'month_name' => $date->format('F'),
                'label' => $date->format('F Y'),
                'as_of' => $asOf,
            ],
            'balance_sheet' => $sheet,
            'comparison' => [
                'previous_as_of' => $prevAsOf,
                'total_assets_change' => round((float) $sheet['assets']['total_assets'] - (float) $previous['assets']['total_assets'], 2),
                'total_liabilities_change' => round((float) $sheet['liabilities']['total_liabilities'] - (float) $previous['liabilities']['total_liabilities'], 2),
                'total_equity_change' => round((float) $sheet['equity']['total_equity'] - (float) $previous['equity']['total_equity'], 2),
            ],
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    // �� Cash Flow / Budget / TB / Aging ������������������������������

    public function cashFlowReport(string $tenantId, ?string $from = null, ?string $to = null, ?int $year = null, ?int $month = null): array
    {
        if ($from && $to) {
            $start = Carbon::parse($from)->toDateString();
            $end = Carbon::parse($to)->toDateString();
        } elseif ($year && $month) {
            $d = Carbon::create($year, $month, 1);
            $start = $d->copy()->startOfMonth()->toDateString();
            $end = $d->copy()->endOfMonth()->toDateString();
        } else {
            $y = $year ?: (int) now()->year;
            $start = "{$y}-01-01";
            $end = "{$y}-12-31";
        }

        $report = $this->statements->cashFlowStatement($tenantId, $start, $end);
        $report['generated_at'] = now()->toDateTimeString();

        return $report;
    }

    public function budgetVsActualReport(string $tenantId, array $filters = []): array
    {
        $report = $this->budget->budgetVsActual($tenantId, $filters);
        $report['generated_at'] = now()->toDateTimeString();

        return $report;
    }

    public function trialBalanceReport(string $tenantId, int $year, int $month, bool $comparative = false): array
    {
        $report = $this->statements->trialBalance($tenantId, $year, $month);
        if ($comparative) {
            $report['comparative'] = $this->statements->trialBalanceComparative($tenantId, $year, $month);
        }
        $report['generated_at'] = now()->toDateTimeString();

        return $report;
    }

    public function vendorAgingReport(string $tenantId, ?string $vendorId = null, ?string $asOf = null): array
    {
        $asOfDate = $asOf ? Carbon::parse($asOf) : now();
        $report = $this->vendors->agingReport($tenantId, $vendorId, $asOfDate);
        $report['generated_at'] = now()->toDateTimeString();

        return $report;
    }

    // �� Bank Reconciliation Statements �������������������������������

    public function bankReconciliations(string $tenantId, array $filters = [])
    {
        $query = AccountingBankReconciliation::where('tenant_id', $tenantId)
            ->with([
                'bankAccount:id,bank_name,account_number,account_kind,status',
                'locker:id,name_en,name_bn',
                'creator:id,name_en,name_bn',
            ]);

        if (! empty($filters['bank_account_id'])) {
            $query->where('bank_account_id', $filters['bank_account_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['period_month'])) {
            $query->where('period_month', $filters['period_month']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('period_end', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('period_end', '<=', $filters['date_to']);
        }

        $paginator = $query->orderByDesc('period_month')->orderByDesc('created_at')->paginate($filters['per_page'] ?? 25);
        foreach ($paginator->items() as $recon) {
            $recon->setAttribute(
                'difference',
                round((float) $recon->adjusted_bank_balance - (float) $recon->adjusted_book_balance, 2)
            );
            $recon->setAttribute(
                'is_balanced',
                abs((float) $recon->adjusted_bank_balance - (float) $recon->adjusted_book_balance) <= 0.01
            );
        }

        return [
            'summary' => [
                'total' => $paginator->total(),
                'locked' => AccountingBankReconciliation::where('tenant_id', $tenantId)->where('status', AccountingBankReconciliation::STATUS_LOCKED)->count(),
                'draft' => AccountingBankReconciliation::where('tenant_id', $tenantId)->where('status', AccountingBankReconciliation::STATUS_DRAFT)->count(),
            ],
            'reconciliations' => $paginator,
        ];
    }

    public function bankReconciliationStatement(AccountingBankReconciliation $recon): array
    {
        $report = $this->bank->reconciliationReport($recon);
        $report['generated_at'] = now()->toDateTimeString();

        return $report;
    }

    // �� Management Reports ������������������������������������������

    public function executiveSummary(string $tenantId, ?int $year = null, ?int $month = null): array
    {
        $this->chart->ensureDefaults($tenantId);
        $year = $year ?: (int) now()->year;
        $month = $month ?: (int) now()->month;
        $date = Carbon::create($year, $month, 1);
        $monthEnd = $date->copy()->endOfMonth()->toDateString();
        $ytdStart = "{$year}-01-01";

        $tenant = Tenant::find($tenantId, ['id', 'name_en', 'name_bn', 'logo_url', 'eiin_number', 'currency']);
        $monthly = $this->statements->monthlyIncomeStatement($tenantId, $year, $month);
        $ytd = $this->periodYtd($tenantId, $ytdStart, $monthEnd);
        $balanceSheet = $this->statements->balanceSheet($tenantId, $monthEnd);
        $dashboard = $this->dashboard($tenantId, $year, $month);
        $expenseSummary = $this->statements->expenseSummary($tenantId, $year, $month);
        $annualBudget = $this->budget->summary($tenantId, $year);

        $highlights = [];
        $net = (float) $monthly['net_surplus'];
        $highlights[] = $net >= 0
            ? "Monthly surplus of {$net} recorded for {$date->format('F Y')}."
            : 'Monthly deficit of '.abs($net)." recorded for {$date->format('F Y')}.";
        if ((float) $ytd['net_surplus'] >= 0) {
            $highlights[] = 'Year-to-date surplus stands at '.(float) $ytd['net_surplus'].'.';
        } else {
            $highlights[] = 'Year-to-date deficit stands at '.abs((float) $ytd['net_surplus']).'.';
        }
        $metrics = $dashboard['metrics'];
        $highlights[] = 'Cash and bank balance: '.$metrics['cash_balance'].'; outstanding receivable: '.$metrics['outstanding_receivable'].'; outstanding payable: '.$metrics['outstanding_payable'].'.';
        $highlights[] = 'Budget utilization for '.$year.': '.$metrics['budget_utilization_percent'].'%.';
        if (($dashboard['alert_summary']['unread_total'] ?? 0) > 0) {
            $highlights[] = $dashboard['alert_summary']['unread_total'].' unread accounting alert(s) require attention.';
        }

        return [
            'title' => 'Executive Summary',
            'generated_at' => now()->toDateTimeString(),
            'school' => [
                'id' => $tenant?->id,
                'name' => $tenant?->name_en ?? $tenant?->name_bn,
                'name_bn' => $tenant?->name_bn,
                'logo_url' => $tenant?->logo_url,
                'eiin_number' => $tenant?->eiin_number,
                'currency' => $tenant?->currency ?? 'BDT',
            ],
            'period' => [
                'year' => $year,
                'month' => $month,
                'month_name' => $date->format('F'),
                'label' => $date->format('F Y'),
                'start' => $date->copy()->startOfMonth()->toDateString(),
                'end' => $monthEnd,
            ],
            'monthly_income_statement' => [
                'total_income' => $monthly['total_income'],
                'total_expense' => $monthly['total_expense'],
                'net_surplus' => $monthly['net_surplus'],
                'income' => $monthly['income'],
                'expenses' => $monthly['expenses'],
            ],
            'year_to_date' => [
                'from' => $ytdStart,
                'to' => $monthEnd,
                'total_income' => $ytd['total_income'],
                'total_expense' => $ytd['total_expense'],
                'net_surplus' => $ytd['net_surplus'],
            ],
            'key_metrics' => $metrics,
            'balance_sheet_summary' => [
                'as_of' => $monthEnd,
                'total_assets' => $balanceSheet['assets']['total_assets'],
                'total_liabilities' => $balanceSheet['liabilities']['total_liabilities'],
                'total_equity' => $balanceSheet['equity']['total_equity'],
                'balanced' => $balanceSheet['balanced'],
            ],
            'top_expense_categories' => array_slice($expenseSummary['by_category'], 0, 5),
            'budget_summary' => [
                'fiscal_year' => $year,
                'budget_count' => $annualBudget['budget_count'],
                'total_expected_income' => $annualBudget['total_expected_income'],
                'total_planned_expense' => $annualBudget['total_planned_expense'],
                'utilization_percent' => $annualBudget['budget_vs_actual_summary']['budget_utilization_percent'],
                'color_counts' => $annualBudget['budget_vs_actual_summary']['color_counts'],
            ],
            'alert_summary' => $dashboard['alert_summary'],
            'highlights' => $highlights,
        ];
    }

    private function periodYtd(string $tenantId, string $from, string $to): array
    {
        return $this->statements->periodIncomeStatement($tenantId, $from, $to, [
            'label' => 'Year to Date',
        ]);
    }

    public function departmentWiseCost(string $tenantId, array $filters = []): array
    {
        $year = (int) ($filters['year'] ?? now()->year);
        if (! empty($filters['from']) && ! empty($filters['to'])) {
            $from = Carbon::parse($filters['from'])->toDateString();
            $to = Carbon::parse($filters['to'])->toDateString();
        } elseif (! empty($filters['month'])) {
            $d = Carbon::create($year, (int) $filters['month'], 1);
            $from = $d->copy()->startOfMonth()->toDateString();
            $to = $d->copy()->endOfMonth()->toDateString();
        } else {
            $from = "{$year}-01-01";
            $to = "{$year}-12-31";
        }

        $expenses = AccountingExpense::where('tenant_id', $tenantId)
            ->whereDate('expense_date', '>=', $from)
            ->whereDate('expense_date', '<=', $to)
            ->whereNotIn('status', [AccountingExpense::STATUS_CANCELLED, AccountingExpense::STATUS_REJECTED])
            ->get(['id', 'cost_center', 'expense_type', 'status', 'amount']);

        $departments = Department::where('tenant_id', $tenantId)->get(['id', 'name_en', 'name_bn', 'code']);
        $byId = [];
        $byName = [];
        foreach ($departments as $dept) {
            $byId[$dept->id] = $dept->name_en ?? $dept->name_bn;
            if ($dept->name_en) {
                $byName[strtolower(trim($dept->name_en))] = $dept->name_en;
            }
            if ($dept->name_bn) {
                $byName[strtolower(trim($dept->name_bn))] = $dept->name_en ?? $dept->name_bn;
            }
            if ($dept->code) {
                $byName[strtolower(trim($dept->code))] = $dept->name_en ?? $dept->name_bn;
            }
        }

        $groups = [];
        $grandTotal = 0.0;
        foreach ($expenses as $expense) {
            $raw = $expense->cost_center !== null && trim((string) $expense->cost_center) !== ''
                ? trim((string) $expense->cost_center)
                : 'unassigned';
            $key = $raw;
            $label = $raw === 'unassigned' ? 'Unassigned' : $raw;
            if ($raw !== 'unassigned') {
                if (isset($byId[$raw])) {
                    $label = $byId[$raw];
                } elseif (isset($byName[strtolower($raw)])) {
                    $label = $byName[strtolower($raw)];
                }
            }

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'cost_center' => $key,
                    'department_name' => $label,
                    'total' => 0.0,
                    'expense_count' => 0,
                    'by_type' => [],
                ];
            }
            $amount = round((float) $expense->amount, 2);
            $groups[$key]['total'] = round($groups[$key]['total'] + $amount, 2);
            $groups[$key]['expense_count']++;
            $type = (string) $expense->expense_type;
            $groups[$key]['by_type'][$type] = round(($groups[$key]['by_type'][$type] ?? 0) + $amount, 2);
            $grandTotal = round($grandTotal + $amount, 2);
        }

        $rows = array_values($groups);
        foreach ($rows as &$row) {
            $row['total'] = round($row['total'], 2);
            $row['percentage'] = $grandTotal > 0 ? round(($row['total'] / $grandTotal) * 100, 2) : 0.0;
        }
        unset($row);
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total']);

        $byTypeTotals = [];
        foreach ($rows as $row) {
            foreach ($row['by_type'] as $type => $amount) {
                $byTypeTotals[$type] = round(($byTypeTotals[$type] ?? 0) + $amount, 2);
            }
        }
        arsort($byTypeTotals);

        return [
            'title' => 'Department-wise Cost Report',
            'period' => ['from' => $from, 'to' => $to],
            'generated_at' => now()->toDateTimeString(),
            'total_cost' => $grandTotal,
            'expense_count' => $expenses->count(),
            'rows' => $rows,
            'by_expense_type' => array_map(
                fn ($type, $amount) => ['expense_type' => $type, 'amount' => round((float) $amount, 2)],
                array_keys($byTypeTotals),
                array_values($byTypeTotals)
            ),
            'unassigned_cost' => round((float) ($groups['unassigned']['total'] ?? 0), 2),
        ];
    }

    public function yearOverYearComparison(string $tenantId, int $year): array
    {
        $previousYear = $year - 1;
        $current = $this->statements->annualIncomeStatement($tenantId, $year);
        $previous = $this->statements->annualIncomeStatement($tenantId, $previousYear);

        $metrics = [
            'total_income' => ['label' => 'Total Income', 'kind' => 'income', 'get' => fn ($s) => (float) $s['total_income']],
            'fee_income' => ['label' => 'Fee Income', 'kind' => 'income', 'get' => fn ($s) => (float) $s['income']['fee_income']['total']],
            'transport_income' => ['label' => 'Transport Income', 'kind' => 'income', 'get' => fn ($s) => (float) $s['income']['transport_income']],
            'hostel_income' => ['label' => 'Hostel Income', 'kind' => 'income', 'get' => fn ($s) => (float) $s['income']['hostel_income']],
            'canteen_income' => ['label' => 'Canteen Income', 'kind' => 'income', 'get' => fn ($s) => (float) $s['income']['canteen_income']],
            'other_income' => ['label' => 'Other Income', 'kind' => 'income', 'get' => fn ($s) => (float) $s['income']['other_income']],
            'total_expense' => ['label' => 'Total Expense', 'kind' => 'expense', 'get' => fn ($s) => (float) $s['total_expense']],
            'staff_salary' => ['label' => 'Staff Salary', 'kind' => 'expense', 'get' => fn ($s) => (float) $s['expenses']['staff_salary']],
            'utility_bills' => ['label' => 'Utility Bills', 'kind' => 'expense', 'get' => fn ($s) => (float) $s['expenses']['utility_bills']],
            'maintenance' => ['label' => 'Maintenance', 'kind' => 'expense', 'get' => fn ($s) => (float) $s['expenses']['maintenance']],
            'academic_expense' => ['label' => 'Academic Expense', 'kind' => 'expense', 'get' => fn ($s) => (float) $s['expenses']['academic_expense']],
            'administrative' => ['label' => 'Administrative', 'kind' => 'expense', 'get' => fn ($s) => (float) $s['expenses']['administrative']],
            'depreciation' => ['label' => 'Depreciation', 'kind' => 'expense', 'get' => fn ($s) => (float) $s['expenses']['depreciation']],
            'other_expense' => ['label' => 'Other Expense', 'kind' => 'expense', 'get' => fn ($s) => (float) $s['expenses']['other_expense']],
            'net_surplus' => ['label' => 'Net Surplus / (Deficit)', 'kind' => 'net', 'get' => fn ($s) => (float) $s['net_surplus']],
        ];

        $rows = [];
        foreach ($metrics as $key => $metric) {
            $cur = round($metric['get']($current), 2);
            $prev = round($metric['get']($previous), 2);
            $variance = round($cur - $prev, 2);
            $percent = $prev != 0.0 ? round(($variance / abs($prev)) * 100, 2) : ($cur != 0.0 ? null : 0.0);
            $trend = 'flat';
            if (abs($variance) >= 0.01) {
                if ($metric['kind'] === 'expense') {
                    $trend = $variance > 0 ? 'unfavorable' : 'favorable';
                } else {
                    $trend = $variance > 0 ? 'favorable' : 'unfavorable';
                }
            }
            $rows[] = [
                'key' => $key,
                'label' => $metric['label'],
                'kind' => $metric['kind'],
                'current_year' => $cur,
                'previous_year' => $prev,
                'variance_amount' => $variance,
                'variance_percent' => $percent,
                'trend' => $trend,
            ];
        }

        $curMonthly = [];
        foreach ($current['monthly_breakdown'] ?? [] as $m) {
            $curMonthly[(int) $m['month']] = $m;
        }
        $prevMonthly = [];
        foreach ($previous['monthly_breakdown'] ?? [] as $m) {
            $prevMonthly[(int) $m['month']] = $m;
        }
        $monthlyRows = [];
        for ($m = 1; $m <= 12; $m++) {
            $curM = $curMonthly[$m] ?? ['total_income' => 0, 'total_expense' => 0, 'net_surplus' => 0];
            $prevM = $prevMonthly[$m] ?? ['total_income' => 0, 'total_expense' => 0, 'net_surplus' => 0];
            $monthlyRows[] = [
                'month' => $m,
                'month_name' => Carbon::create($year, $m, 1)->format('M'),
                'current_income' => round((float) $curM['total_income'], 2),
                'previous_income' => round((float) $prevM['total_income'], 2),
                'income_variance' => round((float) $curM['total_income'] - (float) $prevM['total_income'], 2),
                'current_expense' => round((float) $curM['total_expense'], 2),
                'previous_expense' => round((float) $prevM['total_expense'], 2),
                'expense_variance' => round((float) $curM['total_expense'] - (float) $prevM['total_expense'], 2),
                'current_net_surplus' => round((float) $curM['net_surplus'], 2),
                'previous_net_surplus' => round((float) $prevM['net_surplus'], 2),
                'net_variance' => round((float) $curM['net_surplus'] - (float) $prevM['net_surplus'], 2),
            ];
        }

        return [
            'title' => 'Year-over-Year Comparison',
            'years' => ['current' => $year, 'previous' => $previousYear],
            'generated_at' => now()->toDateTimeString(),
            'rows' => $rows,
            'monthly_rows' => $monthlyRows,
            'summary' => [
                'income_growth_amount' => round((float) $current['total_income'] - (float) $previous['total_income'], 2),
                'income_growth_percent' => $this->percent((float) $current['total_income'] - (float) $previous['total_income'], (float) $previous['total_income']),
                'expense_growth_amount' => round((float) $current['total_expense'] - (float) $previous['total_expense'], 2),
                'expense_growth_percent' => $this->percent((float) $current['total_expense'] - (float) $previous['total_expense'], (float) $previous['total_expense']),
                'net_surplus_change' => round((float) $current['net_surplus'] - (float) $previous['net_surplus'], 2),
            ],
        ];
    }

    public function kpiDashboard(string $tenantId, ?int $year = null, ?int $month = null): array
    {
        $this->chart->ensureDefaults($tenantId);
        $year = $year ?: (int) now()->year;
        $month = $month ?: (int) now()->month;
        $date = Carbon::create($year, $month, 1);
        $asOf = $date->copy()->endOfMonth()->toDateString();

        $current = $this->statements->monthlyIncomeStatement($tenantId, $year, $month);
        $prevDate = $date->copy()->subMonth();
        $previous = $this->statements->monthlyIncomeStatement($tenantId, $prevDate->year, $prevDate->month);

        $revenue = (float) $current['total_income'];
        $expense = (float) $current['total_expense'];
        $net = (float) $current['net_surplus'];
        $prevRevenue = (float) $previous['total_income'];

        $liquid = $this->liquidSummary($tenantId, $asOf);
        $balanceSheet = $this->statements->balanceSheet($tenantId, $asOf);
        $budgetVsActual = $this->budget->budgetVsActual($tenantId, ['fiscal_year' => $year]);
        $vendorAging = $this->vendors->agingReport($tenantId);

        $avgMonthlyExpense = 0.0;
        $monthsCounted = 0;
        for ($i = 1; $i <= 3; $i++) {
            $d = $date->copy()->subMonths($i);
            $m = $this->statements->monthlyIncomeStatement($tenantId, $d->year, $d->month);
            $avgMonthlyExpense += (float) $m['total_expense'];
            $monthsCounted++;
        }
        $avgMonthlyExpense = $monthsCounted > 0 ? round($avgMonthlyExpense / $monthsCounted, 2) : 0.0;

        $currentAssets = (float) $balanceSheet['assets']['current_assets']['total'];
        $currentLiabilities = (float) $balanceSheet['liabilities']['current_liabilities']['total'];

        $surplusMargin = $revenue > 0 ? round(($net / $revenue) * 100, 2) : null;
        $expenseRatio = $revenue > 0 ? round(($expense / $revenue) * 100, 2) : null;
        $revenueGrowth = $this->percent(round($revenue - $prevRevenue, 2), $prevRevenue);
        $budgetUtilization = (float) ($budgetVsActual['summary']['budget_utilization_percent'] ?? 0);
        $cashRunway = $avgMonthlyExpense > 0 ? round($liquid['cash_balance'] / $avgMonthlyExpense, 2) : null;
        $currentRatio = $currentLiabilities > 0 ? round($currentAssets / $currentLiabilities, 2) : null;

        $kpis = [
            [
                'key' => 'surplus_margin',
                'label' => 'Surplus Margin',
                'value' => $surplusMargin,
                'unit' => '%',
                'status' => $surplusMargin === null ? 'neutral' : ($surplusMargin >= 20 ? 'excellent' : ($surplusMargin >= 10 ? 'good' : ($surplusMargin >= 0 ? 'warning' : 'critical'))),
                'color' => $surplusMargin === null ? 'gray' : ($surplusMargin >= 20 ? 'green' : ($surplusMargin >= 10 ? 'light_green' : ($surplusMargin >= 0 ? 'yellow' : 'red'))),
                'benchmark' => '>= 20% excellent, >= 10% good, >= 0% warning',
            ],
            [
                'key' => 'expense_ratio',
                'label' => 'Expense Ratio',
                'value' => $expenseRatio,
                'unit' => '%',
                'status' => $expenseRatio === null ? 'neutral' : ($expenseRatio <= 70 ? 'excellent' : ($expenseRatio <= 85 ? 'good' : ($expenseRatio <= 100 ? 'warning' : 'critical'))),
                'color' => $expenseRatio === null ? 'gray' : ($expenseRatio <= 70 ? 'green' : ($expenseRatio <= 85 ? 'light_green' : ($expenseRatio <= 100 ? 'yellow' : 'red'))),
                'benchmark' => '<= 70% excellent, <= 85% good, <= 100% warning',
            ],
            [
                'key' => 'revenue_growth_mom',
                'label' => 'Revenue Growth (MoM)',
                'value' => $revenueGrowth,
                'unit' => '%',
                'status' => $revenueGrowth === null ? 'neutral' : ($revenueGrowth > 0 ? 'good' : ($revenueGrowth == 0 ? 'neutral' : 'warning')),
                'color' => $revenueGrowth === null ? 'gray' : ($revenueGrowth > 0 ? 'green' : ($revenueGrowth == 0 ? 'yellow' : 'red')),
                'benchmark' => 'Positive month-over-month growth',
            ],
            [
                'key' => 'budget_utilization',
                'label' => 'Budget Utilization',
                'value' => $budgetUtilization,
                'unit' => '%',
                'status' => $budgetUtilization <= 70 ? 'good' : ($budgetUtilization <= 90 ? 'moderate' : ($budgetUtilization <= 100 ? 'warning' : 'critical')),
                'color' => $budgetUtilization <= 70 ? 'green' : ($budgetUtilization <= 90 ? 'yellow' : ($budgetUtilization <= 100 ? 'orange' : 'red')),
                'benchmark' => '<= 70% green, <= 90% yellow, <= 100% orange, > 100% red',
            ],
            [
                'key' => 'cash_runway_months',
                'label' => 'Cash Runway (Months)',
                'value' => $cashRunway,
                'unit' => 'months',
                'status' => $cashRunway === null ? 'neutral' : ($cashRunway >= 6 ? 'excellent' : ($cashRunway >= 3 ? 'good' : ($cashRunway >= 1 ? 'warning' : 'critical'))),
                'color' => $cashRunway === null ? 'gray' : ($cashRunway >= 6 ? 'green' : ($cashRunway >= 3 ? 'light_green' : ($cashRunway >= 1 ? 'yellow' : 'red'))),
                'benchmark' => '>= 6 months excellent, >= 3 good, >= 1 warning',
            ],
            [
                'key' => 'current_ratio',
                'label' => 'Current Ratio',
                'value' => $currentRatio,
                'unit' => 'x',
                'status' => $currentRatio === null ? 'neutral' : ($currentRatio >= 2 ? 'excellent' : ($currentRatio >= 1.5 ? 'good' : ($currentRatio >= 1 ? 'warning' : 'critical'))),
                'color' => $currentRatio === null ? 'gray' : ($currentRatio >= 2 ? 'green' : ($currentRatio >= 1.5 ? 'light_green' : ($currentRatio >= 1 ? 'yellow' : 'red'))),
                'benchmark' => '>= 2.0 excellent, >= 1.5 good, >= 1.0 warning',
            ],
        ];

        return [
            'title' => 'KPI Dashboard',
            'period' => [
                'year' => $year,
                'month' => $month,
                'month_name' => $date->format('F'),
                'label' => $date->format('F Y'),
                'as_of' => $asOf,
            ],
            'generated_at' => now()->toDateTimeString(),
            'kpis' => $kpis,
            'values' => [
                'revenue' => round($revenue, 2),
                'expense' => round($expense, 2),
                'net_surplus' => round($net, 2),
                'previous_revenue' => round($prevRevenue, 2),
                'cash_balance' => $liquid['cash_balance'],
                'outstanding_receivable' => $liquid['outstanding_receivable'],
                'outstanding_payable' => (float) ($vendorAging['totals']['total_outstanding'] ?? 0),
                'current_assets' => $currentAssets,
                'current_liabilities' => $currentLiabilities,
                'working_capital' => round($currentAssets - $currentLiabilities, 2),
                'average_monthly_expense' => $avgMonthlyExpense,
                'budget_utilization_percent' => $budgetUtilization,
                'budget_expense_actual' => (float) ($budgetVsActual['summary']['expense_actual'] ?? 0),
                'budget_expense_budget' => (float) ($budgetVsActual['summary']['expense_budget'] ?? 0),
                'net_fixed_assets' => (float) $balanceSheet['assets']['fixed_assets']['net_fixed_assets'],
                'total_assets' => (float) $balanceSheet['assets']['total_assets'],
                'total_liabilities' => (float) $balanceSheet['liabilities']['total_liabilities'],
                'total_equity' => (float) $balanceSheet['equity']['total_equity'],
            ],
            'budget_color_counts' => $budgetVsActual['summary']['color_counts'] ?? [],
            'alert_summary' => $this->alertSummary($tenantId),
        ];
    }
}
