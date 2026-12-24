<?php

namespace App\Console\Commands;

use App\Services\Security\VisitorVisitService;
use Illuminate\Console\Command;

class ProcessVisitorAlerts extends Command
{
    protected $signature = 'security:process-visitor-alerts {--tenant= : Process a single tenant by ID}';

    protected $description = 'Process security visitor alerts: temporary blacklist expiry, host response timeouts, overstay reminders/limit alerts/exceeded status, unreturned badge alerts and ID copy retention purge';

    public function handle(VisitorVisitService $visits): int
    {
        $tenantId = $this->option('tenant') ?: null;
        $result = $visits->processAlerts($tenantId);

        $this->info('Visitor alerts processed: '.json_encode($result));

        return self::SUCCESS;
    }
}
