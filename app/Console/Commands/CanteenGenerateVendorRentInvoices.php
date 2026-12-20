<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\CanteenVendorController;
use App\Models\CanteenVendorContract;
use App\Models\Tenant;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Module 10 (Canteen §5) — Vendor Management sweep:
 * - প্রতি মাসে Auto Rent Invoice Generate
 * - Overdue Rent Alert + Late Payment Penalty
 * - Contract Expiry এর ৩০ দিন আগে Alert
 */
class CanteenGenerateVendorRentInvoices extends Command
{
    protected $signature = 'canteen:generate-rent-invoices';

    protected $description = 'Canteen vendor: monthly auto rent invoices + overdue alerts + contract expiry (30-day) alerts';

    public function handle(NotificationEngine $notifications): int
    {
        $summary = ['invoices' => 0, 'overdue' => 0, 'expiry_alerts' => 0];

        foreach (Tenant::all() as $tenant) {
            // ১) Auto monthly rent invoice
            $invoices = CanteenVendorController::generateMonthlyRentInvoices($tenant->id);
            $summary['invoices'] += $invoices;

            // ২) Overdue rent + penalty + alert
            $overdue = CanteenVendorController::processOverdueRentInvoices($notifications, $tenant->id);
            $summary['overdue'] += $overdue;

            // ৩) Contract Expiry ৩০ দিন আগে Alert
            $expiring = CanteenVendorContract::where('tenant_id', $tenant->id)
                ->where('status', CanteenVendorContract::STATUS_ACTIVE)
                ->whereDate('contract_end_date', '<=', Carbon::today()->addDays(30))
                ->whereDate('contract_end_date', '>=', Carbon::today())
                ->get();

            foreach ($expiring as $contract) {
                $daysLeft = (int) ceil(Carbon::today()->diffInDays($contract->contract_end_date, false));

                // Already expired — status update
                if ($daysLeft <= 0) {
                    $contract->update(['status' => CanteenVendorContract::STATUS_EXPIRED]);
                    continue;
                }

                $notifications->trigger($tenant->id, 'canteen.vendor.contract.expiring', [
                    'vendor_name' => $contract->vendor_name,
                    'expiry_date' => $contract->contract_end_date->format('d-m-Y'),
                    'days_left' => $daysLeft,
                    'renewal_option' => $contract->renewal_option ? 'নবায়ন সম্ভব' : 'নবায়ন অপশন নেই',
                ]);

                $summary['expiry_alerts']++;
            }

            if ($invoices + $overdue + $expiring->count() > 0) {
                $this->info("[{$tenant->name}] invoices: {$invoices}, overdue: {$overdue}, expiry alerts: {$expiring->count()}");
            }
        }

        $this->info('Total — invoices: ' . $summary['invoices'] . ', overdue: ' . $summary['overdue'] . ', expiry alerts: ' . $summary['expiry_alerts']);

        return self::SUCCESS;
    }
}
