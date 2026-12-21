<?php

namespace App\Console\Commands;

use App\Models\AccountingBudget;
use App\Services\Accounting\AccountingAuditorService;
use App\Services\Accounting\AccountingBudgetService;
use App\Services\Accounting\AccountingCashbookService;
use App\Services\Accounting\AccountingChequeService;
use App\Services\Accounting\AccountingExpenseService;
use App\Services\Accounting\AccountingFixedAssetService;
use App\Services\Accounting\AccountingVendorService;
use Illuminate\Console\Command;

class CheckAccountingDueAlerts extends Command
{
    protected $signature = 'accounting:check-due-alerts {--tenant= : Process a single tenant by ID}';

    protected $description = 'Create accounting alerts for overdue expense approvals, overdue vendor payments, expiring cheque books, minimum cash/bank balance, budget thresholds, fully depreciated assets and expire auditor access';

    public function handle(
        AccountingExpenseService $expenses,
        AccountingVendorService $vendors,
        AccountingChequeService $cheques,
        AccountingCashbookService $cashbooks,
        AccountingBudgetService $budgets,
        AccountingFixedAssetService $assets,
        AccountingAuditorService $auditors
    ): int {
        $tenantId = $this->option('tenant') ?: null;

        $approval = $expenses->notifyExpenseApprovalOverdue($tenantId);
        $payments = $vendors->notifyOverdueVendorPayments($tenantId);
        $chequeBooks = $cheques->notifyExpiringChequeBooks($tenantId);
        $cashbookMinimum = $cashbooks->checkMinimumBalanceAlerts($tenantId);

        $year = (int) now()->year;
        $month = (int) now()->month;
        $budgetAlerts = [];
        if ($tenantId) {
            $budgetAlerts[$tenantId] = $budgets->checkBudgetAlerts($tenantId, $year, $month);
        } else {
            $budgetTenants = AccountingBudget::whereIn('status', [AccountingBudget::STATUS_APPROVED, AccountingBudget::STATUS_LOCKED])
                ->where('fiscal_year', $year)
                ->distinct()
                ->pluck('tenant_id');
            foreach ($budgetTenants as $budgetTenantId) {
                $budgetAlerts[$budgetTenantId] = $budgets->checkBudgetAlerts((string) $budgetTenantId, $year, $month);
            }
        }

        $depreciatedAssets = $assets->checkFullyDepreciatedAlerts($tenantId);
        $expiredAuditors = $auditors->expireDueAccesses($tenantId);

        $this->info('Accounting due alerts complete: '.json_encode([
            'expense_approval' => $approval,
            'vendor_payment' => $payments,
            'cheque_books' => $chequeBooks,
            'cashbook_minimum' => $cashbookMinimum,
            'budget_alerts' => $budgetAlerts,
            'fully_depreciated_assets' => $depreciatedAssets,
            'expired_auditor_accesses' => $expiredAuditors,
        ]));

        return self::SUCCESS;
    }
}
