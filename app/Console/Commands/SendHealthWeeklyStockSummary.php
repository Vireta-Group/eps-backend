<?php

namespace App\Console\Commands;

use App\Services\Health\HealthInventoryService;
use Illuminate\Console\Command;

class SendHealthWeeklyStockSummary extends Command
{
    protected $signature = 'health:weekly-stock-summary {--tenant= : Process a single tenant by ID}';

    protected $description = 'Send the weekly medicine stock summary (low stock, near expiry, expired, pending approvals, stock value) to the principal';

    public function handle(HealthInventoryService $inventory): int
    {
        $tenantId = $this->option('tenant') ?: null;

        $summary = $inventory->sendWeeklySummaries($tenantId);

        $this->info('Health weekly stock summary complete: '.json_encode([
            'tenants' => $summary['tenants'] ?? 0,
            'notifications_sent' => $summary['notifications_sent'] ?? 0,
        ]));

        return self::SUCCESS;
    }
}
