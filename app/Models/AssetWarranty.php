<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetWarranty extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_warranties';

    public const TYPE_COMPREHENSIVE = 'comprehensive';

    public const TYPE_PARTS_ONLY = 'parts_only';

    public const TYPES = [
        self::TYPE_COMPREHENSIVE => 'Comprehensive',
        self::TYPE_PARTS_ONLY => 'Parts Only',
    ];

    public const PROVIDER_MANUFACTURER = 'manufacturer';

    public const PROVIDER_VENDOR = 'vendor';

    public const PROVIDERS = [
        self::PROVIDER_MANUFACTURER => 'Manufacturer',
        self::PROVIDER_VENDOR => 'Vendor',
    ];

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'warranty_period_months',
        'warranty_start_date',
        'warranty_expiry_date',
        'warranty_type',
        'warranty_provider',
        'warranty_provider_name',
        'warranty_card_file_path',
        'warranty_terms',
        'amc_provider',
        'amc_start_date',
        'amc_expiry_date',
        'amc_amount',
        'amc_document_file_path',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'warranty_period_months' => 'integer',
            'warranty_start_date' => 'date:Y-m-d',
            'warranty_expiry_date' => 'date:Y-m-d',
            'amc_start_date' => 'date:Y-m-d',
            'amc_expiry_date' => 'date:Y-m-d',
            'amc_amount' => 'decimal:2',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }
}
