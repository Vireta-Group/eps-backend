<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityGateLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_gate_logs';

    public const METHODS = ['qr', 'rfid', 'fingerprint', 'manual'];

    public const LATE_LEVELS = ['late', 'very_late', 'extremely_late'];

    protected $fillable = [
        'tenant_id',
        'person_type',
        'person_id',
        'person_code',
        'person_name',
        'photo_url',
        'user_id',
        'teacher_id',
        'employee_id',
        'department',
        'designation',
        'school_class_id',
        'school_section_id',
        'class_name',
        'section_name',
        'roll_number',
        'gate_id',
        'log_type',
        'method',
        'occurred_at',
        'log_date',
        'status',
        'late_level',
        'exit_type',
        'gate_pass_id',
        'attendance_synced',
        'attendance_id',
        'attendance_type',
        'parent_notified_at',
        'alert_sent_at',
        'is_primary_location',
        'is_cross_location',
        'left_by_bus',
        'picked_by_parent',
        'work_hours',
        'overtime_hours',
        'offline_uuid',
        'reason',
        'notes',
        'meta',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'log_date' => 'date',
            'attendance_synced' => 'boolean',
            'parent_notified_at' => 'datetime',
            'alert_sent_at' => 'datetime',
            'is_primary_location' => 'boolean',
            'is_cross_location' => 'boolean',
            'left_by_bus' => 'boolean',
            'picked_by_parent' => 'boolean',
            'work_hours' => 'decimal:2',
            'overtime_hours' => 'decimal:2',
            'meta' => 'array',
        ];
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(SecurityGate::class, 'gate_id');
    }

    public function gatePass(): BelongsTo
    {
        return $this->belongsTo(SecurityGatePass::class, 'gate_pass_id');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
