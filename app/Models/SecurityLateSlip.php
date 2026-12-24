<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityLateSlip extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_late_slips';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_FLAGGED = 'flagged';

    public const STATUSES = [self::STATUS_ISSUED, self::STATUS_CONFIRMED, self::STATUS_FLAGGED];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'gate_log_id',
        'gate_id',
        'slip_number',
        'slip_date',
        'arrival_time',
        'late_level',
        'reason',
        'gate_staff_signature',
        'issued_by',
        'status',
        'teacher_confirmed_by',
        'teacher_confirmed_at',
        'parent_notified_at',
        'parent_meeting_required',
        'print_count',
        'last_printed_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'slip_date' => 'date',
            'arrival_time' => 'datetime',
            'teacher_confirmed_at' => 'datetime',
            'parent_notified_at' => 'datetime',
            'parent_meeting_required' => 'boolean',
            'print_count' => 'integer',
            'last_printed_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function gateLog(): BelongsTo
    {
        return $this->belongsTo(SecurityGateLog::class, 'gate_log_id');
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(SecurityGate::class, 'gate_id');
    }
}
