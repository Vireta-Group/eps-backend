<?php

namespace App\Console\Commands;

use App\Services\Security\EmergencyContactService;
use App\Services\Security\EmergencyDrillService;
use Illuminate\Console\Command;

class ProcessEmergencyReminders extends Command
{
    protected $signature = 'security:process-emergency-reminders {--tenant= : Process a single tenant by ID}';

    protected $description = 'Process emergency reminders: emergency drill reminders within 24 hours and 6-month emergency contact update reminders';

    public function handle(EmergencyDrillService $drills, EmergencyContactService $contacts): int
    {
        $tenantId = $this->option('tenant') ?: null;
        $result = [
            'drills' => $drills->processReminders($tenantId),
            'contacts' => $contacts->processUpdateReminders($tenantId),
        ];

        $this->info('Emergency reminders processed: '.json_encode($result));

        return self::SUCCESS;
    }
}
