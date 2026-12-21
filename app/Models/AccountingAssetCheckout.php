<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingAssetCheckout extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_asset_checkouts';

    public const STATUS_CHECKED_OUT = 'checked_out';

    public const STATUS_RETURNED = 'returned';

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'checked_out_by_user_id',
        'checked_out_by_name',
        'checked_out_at',
        'expected_return_at',
        'checked_in_at',
        'received_by_user_id',
        'received_by_name',
        'status',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'checked_out_at' => 'datetime',
            'expected_return_at' => 'datetime',
            'checked_in_at' => 'datetime',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(AccountingFixedAsset::class, 'asset_id');
    }
}
