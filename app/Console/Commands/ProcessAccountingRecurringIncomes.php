<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Accounting\AccountingIncomeService;
use Illuminate\Console\Command;

class ProcessAccountingRecurringIncomes extends Command
{
    protected $signature = 'accounting:process-recurring {--tenant= : Process a single tenant by ID}';

    protected $description = 'Process due recurring incomes: auto-post income entries or create due reminders';

    public function handle(AccountingIncomeService $income): int
    {
        $query = Tenant::query();
        if ($this->option('tenant')) {
            $query->where('id', $this->option('tenant'));
        }

        $totals = ['tenants' => 0, 'posted' => 0, 'reminded' => 0, 'skipped' => 0];
        $processedTenants = 0;

        foreach ($query->get() as $tenant) {
            $result = $income->processRecurring($tenant->id);
            $totals['tenants'] += $result['tenants'];
            $totals['posted'] += $result['posted'];
            $totals['reminded'] += $result['reminded'];
            $totals['skipped'] += $result['skipped'];
            $processedTenants++;

            if (($result['posted'] + $result['reminded'] + $result['skipped']) > 0) {
                $this->info("[{$tenant->id}] posted={$result['posted']} reminded={$result['reminded']} skipped={$result['skipped']}");
            }
        }

        if ($processedTenants === 0) {
            $this->warn('No tenants found.');
        }

        $this->info('Accounting recurring income processing complete: '.json_encode($totals));

        return self::SUCCESS;
    }
}
