<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetAuditItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_audit_items';

    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_PRESENT_BUT_DAMAGED = 'present_but_damaged';

    public const STATUS_MISSING = 'missing';

    public const STATUS_EXTRA = 'extra';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending Verification',
        self::STATUS_VERIFIED => 'Verified (Present & Good)',
        self::STATUS_PRESENT_BUT_DAMAGED => 'Present but Damaged',
        self::STATUS_MISSING => 'Missing',
        self::STATUS_EXTRA => 'Extra (Not in System)',
    ];

    public const METHOD_MANUAL = 'manual';

    public const METHOD_QR = 'qr';

    public const METHOD_BARCODE = 'barcode';

    public const VERIFICATION_METHODS = [
        self::METHOD_MANUAL => 'Manual Verification',
        self::METHOD_QR => 'QR Code Scan',
        self::METHOD_BARCODE => 'Barcode Scan',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'asset_id',
        'asset_code',
        'asset_name',
        'category_id',
        'expected_location',
        'expected_custodian',
        'expected_condition',
        'is_extra',
        'verification_status',
        'verification_method',
        'scanned_code',
        'physical_location',
        'physical_condition',
        'physical_visit_at',
        'physical_visit_by',
        'verified_at',
        'verified_by',
        'discrepancy_flag',
        'adjustment_status',
        'remarks',
        'photos',
    ];

    protected function casts(): array
    {
        return [
            'is_extra' => 'boolean',
            'discrepancy_flag' => 'boolean',
            'physical_visit_at' => 'datetime',
            'verified_at' => 'datetime',
            'photos' => 'array',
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

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'category_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function physicalVisitBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'physical_visit_by');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(AssetAuditAdjustment::class, 'audit_item_id');
    }
}
