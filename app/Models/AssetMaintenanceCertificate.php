<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetMaintenanceCertificate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_maintenance_certificates';

    public const TYPE_SERVICE = 'service_certificate';

    public const TYPE_WARRANTY_WORK = 'warranty_work';

    public const TYPE_COMPLIANCE = 'compliance_certificate';

    public const TYPE_ANNUAL_INSPECTION = 'annual_inspection';

    public const TYPES = [
        self::TYPE_SERVICE => 'Service Certificate',
        self::TYPE_WARRANTY_WORK => 'Warranty Work Record',
        self::TYPE_COMPLIANCE => 'Compliance Certificate',
        self::TYPE_ANNUAL_INSPECTION => 'Annual Inspection Certificate',
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_EXPIRED => 'Expired',
    ];

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'request_id',
        'schedule_id',
        'certificate_number',
        'certificate_type',
        'title',
        'vendor_id',
        'vendor_name',
        'issued_date',
        'expiry_date',
        'certificate_file_path',
        'notes',
        'status',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'issued_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceRequest::class, 'request_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceSchedule::class, 'schedule_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }
}
