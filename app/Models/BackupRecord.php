<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupRecord extends Model
{
    use HasUuids;

    protected $table = 'backup_records';

    public const TYPE_FULL = 'full';

    public const TYPE_DATABASE = 'database';

    public const TYPE_FILES = 'files';

    public const TYPE_MODULE = 'module';

    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_VERIFIED = 'verified';

    protected $fillable = [
        'tenant_id',
        'backup_type',
        'module_key',
        'reason',
        'file_path',
        'file_size_bytes',
        'checksum',
        'status',
        'verification_status',
        'started_at',
        'completed_at',
        'error_message',
        'is_automated',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'file_size_bytes' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'is_automated' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
