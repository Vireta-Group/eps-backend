<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_settings';

    public const DEFAULTS = [
        'storage_total_gb' => 1000,
        'storage_used_gb' => 0,
        'retention_days' => 30,
        'low_storage_threshold_percent' => 80,
        'storage_full_action' => 'alert',
        'cloud_enabled' => false,
        'heartbeat_timeout_minutes' => 5,
        'auto_quality_detection' => false,
        'offline_alert_enabled' => true,
        'default_quality' => 'high',
        'default_fps' => 15,
        'default_compression' => 'h264',
        'night_vision_auto' => true,
    ];

    public const STORAGE_FULL_ACTIONS = ['alert', 'delete_oldest'];

    public const QUALITIES = ['high', 'medium', 'low'];

    public const FPS_OPTIONS = [15, 30];

    public const COMPRESSIONS = ['h264', 'h265'];

    protected $fillable = [
        'tenant_id',
        'storage_total_gb',
        'storage_used_gb',
        'retention_days',
        'low_storage_threshold_percent',
        'storage_full_action',
        'cloud_enabled',
        'cloud_storage_total_gb',
        'cloud_storage_used_gb',
        'heartbeat_timeout_minutes',
        'auto_quality_detection',
        'offline_alert_enabled',
        'default_quality',
        'default_fps',
        'default_compression',
        'night_vision_auto',
        'low_storage_alerted_at',
        'storage_full_alerted_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'storage_total_gb' => 'decimal:4',
            'storage_used_gb' => 'decimal:4',
            'retention_days' => 'integer',
            'low_storage_threshold_percent' => 'integer',
            'cloud_enabled' => 'boolean',
            'cloud_storage_total_gb' => 'decimal:4',
            'cloud_storage_used_gb' => 'decimal:4',
            'heartbeat_timeout_minutes' => 'integer',
            'auto_quality_detection' => 'boolean',
            'offline_alert_enabled' => 'boolean',
            'default_fps' => 'integer',
            'night_vision_auto' => 'boolean',
            'low_storage_alerted_at' => 'datetime',
            'storage_full_alerted_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
