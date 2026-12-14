<?php

namespace App\Console\Commands;

use App\Models\HostelOutPass;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Console\Command;

/**
 * Module 9 (Hostel) — Out Pass expiry escalation।
 * Return Time এর ৩০ মিনিট পরে Reminder, ১ ঘণ্টা পরে Alert
 * (Parent ও Warden), ২ ঘণ্টা পরে Critical Alert (Admin ও Parents)।
 */
class CheckHostelOutPasses extends Command
{
    protected $signature = 'hostel:check-out-passes';

    protected $description = 'Out pass late-return escalation (30min reminder / 1hr alert / 2hr critical)';

    public function handle(NotificationEngine $notifications): int
    {
        $summary = ['escalated' => 0, 'expired' => 0];

        foreach (Tenant::all() as $tenant) {
            // যাদের এখনো ফেরেনি (status=out + expected return পার হয়েছে)
            $overdue = HostelOutPass::where('tenant_id', $tenant->id)
                ->where('status', HostelOutPass::STATUS_OUT)
                ->where('expected_return_time', '<', now())
                ->with('student:id,name_bn,name_en')
                ->get();

            foreach ($overdue as $outPass) {
                $minutesLate = (int) ceil(now()->diffInMinutes($outPass->expected_return_time));

                // Escalation level: 1=30min, 2=1hr, 3=2hr
                $level = match (true) {
                    $minutesLate >= 120 => 3,
                    $minutesLate >= 60 => 2,
                    $minutesLate >= 30 => 1,
                    default => 0,
                };

                if ($level === 0 || $level <= $outPass->escalation_level) {
                    continue;
                }

                $outPass->update(['escalation_level' => $level]);

                $studentName = $outPass->student?->name_bn ?? $outPass->student?->name_en;

                $variables = [
                    'student_name' => $studentName,
                    'pass_code' => $outPass->pass_code,
                    'destination' => $outPass->destination,
                    'minutes_late' => (string) $minutesLate,
                    'expected_return' => $outPass->expected_return_time->format('H:i'),
                ];

                // Parent + Warden কে notification
                $notifications->trigger($tenant->id, 'hostel.outpass.overdue', $variables, ['student_ids' => [$outPass->student_id]]);

                // ১ ঘণ্টা+ হলে warden/admin কেও
                if ($level >= 2) {
                    $adminIds = User::where('tenant_id', $tenant->id)
                        ->where('user_status', 'active')
                        ->where(function ($q) {
                            $q->where('user_type', 'tenant_admin')
                                ->orWhereHas('roles', fn ($r) => $r->where('slug', 'warden'));
                        })
                        ->pluck('id')
                        ->all();

                    if ($adminIds !== []) {
                        $notifications->trigger($tenant->id, 'hostel.outpass.overdue', $variables, ['user_ids' => $adminIds]);
                    }
                }

                $summary['escalated']++;

                $label = match ($level) {
                    3 => 'CRITICAL (2hr+)',
                    2 => 'ALERT (1hr+)',
                    default => 'REMINDER (30min+)',
                };

                $this->info("[{$tenant->name_en}] Out pass {$outPass->pass_code} — {$label} {$minutesLate} min late.");
            }

            // খুব দেরি (৬ ঘণ্টা+) হলে expired mark — roll call এ absent হিসেবে ধরা হবে
            $expired = HostelOutPass::where('tenant_id', $tenant->id)
                ->where('status', HostelOutPass::STATUS_OUT)
                ->where('expected_return_time', '<', now()->subHours(6))
                ->update(['status' => HostelOutPass::STATUS_EXPIRED]);

            $summary['expired'] += (int) $expired;
        }

        $this->info("Hostel out-pass sweep done: {$summary['escalated']} escalations, {$summary['expired']} expired.");

        return self::SUCCESS;
    }
}
