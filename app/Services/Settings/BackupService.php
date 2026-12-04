<?php

namespace App\Services\Settings;

use App\Models\BackupRecord;
use App\Models\TenantSetting;
use Illuminate\Support\Facades\Process;

class BackupService
{
    /**
     * Run a backup: database dump via pg_dump (if the binary is available),
     * checksum the file, and record everything.
     */
    public function createBackup(string $tenantId, string $type, string $userId, ?string $reason = null, ?string $moduleKey = null, bool $isAutomated = false): BackupRecord
    {
        $record = BackupRecord::create([
            'tenant_id' => $tenantId,
            'backup_type' => $type,
            'module_key' => $moduleKey,
            'reason' => $reason,
            'status' => BackupRecord::STATUS_RUNNING,
            'started_at' => now(),
            'is_automated' => $isAutomated,
            'created_by' => $userId,
        ]);

        try {
            if ($type === BackupRecord::TYPE_FILES) {
                $this->backupFiles($record);
            } else {
                $this->backupDatabase($record);
            }

            $record->update([
                'status' => BackupRecord::STATUS_COMPLETED,
                'completed_at' => now(),
                'checksum' => $record->file_path && file_exists($record->file_path)
                    ? hash_file('sha256', $record->file_path)
                    : null,
                'file_size_bytes' => $record->file_path && file_exists($record->file_path)
                    ? filesize($record->file_path)
                    : 0,
            ]);
        } catch (\Throwable $e) {
            $record->update([
                'status' => BackupRecord::STATUS_FAILED,
                'completed_at' => now(),
                'error_message' => $e->getMessage(),
            ]);
        }

        return $record->fresh();
    }

    /**
     * Verify a backup checksum.
     */
    public function verify(BackupRecord $record): BackupRecord
    {
        if (! $record->file_path || ! file_exists($record->file_path)) {
            $record->update(['verification_status' => 'failed', 'error_message' => 'Backup file not found.']);

            return $record->fresh();
        }

        $actual = hash_file('sha256', $record->file_path);
        $verified = $actual === $record->checksum;

        $record->update([
            'status' => $verified ? BackupRecord::STATUS_VERIFIED : $record->status,
            'verification_status' => $verified ? 'verified' : 'failed',
            'error_message' => $verified ? null : 'Checksum mismatch — backup file may be corrupted.',
        ]);

        return $record->fresh();
    }

    /**
     * Retention cleanup per settings (daily 30d, weekly 12w, monthly 12m, annual 7y).
     * Cleanup log is written to the audit trail by the caller.
     */
    public function applyRetention(string $tenantId): array
    {
        $settings = $this->backupSettings($tenantId);

        $deleted = 0;

        $cutoff = now()->copy();

        $retentionMap = [
            'daily' => (int) ($settings['retention']['daily_days'] ?? 30),
            'weekly' => (int) ($settings['retention']['weekly_weeks'] ?? 12) * 7,
            'monthly' => (int) ($settings['retention']['monthly_months'] ?? 12) * 30,
        ];

        $records = BackupRecord::where('tenant_id', $tenantId)
            ->whereIn('status', [BackupRecord::STATUS_COMPLETED, BackupRecord::STATUS_VERIFIED])
            ->where('is_automated', true)
            ->get();

        foreach ($records as $record) {
            $ageDays = $record->created_at->diffInDays($cutoff);

            $category = match (true) {
                $ageDays <= 1 => 'daily',
                $ageDays <= 7 => 'weekly',
                $ageDays <= 31 => 'monthly',
                default => null, // annual/manual keep per policy (7y) — no auto delete here
            };

            if ($category && $ageDays > $retentionMap[$category]) {
                if ($record->file_path && file_exists($record->file_path)) {
                    @unlink($record->file_path);
                }

                $record->delete();
                $deleted++;
            }
        }

        return ['deleted' => $deleted, 'checked' => $records->count()];
    }

    protected function backupDatabase(BackupRecord $record): void
    {
        $directory = storage_path('app/backups/'.$record->tenant_id.'/'.now()->format('Y/m'));
        @mkdir($directory, 0775, true);

        $record->update(['file_path' => $directory.'/db-'.now()->format('Ymd-His').'.sql.gz']);

        $connection = config('database.connections.'.config('database.default'));

        $command = sprintf(
            'PGPASSWORD=%s pg_dump -h %s -p %s -U %s -d %s -Z 6 -f %s',
            escapeshellarg($connection['password'] ?? ''),
            escapeshellarg($connection['host'] ?? '127.0.0.1'),
            escapeshellarg((string) ($connection['port'] ?? 5432)),
            escapeshellarg($connection['username'] ?? ''),
            escapeshellarg($connection['database'] ?? ''),
            escapeshellarg($record->file_path)
        );

        $result = Process::timeout(600)->run($command);

        if (! $result->successful() || ! file_exists($record->file_path) || filesize($record->file_path) === 0) {
            throw new \RuntimeException('pg_dump failed: '.trim($result->errorOutput() ?: 'pg_dump binary may not be available on this host.'));
        }
    }

    protected function backupFiles(BackupRecord $record): void
    {
        $directory = storage_path('app/backups/'.$record->tenant_id.'/'.now()->format('Y/m'));
        @mkdir($directory, 0775, true);

        $record->update(['file_path' => $directory.'/files-'.now()->format('Ymd-His').'.zip']);

        $source = storage_path('app/public');

        $result = Process::timeout(600)->run(sprintf(
            '%s -r %s %s',
            PHP_OS_FAMILY === 'Windows' ? 'tar -a -c -f' : 'zip -r',
            escapeshellarg(str_replace('.zip', PHP_OS_FAMILY === 'Windows' ? '.zip' : '.zip', $record->file_path)),
            escapeshellarg($source)
        ));

        if (! $result->successful() || ! file_exists($record->file_path)) {
            throw new \RuntimeException('File backup failed: '.trim($result->errorOutput()));
        }
    }

    public function backupSettings(string $tenantId): array
    {
        $row = TenantSetting::where('tenant_id', $tenantId)
            ->where('group_key', 'backup')
            ->first();

        return (array) ($row?->settings ?? []);
    }
}
