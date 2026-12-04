<?php

namespace App\Console\Commands;

use App\Services\Settings\AuditService;
use App\Services\Settings\BackupService;
use App\Models\Tenant;
use Illuminate\Console\Command;

class RunBackupRetention extends Command
{
    protected $signature = 'settings:backup-retention {--tenant-id= : Apply retention for a single tenant only}';

    protected $description = 'Apply backup retention policy (daily 30d / weekly 12w / monthly 12m) — auto cleanup with log';

    public function handle(BackupService $backups, AuditService $audit): int
    {
        $tenantId = $this->option('tenant-id');

        $tenants = Tenant::where('status', 'active')
            ->when($tenantId, fn ($q) => $q->where('id', $tenantId))
            ->get();

        $totalDeleted = 0;
        $tenantsProcessed = 0;

        foreach ($tenants as $tenant) {
            $result = $backups->applyRetention($tenant->id);

            // Cleanup Log রেকর্ড থাকবে (auto delete audit trail)
            $audit->record(
                tenantId: $tenant->id,
                action: 'delete',
                module: 'settings',
                entityType: 'BackupRetention',
                newValues: $result,
            );

            $totalDeleted += $result['deleted'];
            $tenantsProcessed++;

            $this->info("[{$tenant->name_en}] Retention applied — {$result['deleted']} deleted of {$result['checked']} checked.");
        }

        $this->info("Done — {$tenantsProcessed} tenants processed, {$totalDeleted} expired backups deleted.");

        return self::SUCCESS;
    }
}
