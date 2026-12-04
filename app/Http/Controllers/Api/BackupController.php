<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BackupRecord;
use App\Services\Settings\BackupService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;

#[Group('System Settings', weight: 86)]
class BackupController extends Controller
{
    public function __construct(private readonly BackupService $backups) {}

    // ── ৭. Backup & Restore ───────────────────────────────────────────

    /**
     * Backup schedule ও retention settings (tenant_settings group 'backup')।
     */
    public function showSettings(Request $request): JsonResponse
    {
        $settings = $this->backups->backupSettings($request->user()->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $settings ?: [
                'schedule' => [
                    'full_backup' => ['frequency' => 'weekly', 'day' => 'sunday', 'time' => '01:00'],
                    'database_backup' => ['frequency' => 'daily', 'time' => '02:00'],
                ],
                'notify' => ['success_email' => false, 'failure_alert' => true, 'weekly_summary' => true],
                'retention' => [
                    'daily_days' => 30,
                    'weekly_weeks' => 12,
                    'monthly_months' => 12,
                    'annual_years' => 7, // Legal hold — auto delete হয় না
                    'manual' => 'permanent',
                ],
                'storage' => ['driver' => 'local', 'path' => 'storage/app/backups'],
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'schedule' => ['sometimes', 'array'],
            'schedule.full_backup.frequency' => ['sometimes', 'string', 'in:weekly,daily,monthly'],
            'schedule.full_backup.day' => ['sometimes', 'string', 'in:sunday,monday,tuesday,wednesday,thursday,friday,saturday'],
            'schedule.full_backup.time' => ['sometimes', 'date_format:H:i'],
            'schedule.database_backup.frequency' => ['sometimes', 'string', 'in:hourly,daily,weekly'],
            'schedule.database_backup.time' => ['sometimes', 'date_format:H:i'],
            'notify' => ['sometimes', 'array'],
            'notify.success_email' => ['sometimes', 'boolean'],
            'notify.failure_alert' => ['sometimes', 'boolean'],
            'notify.weekly_summary' => ['sometimes', 'boolean'],
            'retention' => ['sometimes', 'array'],
            'retention.daily_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'retention.weekly_weeks' => ['sometimes', 'integer', 'min:1', 'max:104'],
            'retention.monthly_months' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'retention.annual_years' => ['sometimes', 'integer', 'min:1', 'max:30'],
        ]);

        $row = \App\Models\TenantSetting::firstOrNew(['tenant_id' => $tenant->id, 'group_key' => 'backup']);
        $old = $row->exists ? $row->settings : null;
        $row->settings = array_merge((array) ($row->settings ?? []), $validated);
        $row->save();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'BackupSettings', entityId: $row->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $row->settings]);
    }

    /**
     * Manual / On-demand Backup — Backup Reason Enter করতে হবে।
     */
    public function store(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'backup_type' => ['required', 'string', 'in:full,database,files,module'],
            'module_key' => ['required_if:backup_type,module', 'nullable', 'string', 'max:100'],
            'reason' => ['required', 'string', 'max:255'], // Backup Reason
        ]);

        $record = $this->backups->createBackup(
            $tenant->id,
            $validated['backup_type'],
            $request->user()->id,
            $validated['reason'],
            $validated['module_key'] ?? null,
            false
        );

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'settings', entityType: 'BackupRecord', entityId: $record->id,
            newValues: [
                'backup_type' => $record->backup_type,
                'reason' => $record->reason,
                'status' => $record->status,
                'error' => $record->error_message,
            ],
            success: $record->status !== BackupRecord::STATUS_FAILED,
            errorMessage: $record->error_message,
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => $record->status === BackupRecord::STATUS_FAILED ? 'error' : 'success',
            'message' => $record->status === BackupRecord::STATUS_FAILED
                ? 'Backup failed: '.$record->error_message
                : 'Backup completed.',
            'data' => $record,
        ], $record->status === BackupRecord::STATUS_FAILED ? 500 : 201);
    }

    public function index(Request $request): JsonResponse
    {
        $query = BackupRecord::where('tenant_id', $request->user()->tenant_id);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('type')) {
            $query->where('backup_type', $request->string('type'));
        }

        $backups = $query->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 25));

        return response()->json(['status' => 'success', 'data' => $backups]);
    }

    public function show(Request $request, BackupRecord $backup): JsonResponse
    {
        if ($backup->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        return response()->json(['status' => 'success', 'data' => $backup]);
    }

    /**
     * Backup download।
     */
    public function download(Request $request, BackupRecord $backup)
    {
        if ($backup->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        if (! $backup->file_path || ! file_exists($backup->file_path)) {
            return response()->json(['status' => 'error', 'message' => 'Backup file not found.'], 404);
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $backup->tenant_id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'export', module: 'settings', entityType: 'BackupRecord', entityId: $backup->id,
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->download($backup->file_path);
    }

    /**
     * Backup Verification — checksum verify (Auto-verify)।
     */
    public function verify(Request $request, BackupRecord $backup): JsonResponse
    {
        if ($backup->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        $record = $this->backups->verify($backup);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $backup->tenant_id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'BackupRecord', entityId: $record->id,
            newValues: ['verification_status' => $record->verification_status],
            success: $record->verification_status === 'verified',
            errorMessage: $record->error_message,
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => $record->verification_status === 'verified' ? 'success' : 'error',
            'message' => $record->error_message ?? 'Backup verified — checksum intact.',
            'data' => $record,
        ]);
    }

    /**
     * Restore Process — DANGER: Double Confirmation Required।
     * Type "RESTORE" to confirm। Restore সব সময় audit log এ রেকর্ড হয় (Restore Log)।
     */
    public function restore(Request $request, BackupRecord $backup): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($backup->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'confirm' => ['required', 'string', 'in:RESTORE'], // Type "RESTORE" to confirm
            'acknowledge_data_loss' => ['required', 'boolean', 'accepted'],
        ]);

        if (! $backup->file_path || ! file_exists($backup->file_path)) {
            return response()->json(['status' => 'error', 'message' => 'Backup file not found.'], 404);
        }

        if ($backup->verification_status !== 'verified') {
            // Auto-verify আগে চালানো হয়
            $backup = $this->backups->verify($backup);

            if ($backup->verification_status !== 'verified') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Backup checksum verification failed — restore aborted.',
                ], 422);
            }
        }

        $startedAt = microtime(true);

        $connection = config('database.connections.'.config('database.default'));

        // gunzip -c dump | psql — full database restore
        $result = Process::timeout(600)->run(sprintf(
            'gunzip -c %s | PGPASSWORD=%s psql -h %s -p %s -U %s -d %s',
            escapeshellarg($backup->file_path),
            escapeshellarg($connection['password'] ?? ''),
            escapeshellarg($connection['host'] ?? '127.0.0.1'),
            escapeshellarg((string) ($connection['port'] ?? 5432)),
            escapeshellarg($connection['username'] ?? ''),
            escapeshellarg($connection['database'] ?? '')
        ));

        $success = $result->successful();
        $durationSeconds = round(microtime(true) - $startedAt, 2);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'BackupRestore', entityId: $backup->id,
            newValues: [
                'backup_point' => $backup->file_path,
                'restore_type' => 'full_database',
                'duration_seconds' => $durationSeconds,
            ],
            success: $success,
            errorMessage: $success ? null : 'Restore failed: '.mb_substr($result->errorOutput(), 0, 500),
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => $success ? 'success' : 'error',
            'message' => $success
                ? 'Restore completed in '.$durationSeconds.'s.'
                : 'Restore failed: '.mb_substr($result->errorOutput(), 0, 300),
        ], $success ? 200 : 500);
    }

    /**
     * Retention Policy cleanup — স্বয়ংক্রিয় ভাবে schedule থেকেও চলে।
     */
    public function runRetention(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $result = $this->backups->applyRetention($tenant->id);

        // Cleanup Log রেকর্ড থাকবে
        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'delete', module: 'settings', entityType: 'BackupRetention',
            newValues: $result, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }
}
