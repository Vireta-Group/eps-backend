<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransportCharterTrip extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'transport_charter_trips';

    public const STATUS_BOOKED = 'booked';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const PAYMENT_STATUSES = ['unpaid', 'partial', 'paid'];

    public const PURPOSES = ['school_trip', 'wedding', 'tour', 'custom'];

    protected $fillable = [
        'tenant_id',
        'charter_code',
        'organization_name',
        'contact_phone',
        'trip_datetime',
        'destination',
        'distance_km',
        'duration_hours',
        'driver_id',
        'vehicle_id',
        'agreed_amount',
        'advance_amount',
        'balance_amount',
        'purpose',
        'purpose_note',
        'agreement_path',
        'status',
        'payment_status',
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
            'trip_datetime' => 'datetime',
            'distance_km' => 'decimal:2',
            'duration_hours' => 'decimal:2',
            'agreed_amount' => 'decimal:2',
            'advance_amount' => 'decimal:2',
            'balance_amount' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }
}
