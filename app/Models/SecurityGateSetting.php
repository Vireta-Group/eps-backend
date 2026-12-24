<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityGateSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_gate_settings';

    public const DEFAULTS = [
        'school_start_time' => '08:00',
        'school_end_time' => '14:30',
        'staff_start_time' => '08:00',
        'staff_end_time' => '16:00',
        'late_grace_minutes' => 10,
        'very_late_minutes' => 30,
        'extremely_late_minutes' => 60,
        'staff_late_grace_minutes' => 10,
        'staff_overtime_after_minutes' => 30,
        'early_departure_grace_minutes' => 0,
        'working_hours_standard' => 8,
        'auto_mark_attendance' => true,
        'parent_entry_notification' => true,
        'late_slip_required' => true,
        'late_parent_meeting_threshold' => 3,
        'unauthorized_exit_alert' => true,
        'offline_sync_enabled' => true,
        'notification_channels' => ['sms', 'push'],
    ];

    protected $fillable = [
        'tenant_id',
        'school_start_time',
        'school_end_time',
        'staff_start_time',
        'staff_end_time',
        'late_grace_minutes',
        'very_late_minutes',
        'extremely_late_minutes',
        'staff_late_grace_minutes',
        'staff_overtime_after_minutes',
        'early_departure_grace_minutes',
        'working_hours_standard',
        'auto_mark_attendance',
        'parent_entry_notification',
        'late_slip_required',
        'late_parent_meeting_threshold',
        'unauthorized_exit_alert',
        'offline_sync_enabled',
        'notification_channels',
        'notes',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'late_grace_minutes' => 'integer',
            'very_late_minutes' => 'integer',
            'extremely_late_minutes' => 'integer',
            'staff_late_grace_minutes' => 'integer',
            'staff_overtime_after_minutes' => 'integer',
            'early_departure_grace_minutes' => 'integer',
            'working_hours_standard' => 'decimal:2',
            'auto_mark_attendance' => 'boolean',
            'parent_entry_notification' => 'boolean',
            'late_slip_required' => 'boolean',
            'late_parent_meeting_threshold' => 'integer',
            'unauthorized_exit_alert' => 'boolean',
            'offline_sync_enabled' => 'boolean',
            'notification_channels' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
