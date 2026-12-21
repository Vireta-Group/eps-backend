<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Library\LibraryInventoryService;
use Illuminate\Console\Command;

class RefreshLibraryRecommendations extends Command
{
    protected $signature = 'library:refresh-recommendations {--tenant= : Refresh a single tenant by ID}';

    protected $description = 'Auto-generate library weeding and purchase recommendations (long-unissued/poor/damaged copies, high demand and low stock books)';

    public function handle(LibraryInventoryService $inventory): int
    {
        $query = Tenant::query();
        if ($tenantId = $this->option('tenant')) {
            $query->where('id', $tenantId);
        }

        $totals = [
            'tenants' => 0,
            'weeding_created' => 0,
            'purchase_created' => 0,
        ];

        foreach ($query->get() as $tenant) {
            $result = $inventory->refreshTenantRecommendations($tenant->id);
            $totals['tenants']++;
            $totals['weeding_created'] += $result['weeding_created'];
            $totals['purchase_created'] += $result['purchase_created'];
        }

        $this->info(sprintf(
            'Library recommendations refreshed for %d tenant(s): %d weeding, %d purchase.',
            $totals['tenants'],
            $totals['weeding_created'],
            $totals['purchase_created']
        ));

        return self::SUCCESS;
    }
}
