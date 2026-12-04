<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserSession extends Model
{
    use HasUuids;

    protected $table = 'sessions';

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'token_hash',
        'device_name',
        'device_type',
        'browser',
        'ip_address',
        'user_agent',
        'location_city',
        'location_country',
        'last_active_at',
        'expires_at',
        'revoked_at',
        'revoke_reason',
        'is_remembered',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'last_active_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'is_remembered' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
