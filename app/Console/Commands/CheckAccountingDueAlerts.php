<?php

namespace App\Console\Commands;

use App\Services\Accounting\AccountingExpenseService;
use App\Services\Accounting\AccountingVendorService;
use Illuminate\Console\Command;

class CheckAccountingDueAlerts extends Command
{
    protected $signature = 'accounting:check-due-alerts {--tenant= : Process a single tenant by ID}';

    protected $description = 'Create accounting alerts for overdue expense approvals and overdue vendor payments';

    public function handle(AccountingExpenseService $expenses, AccountingVendorService $vendors): int
    {
        $tenantId = $this->option('tenant') ?: null;

        $approval = $expenses->notifyExpenseApprovalOverdue($tenantId);
        $payments = $vendors->notifyOverdueVendorPayments($tenantId);

        $this->info('Accounting due alerts complete: '.json_encode([
            'expense_approval' => $approval,
            'vendor_payment' => $payments,
        ]));

        return self::SUCCESS;
    }
}
