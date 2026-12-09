<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FuelEntry extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'fuel_entries';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const PAYMENT_METHODS = ['cash', 'card'];

    protected $fillable = [
        'tenant_id',
        'vehicle_id',
        'entry_datetime',
        'odometer_reading',
        'fuel_type',
        'quantity_liters',
        'rate_per_liter',
        'total_cost',
        'station_name',
        'station_location',
        'invoice_path',
        'driver_id',
        'payment_method',
        'status',
        'approved_by',
        'approved_at',
        'mileage_kmpl',
        'is_anomaly',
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
            'entry_datetime' => 'datetime',
            'quantity_liters' => 'decimal:2',
            'rate_per_liter' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'approved_at' => 'datetime',
            'mileage_kmpl' => 'decimal:2',
            'is_anomaly' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }
}
