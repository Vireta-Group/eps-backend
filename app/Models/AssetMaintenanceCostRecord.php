<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetMaintenanceCostRecord extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_maintenance_cost_records';

    public const LABOR_INTERNAL = 'internal';

    public const LABOR_EXTERNAL = 'external';

    public const LABOR_TYPES = [
        self::LABOR_INTERNAL => 'Internal Staff',
        self::LABOR_EXTERNAL => 'External Vendor',
    ];

    public const PAYMENT_CASH = 'cash';

    public const PAYMENT_BANK_TRANSFER = 'bank_transfer';

    public const PAYMENT_CHEQUE = 'cheque';

    public const PAYMENT_CARD = 'card';

    public const PAYMENT_BKASH = 'bkash';

    public const PAYMENT_NAGAD = 'nagad';

    public const PAYMENT_ROCKET = 'rocket';

    public const PAYMENT_ACCOUNTS_PAYABLE = 'accounts_payable';

    public const PAYMENT_METHODS = [
        self::PAYMENT_CASH => 'Cash',
        self::PAYMENT_BANK_TRANSFER => 'Bank Transfer',
        self::PAYMENT_CHEQUE => 'Cheque',
        self::PAYMENT_CARD => 'Card',
        self::PAYMENT_BKASH => 'bKash',
        self::PAYMENT_NAGAD => 'Nagad',
        self::PAYMENT_ROCKET => 'Rocket',
        self::PAYMENT_ACCOUNTS_PAYABLE => 'Accounts Payable',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_POSTED => 'Posted',
    ];

    protected $fillable = [
        'tenant_id',
        'request_id',
        'asset_id',
        'estimate_id',
        'cost_number',
        'labor_type',
        'internal_staff_user_id',
        'internal_hours',
        'internal_hourly_rate',
        'labor_cost',
        'external_vendor_id',
        'vendor_name',
        'vendor_invoice_number',
        'vendor_invoice_amount',
        'parts_cost',
        'transportation_cost',
        'other_cost',
        'total_cost',
        'invoice_file_path',
        'payment_method',
        'payment_date',
        'department_id',
        'cost_center',
        'status',
        'accounting_voucher_id',
        'posted_at',
        'posted_by',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'internal_hours' => 'decimal:2',
            'internal_hourly_rate' => 'decimal:2',
            'labor_cost' => 'decimal:2',
            'vendor_invoice_amount' => 'decimal:2',
            'parts_cost' => 'decimal:2',
            'transportation_cost' => 'decimal:2',
            'other_cost' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'payment_date' => 'date:Y-m-d',
            'posted_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceRequest::class, 'request_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceCostEstimate::class, 'estimate_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(AssetMaintenancePart::class, 'cost_record_id');
    }

    public function internalStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'internal_staff_user_id');
    }

    public function externalVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'external_vendor_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'accounting_voucher_id');
    }
}
