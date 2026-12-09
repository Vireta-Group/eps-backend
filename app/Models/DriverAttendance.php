<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DriverAttendance extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'driver_attendances';

    public const STATUS_PRESENT = 'present';

    public const STATUS_ABSENT = 'absent';

    public const SHIFTS = ['morning', 'evening', 'full_day'];

    public const METHODS = ['fingerprint', 'manual', 'auto_trip'];

    protected $fillable = [
        'tenant_id',
        'driver_id',
        'attendance_date',
        'shift',
        'status',
        'method',
        'trip_id',
        'alternative_driver_id',
        'marked_by',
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
            'attendance_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(TransportTrip::class, 'trip_id');
    }

    public function alternativeDriver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'alternative_driver_id');
    }
}
