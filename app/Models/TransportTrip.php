<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TransportTrip extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'transport_trips';

    public const STATUS_PLANNED = 'planned';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const TRIP_TYPES = ['morning_pickup', 'evening_drop', 'special'];

    protected $fillable = [
        'tenant_id',
        'trip_code',
        'route_id',
        'vehicle_id',
        'driver_id',
        'helper_id',
        'trip_type',
        'trip_date',
        'checklist',
        'override_by',
        'override_reason',
        'started_at',
        'start_lat',
        'start_lng',
        'ended_at',
        'end_lat',
        'end_lng',
        'total_distance_km',
        'total_duration_minutes',
        'status',
        'report_incident',
        'report_delay_reason',
        'report_absent_count',
        'report_vehicle_issue',
        'report_notes',
        'reviewed_by',
        'reviewed_at',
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
            'trip_date' => 'date:Y-m-d',
            'checklist' => 'array',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'total_distance_km' => 'decimal:2',
            'reviewed_at' => 'datetime',
            'report_incident' => 'boolean',
            'report_vehicle_issue' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'route_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }

    public function helper(): BelongsTo
    {
        return $this->belongsTo(Helper::class, 'helper_id');
    }

    public function boardings(): HasMany
    {
        return $this->hasMany(TripBoarding::class, 'trip_id');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(TripLocation::class, 'trip_id')->orderBy('recorded_at');
    }
}
