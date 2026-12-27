<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tamper-proof, append-only audit log (UPDATE/DELETE blocked by DB trigger).
 * Hash chain: each entry hashes its content together with the previous entry hash.
 */
class AuditLog extends Model
{
    use HasUuids;

    protected $table = 'audit_logs';

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'user_id',
        'user_type',
        'session_id',
        'action',
        'module',
        'entity_type',
        'entity_id',
        'old_values',
        'new_values',
        'changed_fields',
        'ip_address',
        'user_agent',
        'request_id',
        'success',
        'error_message',
        'previous_hash',
        'entry_hash',
        'is_demo',
    ];

    protected $hidden = [
        'is_demo',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \RuntimeException('Audit log entries are append-only and cannot be modified.');
        });

        static::deleting(function (): void {
            throw new \RuntimeException('Audit log entries are append-only and cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'changed_fields' => 'array',
            'success' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }
}
