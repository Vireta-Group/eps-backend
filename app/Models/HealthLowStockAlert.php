<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthLowStockAlert extends Model
{
    use HasFactory, HasUuids;

    public const ALERT_LEVELS = [
        'yellow' => 'Yellow Alert (30% remaining)',
        'orange' => 'Orange Alert (minimum level reached)',
        'red' => 'Red Alert (critical low)',
    ];

    public const STATUSES = [
        'active' => 'Active',
        'resolved' => 'Resolved',
    ];

    protected $fillable = [
        'tenant_id',
        'medicine_id',
        'alert_level',
        'current_stock',
        'min_stock_level',
        'percent_remaining',
        'status',
        'notification_result',
        'notified_at',
        'resolved_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'current_stock' => 'decimal:2',
            'min_stock_level' => 'decimal:2',
            'percent_remaining' => 'decimal:2',
            'notification_result' => 'array',
            'notified_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function medicine(): BelongsTo
    {
        return $this->belongsTo(HealthMedicine::class, 'medicine_id');
    }
}
