<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryAssetDepreciation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_asset_depreciations';

    public const METHOD_PURCHASE_PRICE = 'purchase_price';

    public const METHOD_MARKET_VALUE = 'market_value';

    public const METHOD_DEPRECIATION = 'depreciation';

    public const METHODS = [
        self::METHOD_PURCHASE_PRICE,
        self::METHOD_MARKET_VALUE,
        self::METHOD_DEPRECIATION,
    ];

    public const STATUSES = ['generated', 'recorded'];

    protected $fillable = [
        'tenant_id',
        'year',
        'method',
        'rate_percent',
        'opening_stock_value',
        'additions_value',
        'deductions_value',
        'total_depreciation',
        'closing_stock_value',
        'net_asset_value',
        'category_breakdown',
        'status',
        'accounts_recorded_at',
        'accounts_reference',
        'generated_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'rate_percent' => 'decimal:2',
            'opening_stock_value' => 'decimal:2',
            'additions_value' => 'decimal:2',
            'deductions_value' => 'decimal:2',
            'total_depreciation' => 'decimal:2',
            'closing_stock_value' => 'decimal:2',
            'net_asset_value' => 'decimal:2',
            'category_breakdown' => 'array',
            'accounts_recorded_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
