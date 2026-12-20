<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\CanteenPriceController;
use App\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Module 10 (Canteen) — Effective Date এ approved price change auto-apply।
 *
 * Doc (Section 1 — Price Management):
 * "Confirm করলে Effective Date এ Auto-apply হবে।"
 */
class ApplyCanteenPriceChanges extends Command
{
    protected $signature = 'canteen:apply-price-changes';

    protected $description = 'Canteen price changes: auto-apply approved changes on their effective date';

    public function handle(): int
    {
        $totalApplied = 0;

        foreach (Tenant::all() as $tenant) {
            $applied = CanteenPriceController::applyEffectiveChanges($tenant->id);

            if ($applied > 0) {
                $totalApplied += $applied;
                $this->info("[{$tenant->name}] {$applied} price change(s) applied.");
            }
        }

        $this->info("Total applied: {$totalApplied}");

        return self::SUCCESS;
    }
}
