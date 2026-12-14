<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelAttendance extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_attendances';

    public const STATUS_PRESENT = 'present';

    public const STATUS_ABSENT = 'absent';

    public const STATUS_ON_OUT_PASS = 'on_out_pass';

    public const STATUS_ON_LEAVE = 'on_leave';

    public const STATUS_SICK = 'sick';

    public const STATUS_ON_SCHOOL_TRIP = 'on_school_trip';

    protected $fillable = [
        'tenant_id',
        'roll_call_id',
        'student_id',
        'room_id',
        'status',
        'reason',
        'out_pass_verified',
        'leave_verified',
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
            'out_pass_verified' => 'boolean',
            'leave_verified' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function rollCall(): BelongsTo
    {
        return $this->belongsTo(HostelRollCall::class, 'roll_call_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HostelRoom::class, 'room_id');
    }
}
