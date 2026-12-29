<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetMaintenanceRequest extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_maintenance_requests';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_RETURN_DAMAGE = 'return_damage';

    public const SOURCE_RETURN_NON_FUNCTIONAL = 'return_non_functional';

    public const SOURCES = [
        self::SOURCE_MANUAL => 'Manual',
        self::SOURCE_RETURN_DAMAGE => 'Return Damage',
        self::SOURCE_RETURN_NON_FUNCTIONAL => 'Return Non-functional',
    ];

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUSES = [
        self::STATUS_SUBMITTED => 'Submitted',
    ];

    public const URGENCY_NORMAL = 'normal';

    public const URGENCY_URGENT = 'urgent';

    public const URGENCY_CRITICAL = 'critical';

    public const URGENCY_EMERGENCY = 'emergency';

    public const URGENCIES = [
        self::URGENCY_NORMAL => 'Normal',
        self::URGENCY_URGENT => 'Urgent',
        self::URGENCY_CRITICAL => 'Critical',
        self::URGENCY_EMERGENCY => 'Emergency',
    ];

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'return_request_id',
        'request_number',
        'source',
        'issue_type',
        'issue_description',
        'urgency_level',
        'status',
        'request_date',
        'requested_by',
        'asset_location',
        'photos',
        'notes',
        'auto_created',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'request_date' => 'date:Y-m-d',
            'photos' => 'array',
            'auto_created' => 'boolean',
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

    public function returnRequest(): BelongsTo
    {
        return $this->belongsTo(AssetReturnRequest::class, 'return_request_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
