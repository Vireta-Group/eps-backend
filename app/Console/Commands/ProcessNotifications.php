<?php

namespace App\Console\Commands;

use App\Services\Settings\NotificationDispatchService;
use Illuminate\Console\Command;

class ProcessNotifications extends Command
{
    protected $signature = 'settings:process-notifications {--limit= : Max notifications per run}';

    protected $description = 'Process pending system notifications (SMS/Email/Push) through configured providers';

    public function handle(NotificationDispatchService $dispatcher): int
    {
        $limit = (int) ($this->option('limit') ?: 50);

        $result = $dispatcher->processPending($limit);

        $this->info("Processed: {$result['processed']}, sent: {$result['sent']}, failed: {$result['failed']}.");

        foreach (['sent', 'failed'] as $key) {
            if ($result[$key] > 0) {
                $this->{$key === 'failed' ? 'warn' : 'info'}(ucfirst($key).": {$result[$key]}");
            }
        }

        return self::SUCCESS;
    }
}
