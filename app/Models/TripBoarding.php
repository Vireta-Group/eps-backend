<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripBoarding extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'trip_boardings';

    public const BOARDING_BOARDED = 'boarded';

    public const BOARDING_NOT_BOARDED = 'not_boarded';

    public const DROP_DROPPED = 'dropped';

    public const DROP_NOT_DROPPED = 'not_dropped';

    public const METHODS = ['manual', 'qr', 'rfid'];

    protected $fillable = [
        'tenant_id',
        'trip_id',
        'student_id',
        'stop_id',
        'boarding_status',
        'boarded_at',
        'board_method',
        'not_boarded_reason',
        'drop_status',
        'dropped_at',
        'drop_stop_id',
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
            'boarded_at' => 'datetime',
            'dropped_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(TransportTrip::class, 'trip_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(TransportRouteStop::class, 'stop_id');
    }

    public function dropStop(): BelongsTo
    {
        return $this->belongsTo(TransportRouteStop::class, 'drop_stop_id');
    }
}
