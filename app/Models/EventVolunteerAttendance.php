<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventVolunteerAttendance extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_volunteer_attendances';

    public const METHOD_QR_SCAN = 'qr_scan';

    public const METHOD_SUPERVISOR_MANUAL = 'supervisor_manual';

    public const METHOD_APP_GPS = 'app_gps';

    public const METHODS = [
        self::METHOD_QR_SCAN,
        self::METHOD_SUPERVISOR_MANUAL,
        self::METHOD_APP_GPS,
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'volunteer_id',
        'assignment_id',
        'shift_id',
        'check_in_at',
        'check_out_at',
        'worked_minutes',
        'worked_hours',
        'check_in_method',
        'check_in_latitude',
        'check_in_longitude',
        'check_out_method',
        'check_out_latitude',
        'check_out_longitude',
        'checked_in_by',
        'checked_out_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'check_in_at' => 'datetime',
            'check_out_at' => 'datetime',
            'worked_minutes' => 'integer',
            'worked_hours' => 'decimal:2',
            'check_in_latitude' => 'float',
            'check_in_longitude' => 'float',
            'check_out_latitude' => 'float',
            'check_out_longitude' => 'float',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function volunteer(): BelongsTo
    {
        return $this->belongsTo(EventVolunteer::class, 'volunteer_id');
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerAssignment::class, 'assignment_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerShift::class, 'shift_id');
    }
}
