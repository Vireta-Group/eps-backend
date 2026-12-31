<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetDowntimeRecord extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_downtime_records';

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_OPEN => 'Open',
        self::STATUS_CLOSED => 'Closed',
    ];

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'request_id',
        'downtime_start',
        'downtime_end',
        'downtime_hours',
        'reason',
        'status',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'downtime_start' => 'datetime',
            'downtime_end' => 'datetime',
            'downtime_hours' => 'decimal:2',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceRequest::class, 'request_id');
    }
}
