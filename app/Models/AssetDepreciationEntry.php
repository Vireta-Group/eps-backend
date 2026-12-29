<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetDepreciationEntry extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_depreciation_entries';

    public const STATUS_CALCULATED = 'calculated';

    public const STATUS_POSTED = 'posted';

    public const STATUSES = [
        self::STATUS_CALCULATED => 'Calculated',
        self::STATUS_POSTED => 'Posted',
    ];

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'period_year',
        'period_month',
        'period_date',
        'opening_value',
        'depreciation_amount',
        'accumulated_depreciation',
        'closing_value',
        'method',
        'rate_percent',
        'status',
        'voucher_id',
        'posted_at',
        'posted_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'period_year' => 'integer',
            'period_month' => 'integer',
            'period_date' => 'date:Y-m-d',
            'opening_value' => 'decimal:2',
            'depreciation_amount' => 'decimal:2',
            'accumulated_depreciation' => 'decimal:2',
            'closing_value' => 'decimal:2',
            'rate_percent' => 'decimal:2',
            'posted_at' => 'datetime',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'voucher_id');
    }
}
