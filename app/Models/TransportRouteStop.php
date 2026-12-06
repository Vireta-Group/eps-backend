<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TransportRouteStop extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'transport_route_stops';

    protected $fillable = [
        'tenant_id',
        'route_id',
        'stop_name',
        'latitude',
        'longitude',
        'maps_link',
        'distance_from_school_km',
        'sequence_number',
        'morning_pickup_time',
        'evening_drop_time',
        'landmark',
        'max_capacity',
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
            'distance_from_school_km' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'route_id');
    }

    public function fee(): HasOne
    {
        return $this->hasOne(TransportStopFee::class, 'stop_id');
    }

    public function studentAssignments(): HasMany
    {
        return $this->hasMany(StudentTransportAssignment::class, 'stop_id');
    }
}
