<?php

namespace App\Console\Commands;

use App\Models\CanteenStockEntry;
use App\Models\Tenant;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Module 10 (Canteen §4) — Expiry Tracking:
 * ৭ দিন আগে: First Alert
 * ৩ দিন আগে: Critical Alert
 * Expiry Day: Urgent Alert
 * Expired Stock: flagged, sale এ use করা যাবে না, wastage হিসেবে record।
 */
class CanteenCheckExpiry extends Command
{
    protected $signature = 'canteen:check-expiry';

    protected $description = 'Canteen stock expiry alerts (7/3/0 days) + expired stock flagging + wastage record';

    public function handle(NotificationEngine $notifications): int
    {
        $today = Carbon::today();
        $summary = ['alerts' => 0, 'expired' => 0];

        foreach (Tenant::all() as $tenant) {
            // ৭/৩/০ দিনের মধ্যে expire হবে + remaining ase
            $entries = CanteenStockEntry::where('tenant_id', $tenant->id)
                ->whereNotNull('expiry_date')
                ->where('status', CanteenStockEntry::STATUS_APPROVED)
                ->where('remaining_quantity', '>', 0)
                ->whereDate('expiry_date', '<=', $today->copy()->addDays(7))
                ->with('rawMaterial:id,name_bn,name_en,unit')
                ->get();

            foreach ($entries as $entry) {
                $daysLeft = (int) ceil($today->diffInDays($entry->expiry_date, false));

                // threshold: 7=first, 3=critical, 0=urgent
                $threshold = $daysLeft > 3 ? 7 : ($daysLeft > 0 ? 3 : 0);

                $notifications->trigger($tenant->id, 'canteen.stock.expiring', [
                    'material_name' => $entry->rawMaterial?->name_bn,
                    'batch_number' => $entry->batch_number,
                    'expiry_date' => $entry->expiry_date->format('d-m-Y'),
                    'days_left' => $daysLeft,
                    'alert_level' => $threshold === 7 ? 'প্রথম সতর্কতা' : ($threshold === 3 ? 'জরুরি সতর্কতা' : 'আজই শেষ'),
                ]);

                $summary['alerts']++;
            }

            // Expired — flagged + wastage record
            $expired = CanteenStockEntry::where('tenant_id', $tenant->id)
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<', $today)
                ->where('remaining_quantity', '>', 0)
                ->with('rawMaterial')
                ->get();

            foreach ($expired as $entry) {
                $entry->update(['status' => 'expired_flagged']); // Sale এ use করা যাবে না

                // Wastage হিসেবে Record
                \App\Models\CanteenStockAdjustment::create([
                    'tenant_id' => $tenant->id,
                    'raw_material_id' => $entry->raw_material_id,
                    'adjustment_type' => 'wastage',
                    'quantity' => $entry->remaining_quantity,
                    'direction' => 'decrease',
                    'cost_impact' => round((float) $entry->remaining_quantity * (float) $entry->unit_price, 2),
                    'reason' => "Expired stock removed (batch {$entry->batch_number}, expired {$entry->expiry_date->format('d-m-Y')})",
                    'status' => 'approved', // system-generated, auto-approved
                ]);

                $entry->rawMaterial->decrement('current_stock', (float) $entry->remaining_quantity);
                $entry->update(['remaining_quantity' => 0]);

                $summary['expired']++;
            }

            if ($entries->count() + $expired->count() > 0) {
                $this->info("[{$tenant->name}] {$entries->count()} expiry alert(s), {$expired->count()} expired flagged.");
            }
        }

        $this->info('Total alerts: ' . $summary['alerts'] . ', expired flagged: ' . $summary['expired']);

        return self::SUCCESS;
    }
}
