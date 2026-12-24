<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvPtzPatrol extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_ptz_patrols';

    protected $fillable = [
        'tenant_id',
        'camera_id',
        'name',
        'steps',
        'interval_seconds',
        'is_active',
        'last_started_at',
        'last_stopped_at',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'interval_seconds' => 'integer',
            'is_active' => 'boolean',
            'last_started_at' => 'datetime',
            'last_stopped_at' => 'datetime',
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
}
