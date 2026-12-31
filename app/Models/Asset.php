<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Asset extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'assets';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_IDLE = 'idle';

    public const STATUS_IN_USE = 'in_use';

    public const STATUS_UNDER_REPAIR = 'under_repair';

    public const STATUS_DISPOSED = 'disposed';

    public const STATUS_LOST_STOLEN = 'lost_stolen';

    public const STATUS_MAINTENANCE_QUEUE = 'maintenance_queue';

    public const STATUSES = [
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_IDLE => 'Idle',
        self::STATUS_IN_USE => 'In Use (Allocated)',
        self::STATUS_UNDER_REPAIR => 'Under Repair',
        self::STATUS_MAINTENANCE_QUEUE => 'Maintenance Queue',
        self::STATUS_DISPOSED => 'Disposed',
        self::STATUS_LOST_STOLEN => 'Lost/Stolen',
    ];

    public const CONDITION_NEW = 'new';

    public const CONDITION_REFURBISHED = 'refurbished';

    public const CONDITION_SECOND_HAND = 'second_hand';

    public const CONDITIONS = [
        self::CONDITION_NEW => 'New',
        self::CONDITION_REFURBISHED => 'Refurbished',
        self::CONDITION_SECOND_HAND => 'Second-hand',
    ];

    public const PAYMENT_CASH = 'cash';

    public const PAYMENT_BANK_TRANSFER = 'bank_transfer';

    public const PAYMENT_CHEQUE = 'cheque';

    public const PAYMENT_BKASH_NAGAD = 'bkash_nagad';

    public const PAYMENT_CREDIT = 'credit';

    public const PAYMENT_METHODS = [
        self::PAYMENT_CASH => 'Cash',
        self::PAYMENT_BANK_TRANSFER => 'Bank Transfer',
        self::PAYMENT_CHEQUE => 'Cheque',
        self::PAYMENT_BKASH_NAGAD => 'bKash/Nagad',
        self::PAYMENT_CREDIT => 'Credit (Vendor Credit)',
    ];

    public const CURRENCIES = ['BDT' => 'BDT', 'USD' => 'USD'];

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'category_id',
        'department_id',
        'name_en',
        'name_bn',
        'asset_code',
        'category_asset_code',
        'school_code',
        'asset_tag_number',
        'description',
        'model_number',
        'specification',
        'serial_number',
        'manufacturer',
        'brand',
        'color',
        'size',
        'condition_at_purchase',
        'purchase_date',
        'purchase_price',
        'purchase_currency',
        'supplier_vendor_id',
        'supplier_name',
        'invoice_number',
        'invoice_date',
        'invoice_file_path',
        'payment_method',
        'payment_date',
        'purchase_order_reference',
        'status',
        'disposal_date',
        'disposal_method',
        'disposal_reference',
        'disposed_at',
        'location',
        'notes',
        'barcode_value',
        'qr_code_value',
        'salvage_value',
        'depreciation_method',
        'depreciation_rate',
        'useful_life_years',
        'depreciation_start_date',
        'accumulated_depreciation',
        'current_book_value',
        'is_fully_depreciated',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date:Y-m-d',
            'invoice_date' => 'date:Y-m-d',
            'payment_date' => 'date:Y-m-d',
            'disposal_date' => 'date:Y-m-d',
            'disposed_at' => 'datetime',
            'purchase_price' => 'decimal:2',
            'salvage_value' => 'decimal:2',
            'depreciation_rate' => 'decimal:2',
            'useful_life_years' => 'decimal:2',
            'depreciation_start_date' => 'date:Y-m-d',
            'accumulated_depreciation' => 'decimal:2',
            'current_book_value' => 'decimal:2',
            'is_fully_depreciated' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'category_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function supplierVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'supplier_vendor_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(AssetPhoto::class, 'asset_id')->orderBy('sort_order');
    }

    public function warranty(): HasOne
    {
        return $this->hasOne(AssetWarranty::class, 'asset_id');
    }

    public function warrantyClaims(): HasMany
    {
        return $this->hasMany(AssetWarrantyClaim::class, 'asset_id');
    }

    public function depreciationEntries(): HasMany
    {
        return $this->hasMany(AssetDepreciationEntry::class, 'asset_id')->orderBy('period_year')->orderBy('period_month');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(AssetAllocation::class, 'asset_id');
    }

    public function currentAllocation(): HasOne
    {
        return $this->hasOne(AssetAllocation::class, 'asset_id')
            ->where('status', AssetAllocation::STATUS_ACTIVE);
    }

    public function returnRequests(): HasMany
    {
        return $this->hasMany(AssetReturnRequest::class, 'asset_id');
    }

    public function maintenanceRequests(): HasMany
    {
        return $this->hasMany(AssetMaintenanceRequest::class, 'asset_id');
    }

    public function maintenanceSchedules(): HasMany
    {
        return $this->hasMany(AssetMaintenanceSchedule::class, 'asset_id');
    }

    public function maintenanceCosts(): HasMany
    {
        return $this->hasMany(AssetMaintenanceCostRecord::class, 'asset_id');
    }

    public function maintenanceCertificates(): HasMany
    {
        return $this->hasMany(AssetMaintenanceCertificate::class, 'asset_id');
    }

    public function downtimeRecords(): HasMany
    {
        return $this->hasMany(AssetDowntimeRecord::class, 'asset_id');
    }

    public function disposals(): HasMany
    {
        return $this->hasMany(AssetDisposal::class, 'asset_id')->orderByDesc('created_at');
    }

    public function latestDisposal(): HasOne
    {
        return $this->hasOne(AssetDisposal::class, 'asset_id')->latestOfMany();
    }

    public function auditItems(): HasMany
    {
        return $this->hasMany(AssetAuditItem::class, 'asset_id');
    }
}
