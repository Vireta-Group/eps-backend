<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetAuditAdjustment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_audit_adjustments';

    public const TYPE_MARK_MISSING = 'mark_missing';

    public const TYPE_WRITE_OFF = 'write_off';

    public const TYPE_LOCATION_CORRECTION = 'location_correction';

    public const TYPE_STATUS_CORRECTION = 'status_correction';

    public const TYPE_CONDITION_UPDATE = 'condition_update';

    public const TYPE_ADD_EXTRA_ASSET = 'add_extra_asset';

    public const TYPE_NO_ACTION = 'no_action';

    public const TYPES = [
        self::TYPE_MARK_MISSING => 'Mark Asset Missing',
        self::TYPE_WRITE_OFF => 'Write Off Asset',
        self::TYPE_LOCATION_CORRECTION => 'Location Correction',
        self::TYPE_STATUS_CORRECTION => 'Status Correction',
        self::TYPE_CONDITION_UPDATE => 'Condition Update',
        self::TYPE_ADD_EXTRA_ASSET => 'Add Extra Asset to Register',
        self::TYPE_NO_ACTION => 'No Adjustment',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_APPLIED = 'applied';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending Review',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
        self::STATUS_APPLIED => 'Applied',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'audit_item_id',
        'asset_id',
        'adjustment_number',
        'adjustment_type',
        'previous_values',
        'proposed_values',
        'reason',
        'status',
        'requested_by',
        'requested_at',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
        'applied_by',
        'applied_at',
        'application_notes',
    ];

    protected function casts(): array
    {
        return [
            'previous_values' => 'array',
            'proposed_values' => 'array',
            'requested_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AssetAuditCampaign::class, 'campaign_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AssetAuditItem::class, 'audit_item_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }
}
