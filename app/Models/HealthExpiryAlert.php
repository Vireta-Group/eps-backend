<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthExpiryAlert extends Model
{
    use HasFactory, HasUuids;

    public const ALERT_LEVELS = [
        'first_warning' => 'First Warning (90 days)',
        'second_warning' => 'Second Warning (60 days)',
        'critical' => 'Critical Alert (30 days)',
        'urgent' => 'Urgent Action Required (15 days)',
        'expired' => 'Expired',
    ];

    protected $fillable = [
        'tenant_id',
        'medicine_id',
        'batch_id',
        'alert_level',
        'days_until_expiry',
        'expiry_date',
        'quantity',
        'channels',
        'recipients',
        'notification_result',
        'status',
        'sent_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date:Y-m-d',
            'quantity' => 'decimal:2',
            'channels' => 'array',
            'recipients' => 'array',
            'notification_result' => 'array',
            'sent_at' => 'datetime',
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

    public function batch(): BelongsTo
    {
        return $this->belongsTo(HealthMedicineBatch::class, 'batch_id');
    }
}
