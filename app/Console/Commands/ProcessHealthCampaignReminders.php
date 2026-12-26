<?php

namespace App\Console\Commands;

use App\Services\Health\HealthCampaignResultService;
use App\Services\Health\HealthCampaignService;
use Illuminate\Console\Command;

class ProcessHealthCampaignReminders extends Command
{
    protected $signature = 'health:process-campaign-reminders {--tenant= : Process a single tenant by ID}';

    protected $description = 'Send health campaign reminders (7-day/1-day/morning), process consent reminders and auto-identify follow-ups from abnormal campaign results';

    public function handle(HealthCampaignService $campaigns, HealthCampaignResultService $results): int
    {
        $tenantId = $this->option('tenant') ?: null;

        $reminders = $campaigns->processReminders($tenantId);
        $followups = $results->autoIdentifyFollowups($tenantId);

        $this->info('Health campaign reminders complete: '.json_encode([
            'reminders' => $reminders,
            'followups' => $followups,
        ]));

        return self::SUCCESS;
    }
}
