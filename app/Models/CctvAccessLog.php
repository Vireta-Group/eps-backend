<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvAccessLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_access_logs';

    protected $fillable = [
        'tenant_id',
        'camera_id',
        'user_id',
        'user_name',
        'role_slug',
        'action',
        'permitted',
        'reason',
        'incident_id',
        'ip_address',
        'user_agent',
        'session_id',
        'accessed_at',
    ];

    protected function casts(): array
    {
        return [
            'permitted' => 'boolean',
            'accessed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function camera(): BelongsTo
    {
        return $this->belongsTo(CctvCamera::class, 'camera_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(SecurityIncident::class, 'incident_id');
    }
}
