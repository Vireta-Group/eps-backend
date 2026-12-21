<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingAuditorActivityLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_auditor_activity_logs';

    protected $fillable = [
        'tenant_id',
        'auditor_access_id',
        'user_id',
        'action',
        'method',
        'path',
        'entity_type',
        'entity_id',
        'ip_address',
        'user_agent',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function access(): BelongsTo
    {
        return $this->belongsTo(AccountingAuditorAccess::class, 'auditor_access_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
