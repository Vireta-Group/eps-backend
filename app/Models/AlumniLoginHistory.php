<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniLoginHistory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_login_histories';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUSES = [
        self::STATUS_SUCCESS => 'Success',
        self::STATUS_FAILED => 'Failed',
        self::STATUS_BLOCKED => 'Blocked',
    ];

    protected $fillable = [
        'tenant_id',
        'account_id',
        'alumni_id',
        'login_method',
        'status',
        'ip_address',
        'user_agent',
        'device',
        'location',
        'is_suspicious',
        'suspicious_reason',
        'logged_in_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_suspicious' => 'boolean',
            'logged_in_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'account_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }
}
