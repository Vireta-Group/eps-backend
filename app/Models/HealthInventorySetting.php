<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthInventorySetting extends Model
{
    use HasFactory, HasUuids;

    public const ROTATION_METHODS = [
        'fefo' => 'First Expiry First Out (FEFO)',
        'fifo' => 'First In First Out (FIFO)',
    ];

    public const DEFAULT_EXPIRY_ALERT_DAYS = [
        'first_warning' => 90,
        'second_warning' => 60,
        'critical' => 30,
        'urgent' => 15,
    ];

    protected $fillable = [
        'tenant_id',
        'stock_entry_approval_threshold',
        'rotation_method',
        'expiry_alert_days',
        'low_stock_yellow_percent',
        'low_stock_red_percent',
        'dead_stock_days',
        'high_consumption_multiplier',
        'auto_flag_expired',
        'notify_roles',
        'weekly_summary_day',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'stock_entry_approval_threshold' => 'decimal:2',
            'expiry_alert_days' => 'array',
            'low_stock_yellow_percent' => 'decimal:2',
            'low_stock_red_percent' => 'decimal:2',
            'dead_stock_days' => 'integer',
            'high_consumption_multiplier' => 'decimal:2',
            'auto_flag_expired' => 'boolean',
            'notify_roles' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
