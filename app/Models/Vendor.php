<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vendor extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'vendors';

    public const TYPE_SUPPLIER = 'supplier';

    public const TYPE_SERVICE_PROVIDER = 'service_provider';

    public const TYPE_CONTRACTOR = 'contractor';

    public const TYPE_UTILITY_PROVIDER = 'utility_provider';

    public const TYPE_CUSTOM = 'custom';

    public const TYPES = [
        self::TYPE_SUPPLIER,
        self::TYPE_SERVICE_PROVIDER,
        self::TYPE_CONTRACTOR,
        self::TYPE_UTILITY_PROVIDER,
        self::TYPE_CUSTOM,
    ];

    public const TERMS = ['immediate', 'net_15', 'net_30', 'net_45', 'net_60', 'net_90'];

    public const DOCUMENT_TYPES = ['trade_license', 'tin_certificate', 'vat_certificate', 'bank_verification', 'other'];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_INACTIVE];

    public const LOW_RATING_THRESHOLD = 3.0;

    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'vendor_type',
        'contact_person',
        'phone',
        'email',
        'address',
        'tin_number',
        'business_registration_number',
        'bank_name',
        'bank_account_name',
        'bank_account_number',
        'bank_branch',
        'payment_terms',
        'credit_limit',
        'category',
        'status',
        'average_rating',
        'total_ratings',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'credit_limit' => 'decimal:2',
            'average_rating' => 'decimal:2',
            'total_ratings' => 'integer',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(VendorDocument::class, 'vendor_id');
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(VendorRating::class, 'vendor_id');
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'vendor_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(VendorInvoice::class, 'vendor_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(VendorPayment::class, 'vendor_id');
    }
}
