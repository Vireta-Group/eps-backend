<?php

namespace App\Console\Commands;

use App\Models\FuelEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceSchedule;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Module 8 (Transport) — scheduled maintenance due alert (time-based)।
 * "Scheduled Maintenance কাছে আসলে Alert যাবে — Overdue Maintenance Highlight হবে"
 * (km-based due maintenance controller/dashboard theke dekhা যায়)
 */
class CheckTransportMaintenanceDue extends Command
{
    protected $signature = 'transport:check-maintenance-due';

    protected $description = 'Alert upcoming (14 days) and overdue scheduled vehicle maintenance';

    public function handle(NotificationEngine $notifications): int
    {
        $today = Carbon::today();
        $summary = ['alerts' => 0];

        foreach (Tenant::all() as $tenant) {
            $adminIds = User::where('tenant_id', $tenant->id)
                ->where('user_status', 'active')
                ->where('user_type', 'tenant_admin')
                ->pluck('id')
                ->all();

            if ($adminIds === []) {
                continue;
            }

            $schedules = VehicleMaintenanceSchedule::where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->whereNotNull('next_due_date')
                ->whereDate('next_due_date', '<=', $today->copy()->addDays(14))
                ->with('vehicle:id,vehicle_name,registration_number')
                ->get();

            foreach ($schedules as $schedule) {
                $daysLeft = (int) ceil($today->diffInDays($schedule->next_due_date, false));
                $overdue = $daysLeft < 0;

                // একই schedule এ সপ্তাহে একবার alert (৭ দিন dedupe)
                $recentAlert = \App\Models\SystemNotification::where('tenant_id', $tenant->id)
                    ->where('event_key', 'transport.maintenance.due')
                    ->where('body', 'like', '%' . ($schedule->vehicle?->registration_number ?? '') . '%')
                    ->where('created_at', '>=', now()->subDays(7))
                    ->exists();

                if ($recentAlert) {
                    continue;
                }

                $notifications->trigger($tenant->id, 'transport.maintenance.due', [
                    'vehicle_name' => $schedule->vehicle?->vehicle_name,
                    'registration_number' => $schedule->vehicle?->registration_number,
                    'maintenance_type' => $schedule->custom_type ?? $schedule->maintenance_type,
                    'due_date' => $schedule->next_due_date->format('Y-m-d'),
                    'days_left' => (string) max($daysLeft, 0),
                    'status' => $overdue ? 'OVERDUE' : 'upcoming',
                ], ['user_ids' => $adminIds]);

                $summary['alerts']++;
            }
        }

        $this->info("Transport maintenance-due sweep done: {$summary['alerts']} alerts.");

        return self::SUCCESS;
    }
}
