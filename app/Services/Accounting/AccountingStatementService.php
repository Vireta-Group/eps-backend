<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingExpense;
use App\Models\AccountingVoucher;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountingStatementService
{
    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingCashbookService $cashbook
    ) {
    }

    // ── Ledger aggregation helpers ─────────────────────────────────────

    /**
     * @return Collection<int, object{account_id:string,code:string,name_en:string,account_group:string,account_type:string,debit:float,credit:float}>
     */
    private function movementRows(string $tenantId, ?string $from, ?string $to, bool $excludeYearEnd = false): Collection
    {
        $query = DB::table('accounting_voucher_entries as e')
            ->join('accounting_vouchers as v', 'v.id', '=', 'e.voucher_id')
            ->join('accounts as a', 'a.id', '=', 'e.account_id')
            ->where('v.tenant_id', $tenantId)
            ->where('v.status', AccountingVoucher::STATUS_POSTED)
            ->when($from, fn ($q) => $q->whereDate('v.voucher_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('v.voucher_date', '<=', $to))
            ->when($excludeYearEnd, function ($q) {
                $q->where(function ($w) {
                    $w->whereNull('v.reference_type')
                        ->orWhere('v.reference_type', '!=', 'accounting_year_end');
                });
            });

        return $query->groupBy('a.id', 'a.code', 'a.name_en', 'a.account_group', 'a.account_type')
            ->selectRaw('a.id as account_id, a.code as code, a.name_en as name_en, a.account_group as account_group, a.account_type as account_type')
            ->selectRaw('COALESCE(SUM(e.debit), 0) as debit, COALESCE(SUM(e.credit), 0) as credit')
            ->orderBy('a.code')
            ->get()
            ->map(function ($row) {
                $row->debit = round((float) $row->debit, 2);
                $row->credit = round((float) $row->credit, 2);

                return $row;
            });
    }

    /**
     * Per-account movement keyed by account id for a period.
     *
     * @return array<string, array{account_id:string,code:string,name_en:string,account_group:string,account_type:string,debit:float,credit:float}>
     */
    private function movementMap(string $tenantId, ?string $from, ?string $to, bool $excludeYearEnd = false): array
    {
        $map = [];
        foreach ($this->movementRows($tenantId, $from, $to, $excludeYearEnd) as $row) {
            $map[(string) $row->account_id] = (array) $row;
        }

        return $map;
    }

    /**
     * Natural balances (positive in account's normal direction) as of a date.
     *
     * @return array<string, array{account_id:string,code:string,name_en:string,account_group:string,account_type:string,balance:float}>
     */
    private function naturalBalancesAsOf(string $tenantId, ?string $asOf, bool $excludeYearEnd = false): array
    {
        $accounts = Account::where('tenant_id', $tenantId)->orderBy('code')->get();
        $movements = $this->movementMap($tenantId, null, $asOf, $excludeYearEnd);

        $out = [];
        foreach ($accounts as $account) {
            $m = $movements[$account->id] ?? null;
            $debit = $m['debit'] ?? 0.0;
            $credit = $m['credit'] ?? 0.0;
            $opening = (float) ($account->opening_balance ?? 0);
            $signed = $account->account_type === Account::TYPE_DEBIT_NORMAL
                ? $opening + $debit - $credit
                : $opening - $debit + $credit;

            $out[$account->id] = [
                'account_id' => $account->id,
                'code' => (string) $account->code,
                'name_en' => (string) $account->name_en,
                'account_group' => (string) $account->account_group,
                'account_type' => (string) $account->account_type,
                'balance' => round($signed, 2),
            ];
        }

        return $out;
    }

    private function incomeCategoryForCode(string $code): string
    {
        $c = (int) $code;
        if ($c === 4001 || ($c >= 4011 && $c <= 4019)) {
            return 'fee_income';
        }
        if ($c === 4002 || ($c >= 4020 && $c <= 4029)) {
            return 'transport_income';
        }
        if ($c === 4003 || ($c >= 4030 && $c <= 4039)) {
            return 'canteen_income';
        }
        if ($c === 4004 || ($c >= 4040 && $c <= 4049)) {
            return 'hostel_income';
        }

        return 'other_income';
    }

    private function expenseCategoryForCode(string $code): string
    {
        $c = (int) $code;
        if (in_array($c, [5001, 5011, 5012, 5013, 5014, 5017, 5018], true)) {
            return 'staff_salary';
        }
        if ($c === 5002 || ($c >= 5021 && $c <= 5029)) {
            return 'utility_bills';
        }
        if ($c === 5004 || ($c >= 5041 && $c <= 5049)) {
            return 'maintenance';
        }
        if ($c === 5005) {
            return 'academic_expense';
        }
        if ($c === 5010) {
            return 'depreciation';
        }
        if (in_array($c, [5003, 5006, 5007, 5015, 5016, 5019], true)) {
            return 'administrative';
        }

        return 'other_expense';
    }

    private function feeBreakdownKey(string $code): string
    {
        return match ((int) $code) {
            4011 => 'tuition_fee',
            4012 => 'exam_fee',
            4013 => 'admission_fee',
            default => 'other_fee',
        };
    }

    // ── Income Statement ───────────────────────────────────────────────

    public function periodIncomeStatement(string $tenantId, string $from, string $to, array $label = []): array
    {
        $this->chart->ensureDefaults($tenantId);
        $rows = $this->movementRows($tenantId, $from, $to, true);

        $income = [
            'fee_income' => [
                'total' => 0.0,
                'breakdown' => [
                    'tuition_fee' => 0.0,
                    'exam_fee' => 0.0,
                    'admission_fee' => 0.0,
                    'other_fee' => 0.0,
                ],
            ],
            'transport_income' => 0.0,
            'hostel_income' => 0.0,
            'canteen_income' => 0.0,
            'other_income' => 0.0,
            'total' => 0.0,
        ];
        $expenses = [
            'staff_salary' => 0.0,
            'utility_bills' => 0.0,
            'maintenance' => 0.0,
            'academic_expense' => 0.0,
            'administrative' => 0.0,
            'depreciation' => 0.0,
            'other_expense' => 0.0,
            'total' => 0.0,
        ];
        $incomeDetails = [];
        $expenseDetails = [];

        foreach ($rows as $row) {
            $net = round((float) $row->debit - (float) $row->credit, 2);
            if ($row->account_group === 'income') {
                // Income is credit-normal: credit - debit
                $amount = round((float) $row->credit - (float) $row->debit, 2);
                $key = $this->incomeCategoryForCode((string) $row->code);
                if ($key === 'fee_income') {
                    $bKey = $this->feeBreakdownKey((string) $row->code);
                    $income['fee_income']['breakdown'][$bKey] = round($income['fee_income']['breakdown'][$bKey] + $amount, 2);
                    $income['fee_income']['total'] = round($income['fee_income']['total'] + $amount, 2);
                } else {
                    $income[$key] = round($income[$key] + $amount, 2);
                }
                $income['total'] = round($income['total'] + $amount, 2);
                $incomeDetails[] = [
                    'account_id' => (string) $row->account_id,
                    'code' => (string) $row->code,
                    'name' => (string) $row->name_en,
                    'category' => $key,
                    'amount' => $amount,
                ];
            } elseif ($row->account_group === 'expense') {
                // Expense is debit-normal: debit - credit
                $amount = round((float) $row->debit - (float) $row->credit, 2);
                $key = $this->expenseCategoryForCode((string) $row->code);
                $expenses[$key] = round($expenses[$key] + $amount, 2);
                $expenses['total'] = round($expenses['total'] + $amount, 2);
                $expenseDetails[] = [
                    'account_id' => (string) $row->account_id,
                    'code' => (string) $row->code,
                    'name' => (string) $row->name_en,
                    'category' => $key,
                    'amount' => $amount,
                ];
            }
        }

        $netSurplus = round($income['total'] - $expenses['total'], 2);

        return array_merge([
            'title' => 'Income Statement',
            'period' => array_merge(['from' => $from, 'to' => $to], $label),
            'income' => $income,
            'expenses' => $expenses,
            'total_income' => $income['total'],
            'total_expense' => $expenses['total'],
            'net_surplus' => $netSurplus,
            'net_deficit' => $netSurplus < 0 ? abs($netSurplus) : 0.0,
            'is_surplus' => $netSurplus >= 0,
            'income_details' => $incomeDetails,
            'expense_details' => $expenseDetails,
        ], $label ? [] : []);
    }

    public function monthlyIncomeStatement(string $tenantId, int $year, int $month): array
    {
        $date = Carbon::create($year, $month, 1);
        $from = $date->copy()->startOfMonth()->toDateString();
        $to = $date->copy()->endOfMonth()->toDateString();

        return $this->periodIncomeStatement($tenantId, $from, $to, [
            'year' => $year,
            'month' => $month,
            'month_name' => $date->format('F'),
            'label' => $date->format('F Y'),
        ]);
    }

    public function annualIncomeStatement(string $tenantId, int $year): array
    {
        $from = "{$year}-01-01";
        $to = "{$year}-12-31";
        $statement = $this->periodIncomeStatement($tenantId, $from, $to, [
            'year' => $year,
            'fiscal_year' => $year,
            'label' => "{$year}",
        ]);

        $monthly = [];
        for ($m = 1; $m <= 12; $m++) {
            $ms = $this->monthlyIncomeStatement($tenantId, $year, $m);
            $monthly[] = [
                'month' => $m,
                'month_name' => $ms['period']['month_name'],
                'total_income' => $ms['total_income'],
                'total_expense' => $ms['total_expense'],
                'net_surplus' => $ms['net_surplus'],
            ];
        }
        $statement['monthly_breakdown'] = $monthly;

        return $statement;
    }

    /**
     * Flatten statement metrics used in comparative reports.
     *
     * @return array<string, array{amount:float, kind:string}>
     */
    private function statementMetrics(array $statement): array
    {
        return [
            'total_income' => ['amount' => (float) $statement['total_income'], 'kind' => 'income'],
            'fee_income' => ['amount' => (float) $statement['income']['fee_income']['total'], 'kind' => 'income'],
            'transport_income' => ['amount' => (float) $statement['income']['transport_income'], 'kind' => 'income'],
            'hostel_income' => ['amount' => (float) $statement['income']['hostel_income'], 'kind' => 'income'],
            'canteen_income' => ['amount' => (float) $statement['income']['canteen_income'], 'kind' => 'income'],
            'other_income' => ['amount' => (float) $statement['income']['other_income'], 'kind' => 'income'],
            'total_expense' => ['amount' => (float) $statement['total_expense'], 'kind' => 'expense'],
            'staff_salary' => ['amount' => (float) $statement['expenses']['staff_salary'], 'kind' => 'expense'],
            'utility_bills' => ['amount' => (float) $statement['expenses']['utility_bills'], 'kind' => 'expense'],
            'maintenance' => ['amount' => (float) $statement['expenses']['maintenance'], 'kind' => 'expense'],
            'academic_expense' => ['amount' => (float) $statement['expenses']['academic_expense'], 'kind' => 'expense'],
            'administrative' => ['amount' => (float) $statement['expenses']['administrative'], 'kind' => 'expense'],
            'depreciation' => ['amount' => (float) $statement['expenses']['depreciation'], 'kind' => 'expense'],
            'other_expense' => ['amount' => (float) $statement['expenses']['other_expense'], 'kind' => 'expense'],
            'net_surplus' => ['amount' => (float) $statement['net_surplus'], 'kind' => 'net'],
        ];
    }

    private function compareStatements(array $current, array $baseline): array
    {
        $cur = $this->statementMetrics($current);
        $base = $this->statementMetrics($baseline);
        $out = [];

        foreach ($cur as $key => $metric) {
            $currentAmount = round($metric['amount'], 2);
            $baseAmount = round((float) ($base[$key]['amount'] ?? 0), 2);
            $variance = round($currentAmount - $baseAmount, 2);
            if (abs($baseAmount) > 0.001) {
                $percent = round(($variance / abs($baseAmount)) * 100, 2);
            } elseif (abs($currentAmount) > 0.001) {
                $percent = null;
            } else {
                $percent = 0.0;
            }

            $kind = $metric['kind'];
            if (abs($variance) < 0.001) {
                $trend = 'stable';
                $arrow = '→';
            } elseif ($kind === 'expense') {
                $trend = $variance > 0 ? 'declining' : 'improving';
                $arrow = $variance > 0 ? '↓' : '↑';
            } else {
                $trend = $variance > 0 ? 'improving' : 'declining';
                $arrow = $variance > 0 ? '↑' : '↓';
            }

            $out[$key] = [
                'current' => $currentAmount,
                'baseline' => $baseAmount,
                'variance_amount' => $variance,
                'variance_percent' => $percent,
                'trend' => $trend,
                'arrow' => $arrow,
            ];
        }

        return $out;
    }

    public function monthlyComparative(string $tenantId, int $year, int $month): array
    {
        $currentDate = Carbon::create($year, $month, 1);
        $prevDate = $currentDate->copy()->subMonth();
        $lastYearDate = $currentDate->copy()->subYear();

        $current = $this->monthlyIncomeStatement($tenantId, $year, $month);
        $previous = $this->monthlyIncomeStatement($tenantId, $prevDate->year, $prevDate->month);
        $lastYear = $this->monthlyIncomeStatement($tenantId, $lastYearDate->year, $lastYearDate->month);

        return [
            'title' => 'Comparative Income Statement',
            'period' => [
                'year' => $year,
                'month' => $month,
                'label' => $currentDate->format('F Y'),
                'previous_month' => $prevDate->format('F Y'),
                'same_month_last_year' => $lastYearDate->format('F Y'),
            ],
            'current' => $current,
            'comparisons' => [
                'vs_previous_month' => [
                    'label' => 'Current Month vs Previous Month',
                    'baseline_period' => $prevDate->format('F Y'),
                    'baseline' => $previous,
                    'variance' => $this->compareStatements($current, $previous),
                ],
                'vs_same_month_last_year' => [
                    'label' => 'Current Month vs Same Month Last Year',
                    'baseline_period' => $lastYearDate->format('F Y'),
                    'baseline' => $lastYear,
                    'variance' => $this->compareStatements($current, $lastYear),
                ],
            ],
        ];
    }

    // ── Expense Summary ────────────────────────────────────────────────

    public function expenseSummary(string $tenantId, ?int $year = null, ?int $month = null, ?string $from = null, ?string $to = null): array
    {
        $year = $year ?: (int) now()->year;
        if ($from && $to) {
            $rangeStart = Carbon::parse($from)->toDateString();
            $rangeEnd = Carbon::parse($to)->toDateString();
        } elseif ($month) {
            $d = Carbon::create($year, $month, 1);
            $rangeStart = $d->copy()->startOfMonth()->toDateString();
            $rangeEnd = $d->copy()->endOfMonth()->toDateString();
        } else {
            $rangeStart = "{$year}-01-01";
            $rangeEnd = "{$year}-12-31";
        }

        $rows = $this->movementRows($tenantId, $rangeStart, $rangeEnd, true);

        $byCategory = [];
        $byAccount = [];
        $total = 0.0;

        foreach ($rows as $row) {
            if ($row->account_group !== 'expense') {
                continue;
            }
            $amount = round((float) $row->debit - (float) $row->credit, 2);
            if (abs($amount) < 0.005) {
                continue;
            }
            $total += $amount;
            $cat = $this->expenseCategoryForCode((string) $row->code);
            $byCategory[$cat] = round(($byCategory[$cat] ?? 0) + $amount, 2);
            $byAccount[] = [
                'account_id' => (string) $row->account_id,
                'code' => (string) $row->code,
                'name' => (string) $row->name_en,
                'category' => $cat,
                'amount' => $amount,
            ];
        }

        $total = round($total, 2);
        usort($byAccount, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        $top10 = array_slice($byAccount, 0, 10);
        $categoryRows = [];
        foreach ($byCategory as $cat => $amount) {
            $categoryRows[] = [
                'category' => $cat,
                'label' => ucwords(str_replace('_', ' ', $cat)),
                'amount' => round($amount, 2),
                'percentage' => $total > 0 ? round(($amount / $total) * 100, 2) : 0.0,
            ];
        }
        usort($categoryRows, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        foreach ($byAccount as $i => $acc) {
            $byAccount[$i]['percentage'] = $total > 0 ? round(($acc['amount'] / $total) * 100, 2) : 0.0;
        }

        $expenses = AccountingExpense::where('tenant_id', $tenantId)
            ->whereDate('expense_date', '>=', $rangeStart)
            ->whereDate('expense_date', '<=', $rangeEnd)
            ->whereNotIn('status', [AccountingExpense::STATUS_CANCELLED, AccountingExpense::STATUS_REJECTED])
            ->get(['id', 'cost_center', 'expense_type', 'amount']);

        $byDepartment = [];
        $byCostCenter = [];
        foreach ($expenses as $expense) {
            $key = $expense->cost_center ?: 'unassigned';
            $amt = (float) $expense->amount;
            $byDepartment[$key] = round(($byDepartment[$key] ?? 0) + $amt, 2);
            $byCostCenter[$key] = round(($byCostCenter[$key] ?? 0) + $amt, 2);
        }
        $formatGroup = function (array $groups): array {
            $rows = [];
            foreach ($groups as $key => $amount) {
                $rows[] = ['key' => $key, 'label' => $key === 'unassigned' ? 'Unassigned' : (string) $key, 'amount' => round($amount, 2)];
            }
            usort($rows, fn ($a, $b) => $b['amount'] <=> $a['amount']);

            return $rows;
        };

        $budgetVsActual = [];
        try {
            $budgetVsActual = app(AccountingBudgetService::class)->budgetVsActual($tenantId, [
                'fiscal_year' => (int) Carbon::parse($rangeStart)->year,
                'month' => $from && $to ? null : $month,
            ]);
        } catch (\Throwable $e) {
            $budgetVsActual = [];
        }

        return [
            'title' => 'Expense Summary',
            'period' => ['from' => $rangeStart, 'to' => $rangeEnd, 'year' => $year, 'month' => $month],
            'total_expense' => $total,
            'by_category' => $categoryRows,
            'by_account' => $byAccount,
            'by_department' => $formatGroup($byDepartment),
            'by_cost_center' => $formatGroup($byCostCenter),
            'top_10_expense_categories' => $top10,
            'budget_vs_actual' => $budgetVsActual,
        ];
    }

    // ── Trial Balance ──────────────────────────────────────────────────

    public function trialBalance(string $tenantId, int $year, int $month): array
    {
        $startDate = Carbon::create($year, $month, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();
        $start = $startDate->toDateString();
        $end = $endDate->toDateString();
        $before = $startDate->copy()->subDay()->toDateString();

        $accounts = Account::where('tenant_id', $tenantId)->orderBy('code')->get();
        $prior = $this->movementMap($tenantId, null, $before);
        $period = $this->movementMap($tenantId, $start, $end);

        $rows = [];
        $totals = [
            'opening_debit' => 0.0,
            'opening_credit' => 0.0,
            'period_debit' => 0.0,
            'period_credit' => 0.0,
            'closing_debit' => 0.0,
            'closing_credit' => 0.0,
        ];

        foreach ($accounts as $account) {
            $priorRow = $prior[$account->id] ?? null;
            $periodRow = $period[$account->id] ?? null;
            $priorDebit = $priorRow['debit'] ?? 0.0;
            $priorCredit = $priorRow['credit'] ?? 0.0;
            $periodDebit = $periodRow['debit'] ?? 0.0;
            $periodCredit = $periodRow['credit'] ?? 0.0;
            $openingBalance = (float) ($account->opening_balance ?? 0);
            if (abs($openingBalance) < 0.005 && $priorDebit < 0.005 && $priorCredit < 0.005
                && $periodDebit < 0.005 && $periodCredit < 0.005) {
                continue;
            }

            $initialSigned = $account->account_type === Account::TYPE_DEBIT_NORMAL ? $openingBalance : -$openingBalance;
            $openingSigned = round($initialSigned + $priorDebit - $priorCredit, 2);
            $closingSigned = round($openingSigned + $periodDebit - $periodCredit, 2);

            $openingDebit = $openingSigned > 0 ? $openingSigned : 0.0;
            $openingCredit = $openingSigned < 0 ? abs($openingSigned) : 0.0;
            $closingDebit = $closingSigned > 0 ? $closingSigned : 0.0;
            $closingCredit = $closingSigned < 0 ? abs($closingSigned) : 0.0;

            $normalSide = $account->account_type === Account::TYPE_DEBIT_NORMAL ? 'debit' : 'credit';
            $isAbnormal = false;
            if (abs($closingSigned) >= 0.005) {
                $closingSide = $closingSigned > 0 ? 'debit' : 'credit';
                $isAbnormal = $closingSide !== $normalSide;
            }

            $rows[] = [
                'account_id' => $account->id,
                'code' => (string) $account->code,
                'name' => (string) $account->name_en,
                'account_group' => (string) $account->account_group,
                'account_type' => (string) $account->account_type,
                'opening_balance' => round($openingSigned, 2),
                'opening_debit' => round($openingDebit, 2),
                'opening_credit' => round($openingCredit, 2),
                'period_debit' => round($periodDebit, 2),
                'period_credit' => round($periodCredit, 2),
                'closing_balance' => round($closingSigned, 2),
                'closing_debit' => round($closingDebit, 2),
                'closing_credit' => round($closingCredit, 2),
                'normal_side' => $normalSide,
                'is_abnormal' => $isAbnormal,
                'abnormal_flag' => $isAbnormal,
            ];

            $totals['opening_debit'] += $openingDebit;
            $totals['opening_credit'] += $openingCredit;
            $totals['period_debit'] += $periodDebit;
            $totals['period_credit'] += $periodCredit;
            $totals['closing_debit'] += $closingDebit;
            $totals['closing_credit'] += $closingCredit;
        }

        foreach ($totals as $key => $value) {
            $totals[$key] = round($value, 2);
        }

        $closingDifference = round($totals['closing_debit'] - $totals['closing_credit'], 2);
        $periodDifference = round($totals['period_debit'] - $totals['period_credit'], 2);

        return [
            'title' => 'Trial Balance',
            'period' => [
                'year' => $year,
                'month' => $month,
                'month_name' => $startDate->format('F'),
                'label' => $startDate->format('F Y'),
                'start' => $start,
                'end' => $end,
            ],
            'rows' => $rows,
            'totals' => $totals,
            'total_debit' => $totals['closing_debit'],
            'total_credit' => $totals['closing_credit'],
            'difference' => $closingDifference,
            'error_amount' => abs($closingDifference),
            'period_difference' => $periodDifference,
            'balanced' => abs($closingDifference) <= 0.01,
            'period_balanced' => abs($periodDifference) <= 0.01,
            'abnormal_accounts' => array_values(array_filter($rows, fn ($r) => $r['is_abnormal'])),
        ];
    }

    public function trialBalanceComparative(string $tenantId, int $year, int $month, float $significantThreshold = 50.0): array
    {
        $currentDate = Carbon::create($year, $month, 1);
        $prevDate = $currentDate->copy()->subMonth();
        $lastYearDate = $currentDate->copy()->subYear();

        $current = $this->trialBalance($tenantId, $year, $month);
        $previous = $this->trialBalance($tenantId, $prevDate->year, $prevDate->month);
        $lastYear = $this->trialBalance($tenantId, $lastYearDate->year, $lastYearDate->month);

        $index = function (array $tb): array {
            $out = [];
            foreach ($tb['rows'] as $r) {
                $out[$r['account_id']] = $r;
            }

            return $out;
        };
        $curMap = $index($current);
        $prevMap = $index($previous);
        $lyMap = $index($lastYear);

        $ids = array_unique(array_merge(array_keys($curMap), array_keys($prevMap), array_keys($lyMap)));
        $rows = [];
        $alerts = [];

        foreach ($ids as $id) {
            $c = $curMap[$id] ?? null;
            $p = $prevMap[$id] ?? null;
            $l = $lyMap[$id] ?? null;
            $meta = $c ?? $p ?? $l;
            $curBal = $c['closing_balance'] ?? 0.0;
            $prevBal = $p['closing_balance'] ?? 0.0;
            $lyBal = $l['closing_balance'] ?? 0.0;

            $compareOne = function (float $currentBal, float $baseline): array {
                $variance = round($currentBal - $baseline, 2);
                if (abs($baseline) > 0.001) {
                    $percent = round(($variance / abs($baseline)) * 100, 2);
                } elseif (abs($currentBal) > 0.001) {
                    $percent = null;
                } else {
                    $percent = 0.0;
                }
                $significant = $percent === null ? abs($currentBal) > 0.001 : abs($percent) >= 50.0;

                return [
                    'baseline' => round($baseline, 2),
                    'variance_amount' => $variance,
                    'variance_percent' => $percent,
                    'significant' => $significant,
                ];
            };

            $vsPrev = $compareOne($curBal, $prevBal);
            $vsLy = $compareOne($curBal, $lyBal);
            $vsPrev['significant'] = $vsPrev['variance_percent'] === null
                ? abs($curBal) > 0.001
                : abs((float) $vsPrev['variance_percent']) >= $significantThreshold;
            $vsLy['significant'] = $vsLy['variance_percent'] === null
                ? abs($curBal) > 0.001
                : abs((float) $vsLy['variance_percent']) >= $significantThreshold;

            $row = [
                'account_id' => $meta['account_id'],
                'code' => $meta['code'],
                'name' => $meta['name'],
                'account_group' => $meta['account_group'],
                'current_balance' => $curBal,
                'current_debit' => $c['closing_debit'] ?? 0.0,
                'current_credit' => $c['closing_credit'] ?? 0.0,
                'previous_month' => $vsPrev + ['closing_balance' => round($prevBal, 2)],
                'same_month_last_year' => $vsLy + ['closing_balance' => round($lyBal, 2)],
                'significant_change' => $vsPrev['significant'] || $vsLy['significant'],
            ];
            $rows[] = $row;

            if ($row['significant_change']) {
                $alerts[] = [
                    'account_id' => $meta['account_id'],
                    'code' => $meta['code'],
                    'name' => $meta['name'],
                    'current_balance' => $curBal,
                    'vs_previous_month' => $vsPrev,
                    'vs_same_month_last_year' => $vsLy,
                ];
            }
        }

        return [
            'title' => 'Comparative Trial Balance',
            'period' => [
                'year' => $year,
                'month' => $month,
                'label' => $currentDate->format('F Y'),
                'previous_month' => $prevDate->format('F Y'),
                'same_month_last_year' => $lastYearDate->format('F Y'),
                'significant_threshold_percent' => $significantThreshold,
            ],
            'current' => $current,
            'previous_month_totals' => $previous['totals'],
            'same_month_last_year_totals' => $lastYear['totals'],
            'rows' => $rows,
            'significant_alerts' => $alerts,
            'significant_alert_count' => count($alerts),
        ];
    }

    public function trialBalanceErrors(string $tenantId, int $year, int $month): array
    {
        $startDate = Carbon::create($year, $month, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();
        $start = $startDate->toDateString();
        $end = $endDate->toDateString();

        $vouchers = AccountingVoucher::where('tenant_id', $tenantId)
            ->where('status', AccountingVoucher::STATUS_POSTED)
            ->whereDate('voucher_date', '>=', $start)
            ->whereDate('voucher_date', '<=', $end)
            ->with(['entries.account:id,code,name_en'])
            ->orderBy('voucher_date')
            ->orderBy('voucher_number')
            ->get();

        $duplicates = [];
        $groups = [];
        foreach ($vouchers as $voucher) {
            $entrySignature = $voucher->entries->map(fn ($e) => $e->account_id.':'.round((float) $e->debit, 2).':'.round((float) $e->credit, 2))->sort()->implode('|');
            $key = $voucher->voucher_type.'|'.round((float) $voucher->total_debit, 2).'|'.($voucher->voucher_date?->toDateString() ?? '').'|'.$entrySignature;
            $groups[$key][] = $voucher;
        }
        foreach ($groups as $group) {
            if (count($group) > 1) {
                foreach ($group as $v) {
                    $duplicates[] = [
                        'voucher_id' => $v->id,
                        'voucher_number' => $v->voucher_number,
                        'voucher_date' => $v->voucher_date?->toDateString(),
                        'voucher_type' => $v->voucher_type,
                        'total_amount' => round((float) $v->total_debit, 2),
                        'copy_count' => count($group),
                    ];
                }
            }
        }

        $count = $vouchers->count();
        $avg = $count > 0 ? $vouchers->avg(fn ($v) => (float) $v->total_debit) : 0.0;
        $threshold = round($avg * 3, 2);
        $unusual = [];
        if ($count >= 2 && $avg > 0) {
            foreach ($vouchers as $v) {
                $amt = round((float) $v->total_debit, 2);
                if ($amt > $threshold) {
                    $unusual[] = [
                        'voucher_id' => $v->id,
                        'voucher_number' => $v->voucher_number,
                        'voucher_date' => $v->voucher_date?->toDateString(),
                        'amount' => $amt,
                        'average_amount' => round($avg, 2),
                        'threshold' => $threshold,
                        'ratio' => $avg > 0 ? round($amt / $avg, 2) : null,
                    ];
                }
            }
        }

        $zeroEntries = [];
        $unbalanced = [];
        foreach ($vouchers as $v) {
            $debit = 0.0;
            $credit = 0.0;
            foreach ($v->entries as $e) {
                $d = round((float) $e->debit, 2);
                $c = round((float) $e->credit, 2);
                $debit += $d;
                $credit += $c;
                if (abs($d) < 0.0001 && abs($c) < 0.0001) {
                    $zeroEntries[] = [
                        'voucher_id' => $v->id,
                        'voucher_number' => $v->voucher_number,
                        'entry_id' => $e->id,
                        'account_code' => $e->account?->code,
                        'account_name' => $e->account?->name_en,
                        'description' => $e->description,
                    ];
                }
            }
            $debit = round($debit, 2);
            $credit = round($credit, 2);
            if (abs($debit - $credit) > 0.01 || abs($debit - (float) $v->total_debit) > 0.01 || abs($credit - (float) $v->total_credit) > 0.01) {
                $unbalanced[] = [
                    'voucher_id' => $v->id,
                    'voucher_number' => $v->voucher_number,
                    'voucher_date' => $v->voucher_date?->toDateString(),
                    'entry_debit_total' => $debit,
                    'entry_credit_total' => $credit,
                    'voucher_total_debit' => round((float) $v->total_debit, 2),
                    'voucher_total_credit' => round((float) $v->total_credit, 2),
                    'difference' => round($debit - $credit, 2),
                ];
            }
        }

        $totalIssues = count($duplicates) + count($unusual) + count($zeroEntries) + count($unbalanced);

        return [
            'title' => 'Trial Balance Error Detection',
            'period' => ['year' => $year, 'month' => $month, 'start' => $start, 'end' => $end],
            'voucher_count' => $count,
            'average_voucher_amount' => round($avg, 2),
            'unusual_threshold' => $threshold,
            'total_issues' => $totalIssues,
            'errors' => [
                'duplicate_transactions' => [
                    'count' => count($duplicates),
                    'items' => $duplicates,
                ],
                'unusual_amounts' => [
                    'count' => count($unusual),
                    'items' => $unusual,
                ],
                'zero_amount_entries' => [
                    'count' => count($zeroEntries),
                    'items' => $zeroEntries,
                ],
                'unbalanced_entries' => [
                    'count' => count($unbalanced),
                    'items' => $unbalanced,
                ],
            ],
            'is_clean' => $totalIssues === 0,
        ];
    }

    // ── Balance Sheet ──────────────────────────────────────────────────

    public function balanceSheet(string $tenantId, ?string $asOf = null): array
    {
        $asOf = $asOf ? Carbon::parse($asOf)->toDateString() : now()->toDateString();
        $balances = $this->naturalBalancesAsOf($tenantId, $asOf);

        $currentAssets = [];
        $fixedAssets = [];
        $otherAssets = [];
        $currentLiabilities = [];
        $longTermLiabilities = [];
        $otherLiabilities = [];
        $equityAccounts = [];
        $totalIncome = 0.0;
        $totalExpense = 0.0;

        $assetGroups = [
            'cash_in_hand' => 0.0,
            'bank_accounts' => 0.0,
            'mobile_banking' => 0.0,
            'receivables' => 0.0,
            'advances' => 0.0,
            'prepaid_expenses' => 0.0,
            'inventory' => 0.0,
            'other_current_assets' => 0.0,
        ];
        $grossFixed = 0.0;
        $accumulatedDepreciation = 0.0;

        foreach ($balances as $b) {
            $amount = round((float) $b['balance'], 2);
            if (abs($amount) < 0.005) {
                continue;
            }
            $code = (int) $b['code'];
            $group = $b['account_group'];

            if ($group === 'asset') {
                if ($code >= 1200 && $code < 1300) {
                    if ($code === 1290) {
                        // 1290 is a contra-asset (credit-normal ledger account => negative natural balance)
                        $contra = abs($amount);
                        $accumulatedDepreciation = round($accumulatedDepreciation + $contra, 2);
                        $fixedAssets[] = [
                            'account_id' => $b['account_id'],
                            'code' => $b['code'],
                            'name' => $b['name_en'],
                            'amount' => -$contra,
                            'is_contra' => true,
                        ];
                    } elseif ($code >= 1210) {
                        $grossFixed = round($grossFixed + $amount, 2);
                        $fixedAssets[] = [
                            'account_id' => $b['account_id'],
                            'code' => $b['code'],
                            'name' => $b['name_en'],
                            'amount' => $amount,
                            'is_contra' => false,
                        ];
                    } else {
                        $otherAssets[] = [
                            'account_id' => $b['account_id'],
                            'code' => $b['code'],
                            'name' => $b['name_en'],
                            'amount' => $amount,
                        ];
                    }
                } elseif ($code >= 1100 && $code < 1200) {
                    $bucket = 'other_current_assets';
                    if (in_array($code, [1111, 1112, 1113], true)) {
                        $bucket = 'cash_in_hand';
                    } elseif ($code >= 1121 && $code <= 1129) {
                        $bucket = 'bank_accounts';
                    } elseif ($code >= 1131 && $code <= 1139) {
                        $bucket = 'mobile_banking';
                    } elseif ($code >= 1140 && $code <= 1149) {
                        $bucket = 'receivables';
                    } elseif ($code === 1150) {
                        $bucket = 'advances';
                    } elseif ($code === 1160) {
                        $bucket = 'prepaid_expenses';
                    } elseif ($code === 1180) {
                        $bucket = 'inventory';
                    }
                    $assetGroups[$bucket] = round($assetGroups[$bucket] + $amount, 2);
                    $currentAssets[] = [
                        'account_id' => $b['account_id'],
                        'code' => $b['code'],
                        'name' => $b['name_en'],
                        'bucket' => $bucket,
                        'amount' => $amount,
                    ];
                } else {
                    $otherAssets[] = [
                        'account_id' => $b['account_id'],
                        'code' => $b['code'],
                        'name' => $b['name_en'],
                        'amount' => $amount,
                    ];
                }
            } elseif ($group === 'liability') {
                if ($code >= 2100 && $code < 2200) {
                    $currentLiabilities[] = [
                        'account_id' => $b['account_id'],
                        'code' => $b['code'],
                        'name' => $b['name_en'],
                        'amount' => $amount,
                    ];
                } elseif ($code >= 2200 && $code < 2300) {
                    $longTermLiabilities[] = [
                        'account_id' => $b['account_id'],
                        'code' => $b['code'],
                        'name' => $b['name_en'],
                        'amount' => $amount,
                    ];
                } else {
                    $otherLiabilities[] = [
                        'account_id' => $b['account_id'],
                        'code' => $b['code'],
                        'name' => $b['name_en'],
                        'amount' => $amount,
                    ];
                }
            } elseif ($group === 'equity') {
                $equityAccounts[] = [
                    'account_id' => $b['account_id'],
                    'code' => $b['code'],
                    'name' => $b['name_en'],
                    'amount' => $amount,
                ];
            } elseif ($group === 'income') {
                $totalIncome += $amount;
            } elseif ($group === 'expense') {
                $totalExpense += $amount;
            }
        }

        $totalCurrentAssets = round(array_sum($assetGroups), 2);
        $netFixedAssets = round($grossFixed - $accumulatedDepreciation, 2);
        $totalOtherAssets = round(array_sum(array_column($otherAssets, 'amount')), 2);
        $totalAssets = round($totalCurrentAssets + $netFixedAssets + $totalOtherAssets, 2);

        $totalCurrentLiabilities = round(array_sum(array_column($currentLiabilities, 'amount')), 2);
        $totalLongTermLiabilities = round(array_sum(array_column($longTermLiabilities, 'amount')), 2);
        $totalOtherLiabilities = round(array_sum(array_column($otherLiabilities, 'amount')), 2);
        $totalLiabilities = round($totalCurrentLiabilities + $totalLongTermLiabilities + $totalOtherLiabilities, 2);

        $equityAccountTotal = round(array_sum(array_column($equityAccounts, 'amount')), 2);
        $unclosedEarnings = round($totalIncome - $totalExpense, 2);
        $totalEquity = round($equityAccountTotal + $unclosedEarnings, 2);
        $totalLiabilitiesAndEquity = round($totalLiabilities + $totalEquity, 2);

        return [
            'title' => 'Balance Sheet',
            'as_of' => $asOf,
            'assets' => [
                'current_assets' => [
                    'lines' => $currentAssets,
                    'groups' => [
                        'cash_in_hand' => $assetGroups['cash_in_hand'],
                        'bank_accounts' => $assetGroups['bank_accounts'],
                        'mobile_banking' => $assetGroups['mobile_banking'],
                        'receivables' => $assetGroups['receivables'],
                        'advances' => $assetGroups['advances'],
                        'prepaid_expenses' => $assetGroups['prepaid_expenses'],
                        'inventory' => $assetGroups['inventory'],
                        'other_current_assets' => $assetGroups['other_current_assets'],
                    ],
                    'total' => $totalCurrentAssets,
                ],
                'fixed_assets' => [
                    'lines' => $fixedAssets,
                    'gross_fixed_assets' => $grossFixed,
                    'accumulated_depreciation' => $accumulatedDepreciation,
                    'net_fixed_assets' => $netFixedAssets,
                    'total' => $netFixedAssets,
                ],
                'other_assets' => [
                    'lines' => $otherAssets,
                    'total' => $totalOtherAssets,
                ],
                'total_assets' => $totalAssets,
            ],
            'liabilities' => [
                'current_liabilities' => [
                    'lines' => $currentLiabilities,
                    'total' => $totalCurrentLiabilities,
                ],
                'long_term_liabilities' => [
                    'lines' => $longTermLiabilities,
                    'total' => $totalLongTermLiabilities,
                ],
                'other_liabilities' => [
                    'lines' => $otherLiabilities,
                    'total' => $totalOtherLiabilities,
                ],
                'total_liabilities' => $totalLiabilities,
            ],
            'equity' => [
                'lines' => $equityAccounts,
                'accounts_total' => $equityAccountTotal,
                'unclosed_earnings' => $unclosedEarnings,
                'total_equity' => $totalEquity,
            ],
            'total_liabilities_and_equity' => $totalLiabilitiesAndEquity,
            'difference' => round($totalAssets - $totalLiabilitiesAndEquity, 2),
            'balanced' => abs($totalAssets - $totalLiabilitiesAndEquity) <= 0.01,
        ];
    }

    // ── Cash Flow Statement ────────────────────────────────────────────

    private function isLiquidCode(string $code): bool
    {
        return str_starts_with($code, '111') || str_starts_with($code, '112') || str_starts_with($code, '113');
    }

    private function liquidLedgerBalanceAsOf(string $tenantId, ?string $asOf): float
    {
        $balances = $this->naturalBalancesAsOf($tenantId, $asOf);
        $total = 0.0;
        foreach ($balances as $b) {
            if ($b['account_group'] === 'asset' && $this->isLiquidCode((string) $b['code'])) {
                $total += (float) $b['balance'];
            }
        }

        return round($total, 2);
    }

    public function cashFlowStatement(string $tenantId, string $from, string $to): array
    {
        $fromDate = Carbon::parse($from)->toDateString();
        $toDate = Carbon::parse($to)->toDateString();
        $opening = $this->liquidLedgerBalanceAsOf($tenantId, Carbon::parse($fromDate)->subDay()->toDateString());
        $closing = $this->liquidLedgerBalanceAsOf($tenantId, $toDate);

        $voucherIds = AccountingVoucher::where('tenant_id', $tenantId)
            ->where('status', AccountingVoucher::STATUS_POSTED)
            ->whereDate('voucher_date', '>=', $fromDate)
            ->whereDate('voucher_date', '<=', $toDate)
            ->pluck('id');

        $lines = [
            'operating' => [
                'fee_income_receipts' => 0.0,
                'other_income_receipts' => 0.0,
                'other_operating_receipts' => 0.0,
                'salary_payments' => 0.0,
                'other_expense_payments' => 0.0,
                'other_operating_payments' => 0.0,
            ],
            'investing' => [
                'proceeds_from_asset_sale' => 0.0,
                'purchase_of_fixed_assets' => 0.0,
            ],
            'financing' => [
                'loan_or_capital_received' => 0.0,
                'loan_repayment_or_drawings' => 0.0,
            ],
        ];

        if ($voucherIds->isNotEmpty()) {
            $vouchers = AccountingVoucher::whereIn('id', $voucherIds)
                ->with(['entries.account:id,code,account_group,account_type'])
                ->get();

            foreach ($vouchers as $voucher) {
                $liquidNet = 0.0;
                $hasLiquid = false;
                $touchesFixedAsset = false;
                $touchesLongTermOrEquity = false;
                $hasIncome = false;
                $hasFeeIncome = false;
                $hasSalaryExpense = false;
                $hasExpense = false;

                foreach ($voucher->entries as $entry) {
                    $account = $entry->account;
                    if (! $account) {
                        continue;
                    }
                    $code = (string) $account->code;
                    $net = (float) $entry->debit - (float) $entry->credit;
                    if ($this->isLiquidCode($code) && $account->account_group === 'asset') {
                        $hasLiquid = true;
                        $liquidNet += $net;
                    }

                    $codeInt = (int) $code;
                    if ($account->account_group === 'asset' && $codeInt >= 1200 && $codeInt < 1300) {
                        $touchesFixedAsset = true;
                    }
                    if ($account->account_group === 'equity' || ($codeInt >= 2200 && $codeInt < 2300)) {
                        $touchesLongTermOrEquity = true;
                    }
                    if ($account->account_group === 'income') {
                        $hasIncome = true;
                        if (in_array($this->incomeCategoryForCode($code), ['fee_income', 'transport_income', 'canteen_income', 'hostel_income'], true)) {
                            $hasFeeIncome = true;
                        }
                    }
                    if ($account->account_group === 'expense') {
                        $hasExpense = true;
                        if ($this->expenseCategoryForCode($code) === 'staff_salary') {
                            $hasSalaryExpense = true;
                        }
                    }
                }

                $liquidNet = round($liquidNet, 2);
                if (! $hasLiquid || abs($liquidNet) < 0.005) {
                    continue;
                }

                if ($voucher->reference_type === 'accounting_year_end') {
                    continue;
                }

                if ($touchesFixedAsset) {
                    if ($liquidNet > 0) {
                        $lines['investing']['proceeds_from_asset_sale'] = round($lines['investing']['proceeds_from_asset_sale'] + $liquidNet, 2);
                    } else {
                        $lines['investing']['purchase_of_fixed_assets'] = round($lines['investing']['purchase_of_fixed_assets'] + $liquidNet, 2);
                    }
                    continue;
                }

                if ($touchesLongTermOrEquity) {
                    if ($liquidNet > 0) {
                        $lines['financing']['loan_or_capital_received'] = round($lines['financing']['loan_or_capital_received'] + $liquidNet, 2);
                    } else {
                        $lines['financing']['loan_repayment_or_drawings'] = round($lines['financing']['loan_repayment_or_drawings'] + $liquidNet, 2);
                    }
                    continue;
                }

                if ($liquidNet > 0) {
                    if ($hasFeeIncome || $voucher->reference_type === 'fee_payment') {
                        $lines['operating']['fee_income_receipts'] = round($lines['operating']['fee_income_receipts'] + $liquidNet, 2);
                    } elseif ($hasIncome) {
                        $lines['operating']['other_income_receipts'] = round($lines['operating']['other_income_receipts'] + $liquidNet, 2);
                    } else {
                        $lines['operating']['other_operating_receipts'] = round($lines['operating']['other_operating_receipts'] + $liquidNet, 2);
                    }
                } else {
                    if ($hasSalaryExpense) {
                        $lines['operating']['salary_payments'] = round($lines['operating']['salary_payments'] + $liquidNet, 2);
                    } elseif ($hasExpense) {
                        $lines['operating']['other_expense_payments'] = round($lines['operating']['other_expense_payments'] + $liquidNet, 2);
                    } else {
                        $lines['operating']['other_operating_payments'] = round($lines['operating']['other_operating_payments'] + $liquidNet, 2);
                    }
                }
            }
        }

        $operatingNet = round(array_sum($lines['operating']), 2);
        $investingNet = round(array_sum($lines['investing']), 2);
        $financingNet = round(array_sum($lines['financing']), 2);
        $netCashFlow = round($operatingNet + $investingNet + $financingNet, 2);
        $expectedClosing = round($opening + $netCashFlow, 2);

        return [
            'title' => 'Cash Flow Statement',
            'period' => ['from' => $fromDate, 'to' => $toDate],
            'operating_activities' => [
                'receipts' => [
                    'fee_collection' => $lines['operating']['fee_income_receipts'],
                    'other_income' => $lines['operating']['other_income_receipts'],
                    'other_operating_receipts' => $lines['operating']['other_operating_receipts'],
                ],
                'payments' => [
                    'salary_payments' => $lines['operating']['salary_payments'],
                    'other_expense_payments' => $lines['operating']['other_expense_payments'],
                    'other_operating_payments' => $lines['operating']['other_operating_payments'],
                ],
                'net_cash_from_operating' => $operatingNet,
            ],
            'investing_activities' => [
                'purchase_of_fixed_assets' => $lines['investing']['purchase_of_fixed_assets'],
                'proceeds_from_asset_sale' => $lines['investing']['proceeds_from_asset_sale'],
                'net_cash_from_investing' => $investingNet,
            ],
            'financing_activities' => [
                'loan_or_capital_received' => $lines['financing']['loan_or_capital_received'],
                'loan_repayment_or_drawings' => $lines['financing']['loan_repayment_or_drawings'],
                'net_cash_from_financing' => $financingNet,
            ],
            'net_change_in_cash' => $netCashFlow,
            'opening_cash_balance' => $opening,
            'closing_cash_balance' => $closing,
            'expected_closing_balance' => $expectedClosing,
            'difference' => round($closing - $expectedClosing, 2),
            'reconciled' => abs($closing - $expectedClosing) <= 0.01,
        ];
    }

    public function annualCashFlow(string $tenantId, int $year): array
    {
        return $this->cashFlowStatement($tenantId, "{$year}-01-01", "{$year}-12-31");
    }

    // ── Year-end closing helpers ───────────────────────────────────────

    /**
     * Per profit & loss account natural balance for a period (year-end closing vouchers excluded).
     *
     * @return array<int, array{account_id:string,code:string,name_en:string,account_group:string,balance:float}>
     */
    public function profitAndLossBalancesForRange(string $tenantId, string $from, string $to): array
    {
        $rows = $this->movementRows($tenantId, $from, $to, true);
        $out = [];
        foreach ($rows as $row) {
            if (! in_array($row->account_group, ['income', 'expense'], true)) {
                continue;
            }
            $balance = $row->account_group === 'income'
                ? round((float) $row->credit - (float) $row->debit, 2)
                : round((float) $row->debit - (float) $row->credit, 2);
            if (abs($balance) < 0.005) {
                continue;
            }
            $out[] = [
                'account_id' => (string) $row->account_id,
                'code' => (string) $row->code,
                'name_en' => (string) $row->name_en,
                'account_group' => (string) $row->account_group,
                'balance' => $balance,
            ];
        }

        return $out;
    }

    /**
     * Natural balances snapshot for every account as of a date (for opening balance archives).
     *
     * @return array<int, array{account_id:string,code:string,name:string,account_group:string,account_type:string,balance:float,side:string}>
     */
    public function balancesSnapshot(string $tenantId, string $asOf): array
    {
        $balances = $this->naturalBalancesAsOf($tenantId, $asOf);
        $rows = [];
        foreach ($balances as $b) {
            $amount = round((float) $b['balance'], 2);
            if (abs($amount) < 0.005 && $b['account_group'] === 'asset' && false) {
                continue;
            }
            $rows[] = [
                'account_id' => $b['account_id'],
                'code' => $b['code'],
                'name' => $b['name_en'],
                'account_group' => $b['account_group'],
                'account_type' => $b['account_type'],
                'balance' => $amount,
                'side' => ($amount >= 0 ? ($b['account_type'] === Account::TYPE_DEBIT_NORMAL ? 'debit' : 'credit') : ($b['account_type'] === Account::TYPE_DEBIT_NORMAL ? 'credit' : 'debit')),
            ];
        }

        return $rows;
    }

    /**
     * Liquid (cash/bank/mobile) balance for bank reconciliation statements summary.
     */
    public function liquidBalanceAsOf(string $tenantId, ?string $asOf = null): float
    {
        return $this->liquidLedgerBalanceAsOf($tenantId, $asOf);
    }

    /**
     * Determine whether a given account code falls into a fixed asset account range.
     */
    public function fixedAssetAccountCodes(): array
    {
        return ['1210', '1220', '1230', '1240', '1250', '1260', '1270', '1280', '1295'];
    }

    /**
     * Throw a validation error when a period is malformed.
     */
    public function parsePeriod(int $year, int $month): Carbon
    {
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            throw ValidationException::withMessages(['period' => 'Invalid accounting period (year/month).']);
        }

        return Carbon::create($year, $month, 1);
    }
}
