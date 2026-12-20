<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Library\LibraryDigitalService;
use Illuminate\Console\Command;

class ProcessLibraryDigitalAccess extends Command
{
    protected $signature = 'library:process-digital-access';

    protected $description = 'Expire overdue digital borrowings/reservations, promote reservation queues, send reservation expiry reminders and close expired reading sessions';

    public function handle(LibraryDigitalService $digital): int
    {
        $totals = [
            'expired_borrowings' => 0,
            'expired_reservations' => 0,
            'expiry_reminders' => 0,
            'promoted_reservations' => 0,
            'ended_sessions' => 0,
            'expired_overrides' => 0,
        ];

        foreach (Tenant::all() as $tenant) {
            $summary = $digital->processTenant($tenant->id);
            foreach ($summary as $key => $value) {
                $totals[$key] = ($totals[$key] ?? 0) + $value;
            }

            if (array_sum($summary) > 0) {
                $this->info("[{$tenant->id}] ".json_encode($summary));
            }
        }

        $this->info('Library digital access processing complete: '.json_encode($totals));

        return self::SUCCESS;
    }
}
