<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetWarrantyClaimHistory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_warranty_claim_histories';

    public const ACTION_CREATED = 'claim_created';

    public const ACTION_STATUS_CHANGED = 'status_changed';

    public const ACTION_REPAIR_MARKED = 'repair_under_warranty_marked';

    public const ACTION_UPDATED = 'claim_updated';

    public const ACTION_RESOLVED = 'claim_resolved';

    public const ACTIONS = [
        self::ACTION_CREATED => 'Claim Created',
        self::ACTION_STATUS_CHANGED => 'Status Changed',
        self::ACTION_REPAIR_MARKED => 'Repair Under Warranty Marked',
        self::ACTION_UPDATED => 'Claim Updated',
        self::ACTION_RESOLVED => 'Claim Resolved',
    ];

    protected $fillable = [
        'tenant_id',
        'claim_id',
        'asset_id',
        'action',
        'old_status',
        'new_status',
        'repair_under_warranty',
        'notes',
        'documents',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'repair_under_warranty' => 'boolean',
            'documents' => 'array',
        ];
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(AssetWarrantyClaim::class, 'claim_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }
}
