<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoginAttempt extends Model
{
    use HasUuids;

    protected $table = 'login_attempts';

    public const UPDATED_AT = null;

    protected $fillable = [
        'identifier',
        'tenant_id',
        'ip_address',
        'user_agent',
        'success',
        'failure_reason',
        'attempted_at',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'success' => 'boolean',
            'attempted_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
