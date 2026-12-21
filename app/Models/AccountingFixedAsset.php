<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingFixedAsset extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_fixed_assets';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_IDLE = 'idle';

    public const STATUS_UNDER_REPAIR = 'under_repair';

    public const STATUS_DISPOSED = 'disposed';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_IDLE,
        self::STATUS_UNDER_REPAIR,
        self::STATUS_DISPOSED,
    ];

    protected $fillable = [
        'tenant_id',
        'asset_code',
        'asset_tag',
        'name',
        'asset_category_id',
        'description',
        'purchase_date',
        'purchase_price',
        'vendor_id',
        'vendor_name',
        'vendor_contact',
        'invoice_number',
        'invoice_path',
        'warranty_period_months',
        'warranty_expiry_date',
        'serial_number',
        'chassis_number',
        'model_number',
        'department',
        'location_building',
        'location_floor',
        'location_room',
        'responsible_person_id',
        'responsible_person_name',
        'asset_account_id',
        'depreciation_method',
        'rate_percent',
        'useful_life_years',
        'salvage_value',
        'depreciation_start_date',
        'accumulated_depreciation',
        'current_book_value',
        'status',
        'photo_path',
        'is_fully_depreciated',
        'disposed_at',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date:Y-m-d',
            'purchase_price' => 'decimal:2',
            'warranty_period_months' => 'integer',
            'warranty_expiry_date' => 'date:Y-m-d',
            'rate_percent' => 'decimal:2',
            'useful_life_years' => 'decimal:2',
            'salvage_value' => 'decimal:2',
            'depreciation_start_date' => 'date:Y-m-d',
            'accumulated_depreciation' => 'decimal:2',
            'current_book_value' => 'decimal:2',
            'is_fully_depreciated' => 'boolean',
            'disposed_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AccountingAssetCategory::class, 'asset_category_id');
    }

    public function assetAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'asset_account_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function depreciations(): HasMany
    {
        return $this->hasMany(AccountingAssetDepreciation::class, 'asset_id')->orderBy('period_month');
    }

    public function disposals(): HasMany
    {
        return $this->hasMany(AccountingAssetDisposal::class, 'asset_id');
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(AccountingAssetTransfer::class, 'asset_id');
    }

    public function checkouts(): HasMany
    {
        return $this->hasMany(AccountingAssetCheckout::class, 'asset_id');
    }
}
