<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TransportExpiryAlert extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'transport_expiry_alerts';

    public const TYPE_VEHICLE_DOCUMENT = 'vehicle_document';

    public const TYPE_DRIVER_LICENSE = 'driver_license';

    public const TYPE_DRIVER_MEDICAL = 'driver_medical';

    public const THRESHOLD_60 = '60';

    public const THRESHOLD_30 = '30';

    public const THRESHOLD_7 = '7';

    public const THRESHOLD_EXPIRED = 'expired';

    protected $fillable = [
        'tenant_id',
        'alert_type',
        'vehicle_id',
        'driver_id',
        'reference_id',
        'threshold',
        'alerted_at',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'alerted_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }
}
