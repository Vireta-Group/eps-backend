<?php

namespace App\Console\Commands;

use App\Models\AssetAllocation;
use App\Services\Asset\AssetAllocationService;
use Illuminate\Console\Command;

class ProcessAssetAllocationReminders extends Command
{
    protected $signature = 'asset:send-allocation-reminders
        {--tenant= : Process a single tenant by ID}
        {--hours= : Minimum hours since allocation/last reminder before sending (default 24)}';

    protected $description = 'Send acknowledgement reminders to recipients of pending asset allocations';

    public function handle(AssetAllocationService $allocations): int
    {
        $tenantId = $this->option('tenant') ?: null;
        $hours = $this->option('hours') !== null && $this->option('hours') !== ''
            ? (int) $this->option('hours')
            : 24;
        $hours = max(1, min(720, $hours));

        $tenantIds = $tenantId
            ? [$tenantId]
            : AssetAllocation::query()
                ->where('status', AssetAllocation::STATUS_ACTIVE)
                ->where('acknowledgement_required', true)
                ->where('acknowledgement_status', AssetAllocation::ACK_PENDING)
                ->distinct()
                ->pluck('tenant_id')
                ->all();

        $results = [];
        foreach ($tenantIds as $tid) {
            try {
                $results[(string) $tid] = $allocations->processPendingReminders((string) $tid, $hours);
            } catch (\Throwable $e) {
                $results[(string) $tid] = ['error' => $e->getMessage()];
            }
        }

        $this->info('Asset allocation reminders complete: '.json_encode([
            'tenants' => $results,
        ]));

        return self::SUCCESS;
    }
}
