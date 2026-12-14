<?php

namespace App\Console\Commands;

use App\Models\HostelRepairRequest;
use App\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Module 9 (Hostel) — Repair request auto close।
 * Resolved হলে Student Confirm না করলে ৪৮ ঘণ্টা পরে Auto Close।
 */
class AutoCloseHostelRepairs extends Command
{
    protected $signature = 'hostel:auto-close-repairs';

    protected $description = 'Auto-close resolved repair requests unconfirmed for 48 hours';

    public function handle(): int
    {
        $closed = 0;

        foreach (Tenant::all() as $tenant) {
            $count = HostelRepairRequest::where('tenant_id', $tenant->id)
                ->where('status', HostelRepairRequest::STATUS_RESOLVED)
                ->where('student_confirmed', false)
                ->where('auto_close_at', '<=', now())
                ->update([
                    'status' => HostelRepairRequest::STATUS_CLOSED,
                    'auto_close_at' => null,
                ]);

            $closed += (int) $count;

            if ($count > 0) {
                $this->info("[{$tenant->name_en}] Auto-closed {$count} resolved repair requests (48h unconfirmed).");
            }
        }

        $this->info("Hostel repair auto-close done: {$closed} requests closed.");

        return self::SUCCESS;
    }
}
