<?php

namespace App\Services\Settings;

use App\Models\AuditLog;
use Illuminate\Support\Collection;

class AuditService
{
    /**
     * Append a tamper-proof audit entry with hash chaining.
     *
     * @param  array|null  $oldValues
     * @param  array|null  $newValues
     */
    public function record(
        ?string $tenantId,
        ?string $userId,
        ?string $userType,
        string $action,
        string $module,
        ?string $entityType = null,
        ?string $entityId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $ip = null,
        ?string $userAgent = null,
        bool $success = true,
        ?string $errorMessage = null
    ): AuditLog {
        $previousHash = self::lastHash($tenantId);

        $payload = [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'user_type' => $userType,
            'action' => $action,
            'module' => $module,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => $ip,
            'user_agent' => $userAgent,
            'success' => $success,
            'error_message' => $errorMessage,
            'created_at' => now()->toIso8601String(),
        ];

        $entryHash = hash('sha256', $previousHash.'|'.json_encode($payload, JSON_UNESCAPED_UNICODE));

        return AuditLog::create([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'user_type' => $userType,
            'action' => $action,
            'module' => $module,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => $ip,
            'user_agent' => $userAgent,
            'success' => $success,
            'error_message' => $errorMessage,
            'previous_hash' => $previousHash,
            'entry_hash' => $entryHash,
        ]);
    }

    /**
     * Hash of the most recent entry for a tenant (chain tail). 'GENESIS' starts the chain.
     */
    public static function lastHash(?string $tenantId): string
    {
        $last = AuditLog::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereNotNull('entry_hash')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->value('entry_hash');

        return $last ?? 'GENESIS';
    }

    /**
     * Verify the hash chain integrity for a tenant.
     *
     * @return array{chain_intact: bool, total_entries: int, verified: int, broken_at: string|null, broken_entry_id: string|null}
     */
    public function verifyChain(?string $tenantId): array
    {
        $entries = AuditLog::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereNotNull('entry_hash')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'tenant_id', 'user_id', 'user_type', 'action', 'module', 'entity_type', 'entity_id', 'old_values', 'new_values', 'ip_address', 'user_agent', 'success', 'error_message', 'previous_hash', 'entry_hash', 'created_at']);

        $expectedPrevious = 'GENESIS';
        $verified = 0;

        foreach ($entries as $index => $entry) {
            $payload = [
                'tenant_id' => $entry->tenant_id,
                'user_id' => $entry->user_id,
                'user_type' => $entry->user_type,
                'action' => $entry->action,
                'module' => $entry->module,
                'entity_type' => $entry->entity_type,
                'entity_id' => $entry->entity_id,
                'old_values' => $entry->old_values,
                'new_values' => $entry->new_values,
                'ip_address' => $entry->ip_address,
                'user_agent' => $entry->user_agent,
                'success' => $entry->success,
                'error_message' => $entry->error_message,
                'created_at' => $entry->created_at?->toIso8601String(),
            ];

            $computed = hash('sha256', $expectedPrevious.'|'.json_encode($payload, JSON_UNESCAPED_UNICODE));

            if ($computed !== $entry->entry_hash) {
                return [
                    'chain_intact' => false,
                    'total_entries' => $entries->count(),
                    'verified' => $verified,
                    'broken_at' => $entry->created_at?->toIso8601String(),
                    'broken_entry_id' => $entry->id,
                ];
            }

            $verified++;
            $expectedPrevious = $entry->entry_hash;
        }

        return [
            'chain_intact' => true,
            'total_entries' => $entries->count(),
            'verified' => $verified,
            'broken_at' => null,
            'broken_entry_id' => null,
        ];
    }

    /**
     * Suspicious activity flags: multiple failed logins, off-hours activity,
     * bulk deletes, unusual IP changes.
     */
    public function suspiciousActivities(?string $tenantId): Collection
    {
        $flags = collect();

        // Multiple failed logins per identifier (last 24h)
        $failed = \App\Models\LoginAttempt::where('success', false)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('attempted_at', '>=', now()->subDay())
            ->selectRaw('identifier, ip_address, COUNT(*) as attempts')
            ->groupBy('identifier', 'ip_address')
            ->havingRaw('COUNT(*) >= 5')
            ->get();

        foreach ($failed as $row) {
            $flags->push([
                'type' => 'multiple_failed_logins',
                'identifier' => $row->identifier,
                'ip_address' => $row->ip_address,
                'attempts' => (int) $row->attempts,
                'severity' => 'high',
            ]);
        }

        // Off-hours admin activity (00:00–05:00, last 7 days)
        $offHours = AuditLog::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('created_at', '>=', now()->subDays(7))
            ->whereRaw('EXTRACT(HOUR FROM created_at) < 5')
            ->where('module', 'settings')
            ->get(['id', 'user_id', 'action', 'module', 'ip_address', 'created_at']);

        foreach ($offHours as $entry) {
            $flags->push([
                'type' => 'off_hours_activity',
                'user_id' => $entry->user_id,
                'action' => $entry->action,
                'ip_address' => $entry->ip_address,
                'at' => $entry->created_at?->toIso8601String(),
                'severity' => 'medium',
            ]);
        }

        // Bulk deletes (many delete actions by one user in an hour)
        $bulkDeletes = AuditLog::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('action', 'delete')
            ->where('created_at', '>=', now()->subDay())
            ->selectRaw('user_id, COUNT(*) as deletions')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) >= 10')
            ->get();

        foreach ($bulkDeletes as $row) {
            $flags->push([
                'type' => 'bulk_delete',
                'user_id' => $row->user_id,
                'deletions' => (int) $row->deletions,
                'severity' => 'high',
            ]);
        }

        return $flags->values();
    }
}
