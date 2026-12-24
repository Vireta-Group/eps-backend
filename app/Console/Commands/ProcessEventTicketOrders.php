<?php

namespace App\Console\Commands;

use App\Services\Event\EventTicketService;
use Illuminate\Console\Command;

class ProcessEventTicketOrders extends Command
{
    protected $signature = 'event:process-ticket-orders {--tenant= : Process a single tenant by ID}';

    protected $description = 'Expire pending online ticket orders after payment timeout and keep ticket type sale statuses in sync';

    public function handle(EventTicketService $tickets): int
    {
        $tenantId = $this->option('tenant') ?: null;

        $expired = $tickets->expirePendingOrders($tenantId);
        $synced = $tickets->syncAllTypeStatuses($tenantId);

        $this->info('Event ticket orders complete: '.json_encode([
            'orders_expired' => $expired['expired_count'] ?? 0,
            'ticket_types_synced' => $synced,
        ]));

        return self::SUCCESS;
    }
}
