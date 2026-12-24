<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvHealthCheck extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_health_checks';

    public const QUALITY_STATUSES = ['ok', 'blurry', 'black', 'no_signal', 'unknown'];

    protected $fillable = [
        'tenant_id',
        'camera_id',
        'status',
        'checked_at',
        'quality_status',
        'is_flagged',
        'is_blurry',
        'is_black',
        'battery_percent',
        'battery_status',
        'storage_status',
        'storage_used_percent',
        'latency_ms',
        'source',
        'notes',
        'raw_payload',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'checked_at' => 'datetime',
            'is_flagged' => 'boolean',
            'is_blurry' => 'boolean',
            'is_black' => 'boolean',
            'battery_percent' => 'integer',
            'storage_used_percent' => 'decimal:2',
            'latency_ms' => 'integer',
            'raw_payload' => 'array',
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
