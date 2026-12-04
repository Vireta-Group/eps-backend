<?php

namespace App\Console\Commands;

use App\Services\Settings\WebhookService;
use Illuminate\Console\Command;

class ProcessWebhookRetries extends Command
{
    protected $signature = 'settings:process-webhook-retries';

    protected $description = 'Retry failed webhook deliveries (1min/5min/30min schedule, dead after 3 attempts)';

    public function handle(WebhookService $webhooks): int
    {
        $result = $webhooks->processRetries();

        $this->info("Retried: {$result['retried']}, sent: {$result['sent']}, dead: {$result['dead']}.");

        return self::SUCCESS;
    }
}
