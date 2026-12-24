<?php

namespace App\Console\Commands;

use App\Services\Event\EventVolunteerService;
use Illuminate\Console\Command;

class ProcessEventVolunteerAlerts extends Command
{
    protected $signature = 'event:process-volunteer-alerts {--tenant= : Process a single tenant by ID}';

    protected $description = 'Alert supervisors and organizers when assigned volunteers do not check in within the grace period';

    public function handle(EventVolunteerService $volunteers): int
    {
        $tenantId = $this->option('tenant') ?: null;

        $result = $volunteers->notifyAbsentVolunteers($tenantId);

        $this->info('Event volunteer alerts complete: '.json_encode([
            'absent_alerts_sent' => $result['alerted_count'] ?? 0,
        ]));

        return self::SUCCESS;
    }
}
