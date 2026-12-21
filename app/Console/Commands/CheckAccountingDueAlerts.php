<?php

namespace App\Console\Commands;

use App\Services\Accounting\AccountingCashbookService;
use App\Services\Accounting\AccountingChequeService;
use App\Services\Accounting\AccountingExpenseService;
use App\Services\Accounting\AccountingVendorService;
use Illuminate\Console\Command;

class CheckAccountingDueAlerts extends Command
{
    protected $signature = 'accounting:check-due-alerts {--tenant= : Process a single tenant by ID}';

    protected $description = 'Create accounting alerts for overdue expense approvals, overdue vendor payments, expiring cheque books and minimum cash/bank balance';

    public function handle(
        AccountingExpenseService $expenses,
        AccountingVendorService $vendors,
        AccountingChequeService $cheques,
        AccountingCashbookService $cashbooks
    ): int {
        $tenantId = $this->option('tenant') ?: null;

        $approval = $expenses->notifyExpenseApprovalOverdue($tenantId);
        $payments = $vendors->notifyOverdueVendorPayments($tenantId);
        $chequeBooks = $cheques->notifyExpiringChequeBooks($tenantId);
        $cashbookMinimum = $cashbooks->checkMinimumBalanceAlerts($tenantId);

        $this->info('Accounting due alerts complete: '.json_encode([
            'expense_approval' => $approval,
            'vendor_payment' => $payments,
            'cheque_books' => $chequeBooks,
            'cashbook_minimum' => $cashbookMinimum,
        ]));

        return self::SUCCESS;
    }
}
