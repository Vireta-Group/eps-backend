<?php

namespace App\Console\Commands;

use App\Services\Health\HealthInventoryService;
use Illuminate\Console\Command;

class ProcessHealthInventoryAlerts extends Command
{
    protected $signature = 'health:process-inventory-alerts {--tenant= : Process a single tenant by ID}';

    protected $description = 'Flag expired medicine batches and send expiry alerts (90/60/30/15 days + expired) and low stock alerts (yellow/orange/red) for the medical room inventory';

    public function handle(HealthInventoryService $inventory): int
    {
        $tenantId = $this->option('tenant') ?: null;

        $expiry = $inventory->runExpiryAlerts($tenantId);
        $lowStock = $inventory->runLowStockAlerts($tenantId);

        $this->info('Health inventory alerts complete: '.json_encode([
            'expiry_tenants' => $expiry['tenants'] ?? 0,
            'batches_checked' => $expiry['batches_checked'] ?? 0,
            'expired_flagged' => $expiry['flagged_expired'] ?? 0,
            'expiry_alerts_created' => $expiry['alerts_created'] ?? 0,
            'low_stock_medicines_checked' => $lowStock['medicines_checked'] ?? 0,
            'low_stock_yellow' => $lowStock['yellow'] ?? 0,
            'low_stock_orange' => $lowStock['orange'] ?? 0,
            'low_stock_red' => $lowStock['red'] ?? 0,
            'low_stock_alerts_created' => $lowStock['alerts_created'] ?? 0,
            'notifications_sent' => ($expiry['notifications_sent'] ?? 0) + ($lowStock['notifications_sent'] ?? 0),
        ]));

        return self::SUCCESS;
    }
}
