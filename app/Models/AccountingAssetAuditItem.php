<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingAssetAuditItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_asset_audit_items';

    public const SCAN_PENDING = 'pending';

    public const SCAN_VERIFIED = 'verified';

    public const SCAN_MISSING = 'missing';

    public const SCAN_MISPLACED = 'misplaced';

    protected $fillable = [
        'tenant_id',
        'audit_id',
        'asset_id',
        'asset_code',
        'asset_name',
        'expected_building',
        'expected_floor',
        'expected_room',
        'expected_responsible_person',
        'scan_status',
        'scanned_at',
        'scanned_by',
        'scanned_location',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'scanned_at' => 'datetime',
        ];
    }

    public function audit(): BelongsTo
    {
        return $this->belongsTo(AccountingAssetAudit::class, 'audit_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(AccountingFixedAsset::class, 'asset_id');
    }
}
