<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Library\LibraryCirculationService;
use Illuminate\Console\Command;

class ProcessLibraryOverdue extends Command
{
    protected $signature = 'library:process-overdue';

    protected $description = 'Flag overdue issues, sync overdue fines, send due/overdue reminders and admin/parent alerts, expire/promote holds and restore borrowing privileges';

    public function handle(LibraryCirculationService $circulation): int
    {
        $totals = [
            'flagged_overdue' => 0,
            'fines_synced' => 0,
            'due_reminders_sent' => 0,
            'overdue_notifications_sent' => 0,
            'admin_alerts_sent' => 0,
            'parent_notifications_sent' => 0,
            'expired_holds' => 0,
            'promoted_reservations' => 0,
            'expiry_reminders_sent' => 0,
            'privileges_restored' => 0,
        ];

        foreach (Tenant::all() as $tenant) {
            $summary = $circulation->processTenant($tenant->id);
            foreach ($summary as $key => $value) {
                $totals[$key] = ($totals[$key] ?? 0) + $value;
            }

            if (array_sum($summary) > 0) {
                $this->info("[{$tenant->id}] ".json_encode($summary));
            }
        }

        $this->info('Library overdue processing complete: '.json_encode($totals));

        return self::SUCCESS;
    }
}
