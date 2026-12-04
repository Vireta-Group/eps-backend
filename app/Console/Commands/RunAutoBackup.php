<?php

namespace App\Console\Commands;

use App\Models\BackupRecord;
use App\Models\Tenant;
use App\Services\Settings\AuditService;
use App\Services\Settings\BackupService;
use Illuminate\Console\Command;

class RunAutoBackup extends Command
{
    protected $signature = 'settings:auto-backup
                            {--tenant-id= : Backup a single tenant only}
                            {--type=database : Backup type (full|database|files)}';

    protected $description = 'Run automated daily backups for active tenants (database dump via pg_dump)';

    public function handle(BackupService $backups, AuditService $audit): int
    {
        $tenantId = $this->option('tenant-id');
        $type = $this->option('type');

        if (! in_array($type, ['full', 'database', 'files'], true)) {
            $this->error('Invalid backup type. Use full, database or files.');

            return self::FAILURE;
        }

        $tenants = Tenant::where('status', 'active')
            ->when($tenantId, fn ($q) => $q->where('id', $tenantId))
            ->get();

        if ($tenants->isEmpty()) {
            $this->info('No active tenants to backup.');

            return self::SUCCESS;
        }

        $summary = ['tenants' => 0, 'completed' => 0, 'failed' => 0];

        foreach ($tenants as $tenant) {
            $summary['tenants']++;

            $record = $backups->createBackup(
                $tenant->id,
                $type === 'full' ? BackupRecord::TYPE_FULL : $type,
                $tenant->id,
                'Automated scheduled backup',
                null,
                true
            );

            if ($record->status === BackupRecord::STATUS_FAILED) {
                $summary['failed']++;
                $this->error("[{$tenant->name_en}] Backup failed: {$record->error_message}");
            } else {
                $summary['completed']++;
                $this->info("[{$tenant->name_en}] Backup completed ({$record->file_size_bytes} bytes).");
            }

            $audit->record(
                tenantId: $tenant->id,
                action: 'create',
                module: 'settings',
                entityType: 'BackupRecord',
                entityId: $record->id,
                newValues: [
                    'automated' => true,
                    'backup_type' => $record->backup_type,
                    'status' => $record->status,
                ],
                success: $record->status !== BackupRecord::STATUS_FAILED,
                errorMessage: $record->error_message,
            );
        }

        $this->newLine();
        $this->info("Done — {$summary['completed']}/{$summary['tenants']} backups completed, {$summary['failed']} failed.");

        return $summary['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
