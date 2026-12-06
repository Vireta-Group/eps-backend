<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TransportRoute extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'transport_routes';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const DIRECTIONS = ['morning', 'evening', 'both'];

    public const FEE_MODES = ['distance_based', 'zone_based', 'fixed_slab', 'custom'];

    protected $fillable = [
        'tenant_id',
        'route_name',
        'route_code',
        'start_point',
        'end_point',
        'total_distance_km',
        'estimated_duration_minutes',
        'direction',
        'fee_mode',
        'status',
        'description',
        'map_polyline',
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
            'total_distance_km' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function stops(): HasMany
    {
        return $this->hasMany(TransportRouteStop::class, 'route_id')
            ->orderBy('sequence_number');
    }

    public function stopFees(): HasMany
    {
        return $this->hasMany(TransportStopFee::class, 'route_id');
    }

    public function vehicleAssignments(): HasMany
    {
        return $this->hasMany(VehicleRouteAssignment::class, 'route_id');
    }

    public function studentAssignments(): HasMany
    {
        return $this->hasMany(StudentTransportAssignment::class, 'route_id');
    }
}
