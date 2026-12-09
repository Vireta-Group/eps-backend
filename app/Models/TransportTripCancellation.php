<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransportTripCancellation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'transport_trip_cancellations';

    public const TRIP_SCOPES = ['morning_pickup', 'evening_drop', 'both'];

    public const REASONS = ['vehicle_breakdown', 'driver_absent', 'weather_emergency', 'school_holiday', 'security_concern', 'custom'];

    protected $fillable = [
        'tenant_id',
        'route_id',
        'trip_type',
        'cancel_date',
        'reason_category',
        'reason',
        'suggestion',
        'affected_students',
        'cancelled_by',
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
            'cancel_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'route_id');
    }
}
