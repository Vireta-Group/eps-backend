<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingBankReconciliation;
use App\Services\Accounting\AccountingReportService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Reporting & analytics: financial dashboard, daily cashbook, weekly summary, monthly P&L and balance sheet, cash flow, budget vs actual, trial balance, vendor aging, bank reconciliation reports, one-page executive summary, department-wise cost, year-over-year comparison and KPI dashboard.', weight: 111)]
class AccountingReportController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingReportService $reports
    ) {
    }

    private function respond(callable $callback): JsonResponse
    {
        try {
            return response()->json(['status' => 'success', 'data' => $callback()]);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }
    }

    private function yearMonth(Request $request): array
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        return [
            (int) ($validated['year'] ?? now()->year),
            (int) ($validated['month'] ?? now()->month),
        ];
    }

    public function dashboard(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the financial dashboard.', 403);
        }
        [$year, $month] = $this->yearMonth($request);

        return $this->respond(fn () => $this->reports->dashboard($request->user()->tenant_id, $year, $month));
    }

    public function dailyCashbook(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the daily cashbook report.', 403);
        }
        $validated = $request->validate([
            'date' => ['nullable', 'date'],
        ]);

        return $this->respond(fn () => $this->reports->dailyCashbook(
            $request->user()->tenant_id,
            $validated['date'] ?? null
        ));
    }

    public function weeklySummary(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the weekly summary.', 403);
        }
        $validated = $request->validate([
            'end_date' => ['nullable', 'date'],
        ]);

        return $this->respond(fn () => $this->reports->weeklySummary(
            $request->user()->tenant_id,
            $validated['end_date'] ?? null
        ));
    }

    public function monthlyProfitLoss(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the monthly profit & loss report.', 403);
        }
        [$year, $month] = $this->yearMonth($request);

        return $this->respond(fn () => $this->reports->monthlyProfitLoss(
            $request->user()->tenant_id,
            $year,
            $month
        ));
    }

    public function monthlyBalanceSheet(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the monthly balance sheet.', 403);
        }
        [$year, $month] = $this->yearMonth($request);

        return $this->respond(fn () => $this->reports->monthlyBalanceSheet(
            $request->user()->tenant_id,
            $year,
            $month
        ));
    }

    public function cashFlow(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the cash flow report.', 403);
        }
        $validated = $request->validate([
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'required_with:from', 'after_or_equal:from'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        return $this->respond(fn () => $this->reports->cashFlowReport(
            $request->user()->tenant_id,
            $validated['from'] ?? null,
            $validated['to'] ?? null,
            isset($validated['year']) ? (int) $validated['year'] : null,
            isset($validated['month']) ? (int) $validated['month'] : null
        ));
    }

    public function budgetVsActual(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the budget vs actual report.', 403);
        }
        $validated = $request->validate([
            'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'budget_id' => ['nullable', 'uuid'],
            'department_id' => ['nullable', 'uuid'],
            'account_id' => ['nullable', 'uuid'],
        ]);

        return $this->respond(fn () => $this->reports->budgetVsActualReport(
            $request->user()->tenant_id,
            $validated
        ));
    }

    public function trialBalance(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the trial balance report.', 403);
        }
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'comparative' => ['nullable', 'boolean'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        return $this->respond(fn () => $this->reports->trialBalanceReport(
            $request->user()->tenant_id,
            $year,
            $month,
            (bool) ($validated['comparative'] ?? false)
        ));
    }

    public function vendorAging(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the vendor aging report.', 403);
        }
        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid'],
            'as_of' => ['nullable', 'date'],
        ]);

        return $this->respond(fn () => $this->reports->vendorAgingReport(
            $request->user()->tenant_id,
            $validated['vendor_id'] ?? null,
            $validated['as_of'] ?? null
        ));
    }

    public function bankReconciliations(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view bank reconciliation reports.', 403);
        }
        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(AccountingBankReconciliation::STATUSES)],
            'period_month' => ['nullable', 'date_format:Y-m'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->respond(fn () => $this->reports->bankReconciliations(
            $request->user()->tenant_id,
            $validated
        ));
    }

    public function bankReconciliationStatement(Request $request, AccountingBankReconciliation $reconciliation): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view bank reconciliation statements.', 403);
        }
        $this->ensureAccountingTenant($request, $reconciliation->tenant_id);

        return $this->respond(fn () => $this->reports->bankReconciliationStatement($reconciliation));
    }

    public function executiveSummary(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the executive summary.', 403);
        }
        [$year, $month] = $this->yearMonth($request);

        return $this->respond(fn () => $this->reports->executiveSummary(
            $request->user()->tenant_id,
            $year,
            $month
        ));
    }

    public function departmentCost(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the department-wise cost report.', 403);
        }
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'required_with:from', 'after_or_equal:from'],
        ]);

        return $this->respond(fn () => $this->reports->departmentWiseCost(
            $request->user()->tenant_id,
            $validated
        ));
    }

    public function yoyComparison(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the year-over-year comparison.', 403);
        }
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);

        return $this->respond(fn () => $this->reports->yearOverYearComparison(
            $request->user()->tenant_id,
            $year
        ));
    }

    public function kpiDashboard(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the KPI dashboard.', 403);
        }
        [$year, $month] = $this->yearMonth($request);

        return $this->respond(fn () => $this->reports->kpiDashboard(
            $request->user()->tenant_id,
            $year,
            $month
        ));
    }
}
