<?php

namespace App\Console\Commands;

use App\Models\AccountingFixedAsset;
use App\Services\Accounting\AccountingFixedAssetService;
use Illuminate\Console\Command;

class PostAccountingDepreciation extends Command
{
    protected $signature = 'accounting:post-depreciation
        {--tenant= : Process a single tenant by ID}
        {--year= : Depreciation year (defaults to previous month year)}
        {--month= : Depreciation month 1-12 (defaults to previous month)}';

    protected $description = 'Calculate and post monthly fixed asset depreciation (Dr. Depreciation Expense / Cr. Accumulated Depreciation) and create fully depreciated asset alerts';

    public function handle(AccountingFixedAssetService $assets): int
    {
        $tenantId = $this->option('tenant') ?: null;
        $target = now()->startOfMonth()->subMonth();
        $year = $this->option('year') !== null && $this->option('year') !== ''
            ? (int) $this->option('year')
            : (int) $target->year;
        $month = $this->option('month') !== null && $this->option('month') !== ''
            ? (int) $this->option('month')
            : (int) $target->month;

        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            $this->error('Invalid depreciation period. Provide --year (2000-2100) and --month (1-12).');

            return self::FAILURE;
        }

        $tenantIds = $tenantId
            ? [$tenantId]
            : AccountingFixedAsset::query()
                ->where('status', '!=', AccountingFixedAsset::STATUS_DISPOSED)
                ->distinct()
                ->pluck('tenant_id')
                ->all();

        $results = [];
        foreach ($tenantIds as $tid) {
            try {
                $results[(string) $tid] = $assets->postDepreciation((string) $tid, $year, $month);
            } catch (\Throwable $e) {
                $results[(string) $tid] = ['error' => $e->getMessage()];
            }
        }

        $this->info('Accounting depreciation complete: '.json_encode([
            'year' => $year,
            'month' => $month,
            'tenants' => $results,
        ]));

        return self::SUCCESS;
    }
}
