<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentTransportAssignment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'student_transport_assignments';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_WAITLISTED = 'waitlisted';

    public const STATUS_ENDED = 'ended';

    public const STATUS_CANCELLED = 'cancelled';

    public const DIRECTIONS = ['morning_only', 'evening_only', 'both'];

    public const TRANSPORT_TYPES = ['school_bus', 'self'];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'route_id',
        'stop_id',
        'direction',
        'transport_type',
        'start_date',
        'end_date',
        'status',
        'waitlist_position',
        'capacity_override',
        'override_reason',
        'override_by',
        'cancel_reason',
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
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'capacity_override' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'route_id');
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(TransportRouteStop::class, 'stop_id');
    }
}
