<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\CanteenWalletController;
use App\Models\CanteenWallet;
use App\Models\CanteenWalletLimit;
use App\Models\Tenant;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Console\Command;

/**
 * Module 10 (Canteen §2) — Low Balance Alert frequency "Daily":
 * "Daily (Balance কম থাকলে সকালে)" — সকালে সব low/zero balance wallet এ alert।
 */
class CanteenCheckLowBalance extends Command
{
    protected $signature = 'canteen:check-low-balance';

    protected $description = 'Canteen wallets: morning low/zero balance alert sweep (daily frequency)';

    public function handle(NotificationEngine $notifications): int
    {
        $totalAlerts = 0;

        foreach (Tenant::all() as $tenant) {
            $settings = CanteenWalletController::tenantSettings($tenant->id);
            $defaultThreshold = (float) ($settings->low_balance_threshold ?? 100);

            // Zero balance wallets — Special Alert
            $zeroWallets = CanteenWallet::where('tenant_id', $tenant->id)
                ->where('status', CanteenWallet::STATUS_ACTIVE)
                ->where('balance', '<=', 0)
                ->with('student:id,name_bn,name_en')
                ->get();

            foreach ($zeroWallets as $wallet) {
                $notifications->trigger($tenant->id, 'canteen.wallet.zero_balance', [
                    'student_name' => $wallet->holder_name,
                    'balance' => number_format((float) $wallet->balance, 2),
                    'threshold' => number_format($defaultThreshold, 2),
                ], $wallet->student_id ? ['student_ids' => [$wallet->student_id]] : []);

                $totalAlerts++;
            }

            // Low balance (0 < balance <= threshold, parent custom threshold apply)
            $lowWallets = CanteenWallet::where('tenant_id', $tenant->id)
                ->where('status', CanteenWallet::STATUS_ACTIVE)
                ->where('balance', '>', 0)
                ->where('balance', '<=', $defaultThreshold)
                ->with('student:id,name_bn,name_en')
                ->get();

            foreach ($lowWallets as $wallet) {
                $limits = CanteenWalletLimit::where('wallet_id', $wallet->id)->first();
                $threshold = (float) ($limits?->low_balance_threshold ?? $defaultThreshold);

                if ((float) $wallet->balance > $threshold) {
                    continue; // parent custom threshold এর নিচে নয়
                }

                $notifications->trigger($tenant->id, 'canteen.wallet.low_balance', [
                    'student_name' => $wallet->holder_name,
                    'balance' => number_format((float) $wallet->balance, 2),
                    'threshold' => number_format($threshold, 2),
                ], $wallet->student_id ? ['student_ids' => [$wallet->student_id]] : []);

                $totalAlerts++;
            }

            if ($zeroWallets->count() + $lowWallets->count() > 0) {
                $this->info("[{$tenant->name}] " . ($zeroWallets->count() + $lowWallets->count()) . ' low/zero balance wallet(s).');
            }
        }

        $this->info("Total alerts: {$totalAlerts}");

        return self::SUCCESS;
    }
}
