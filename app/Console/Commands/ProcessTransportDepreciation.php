<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\TransportExpense;
use App\Models\VehicleDepreciationSetting;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Module 8 (Transport) — monthly depreciation expense (নিজস্ব vehicle)।
 * "Annual Depreciation Calculate হবে (Straight Line বা Reducing Balance) —
 *  Monthly Depreciation Expense এ Record হবে — Net Book Value Track হবে"
 */
class ProcessTransportDepreciation extends Command
{
    protected $signature = 'transport:process-depreciation {--force : Run even if already depreciated this month}';

    protected $description = 'Monthly vehicle depreciation expense entries (straight line / reducing balance)';

    public function handle(): int
    {
        $currentMonth = Carbon::today()->format('Y-m');
        $summary = ['vehicles' => 0, 'total' => 0.0];

        foreach (Tenant::all() as $tenant) {
            $settings = VehicleDepreciationSetting::where('tenant_id', $tenant->id)
                ->with('vehicle:id,vehicle_name,registration_number,purchase_price,current_market_value')
                ->get();

            foreach ($settings as $setting) {
                // এই মাসে already depreciated হলে skip
                if (! $this->option('force') && $setting->last_depreciated_month === $currentMonth) {
                    continue;
                }

                $vehicle = $setting->vehicle;

                if (! $vehicle) {
                    continue;
                }

                $monthly = $this->monthlyDepreciation($setting, (float) $vehicle->purchase_price);

                if ($monthly <= 0) {
                    continue;
                }

                // এই মাসের entry আগে থেকে থাকলে আর নতুন নয়
                $exists = TransportExpense::where('tenant_id', $tenant->id)
                    ->where('source', 'auto_depreciation')
                    ->where('source_reference_id', $setting->id)
                    ->whereYear('expense_date', Carbon::today()->year)
                    ->whereMonth('expense_date', Carbon::today()->month)
                    ->exists();

                if ($exists) {
                    $setting->update(['last_depreciated_month' => $currentMonth]);
                    continue;
                }

                TransportExpense::create([
                    'tenant_id' => $tenant->id,
                    'expense_type' => 'depreciation',
                    'vehicle_id' => $vehicle->id,
                    'expense_date' => Carbon::today()->endOfMonth()->toDateString(),
                    'amount' => round($monthly, 2),
                    'description' => "Depreciation ({$setting->method}) — {$vehicle->vehicle_name}",
                    'source' => 'auto_depreciation',
                    'source_reference_id' => $setting->id,
                ]);

                // Net Book Value track (current_market_value = book value proxy)
                $newValue = max((float) $vehicle->current_market_value - $monthly, (float) $setting->salvage_value);
                $vehicle->update(['current_market_value' => round($newValue, 2)]);

                $setting->update(['last_depreciated_month' => $currentMonth]);

                $summary['vehicles']++;
                $summary['total'] += $monthly;

                $this->info("[{$tenant->name_en}] Depreciation {$vehicle->registration_number}: ৳" . number_format($monthly, 2));
            }
        }

        $this->info("Transport depreciation done: {$summary['vehicles']} vehicles, ৳" . number_format($summary['total'], 2) . ' total.');

        return self::SUCCESS;
    }

    /** Straight Line: (cost - salvage) ÷ years ÷ ১২। Reducing Balance: book value × rate% ÷ ১২। */
    private function monthlyDepreciation(VehicleDepreciationSetting $setting, float $cost): float
    {
        if ($setting->method === VehicleDepreciationSetting::METHOD_REDUCING_BALANCE && $setting->depreciation_rate) {
            return $cost * ((float) $setting->depreciation_rate / 100) / 12;
        }

        $depreciable = $cost - (float) $setting->salvage_value;

        if ($depreciable <= 0 || $setting->useful_life_years < 1) {
            return 0.0;
        }

        return $depreciable / $setting->useful_life_years / 12;
    }
}
