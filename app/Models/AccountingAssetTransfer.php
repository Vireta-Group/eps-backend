<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingAssetTransfer extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_asset_transfers';

    public const TYPE_LOCATION = 'location';

    public const TYPE_PERSON = 'person';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'transfer_type',
        'from_building',
        'from_floor',
        'from_room',
        'to_building',
        'to_floor',
        'to_room',
        'from_person_id',
        'from_person_name',
        'to_person_id',
        'to_person_name',
        'reason',
        'status',
        'requested_by',
        'approved_by',
        'approved_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(AccountingFixedAsset::class, 'asset_id');
    }
}
