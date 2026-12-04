<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiKey extends Model
{
    use HasUuids;

    protected $table = 'api_keys';

    public const TYPE_READ_ONLY = 'read_only';

    public const TYPE_READ_WRITE = 'read_write';

    public const TYPE_ADMIN = 'admin';

    public const TYPE_WEBHOOK = 'webhook';

    protected $fillable = [
        'tenant_id',
        'name',
        'key_hash',
        'key_prefix',
        'key_type',
        'allowed_modules',
        'allowed_ips',
        'rate_limit_per_min',
        'last_used_at',
        'usage_count',
        'expires_at',
        'revoked_at',
        'revoke_reason',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'key_hash',
        'is_demo',
        'deleted_at',
        'deleted_by',
        'delete_reason',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'allowed_modules' => 'array',
            'allowed_ips' => 'array',
            'rate_limit_per_min' => 'integer',
            'last_used_at' => 'datetime',
            'usage_count' => 'integer',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
