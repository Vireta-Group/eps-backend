<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingAuditorAccess extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_auditor_accesses';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_REVOKED, self::STATUS_EXPIRED];

    protected $fillable = [
        'tenant_id',
        'access_code',
        'auditor_name',
        'organization',
        'email',
        'phone',
        'user_id',
        'access_start',
        'access_end',
        'status',
        'read_only',
        'last_access_at',
        'revoked_at',
        'revoked_by',
        'revoke_reason',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'access_start' => 'date:Y-m-d',
            'access_end' => 'date:Y-m-d',
            'read_only' => 'boolean',
            'last_access_at' => 'datetime',
            'revoked_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(AccountingAuditorActivityLog::class, 'auditor_access_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(AccountingAuditNote::class, 'auditor_access_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
