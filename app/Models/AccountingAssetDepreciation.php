<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingAssetDepreciation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_asset_depreciations';

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'period_month',
        'depreciation_date',
        'amount',
        'accumulated_total',
        'book_value_after',
        'method',
        'voucher_id',
        'posted_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'depreciation_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'accumulated_total' => 'decimal:2',
            'book_value_after' => 'decimal:2',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(AccountingFixedAsset::class, 'asset_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class);
    }
}
