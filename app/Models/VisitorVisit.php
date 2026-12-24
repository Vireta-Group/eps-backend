<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VisitorVisit extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'visitor_visits';

    public const HOST_TYPES = [
        'student' => 'Student',
        'teacher' => 'Teacher',
        'admin_staff' => 'Admin/Staff',
        'principal' => 'Principal',
        'department' => 'Department',
    ];

    public const RELATIONS = [
        'parent_guardian' => 'Parent/Guardian',
        'relative' => 'Relative',
        'friend' => 'Friend',
        'official' => 'Official (Government/Business)',
        'media' => 'Media',
        'unknown' => 'Unknown',
    ];

    public const PURPOSES = [
        'personal_visit' => 'Personal Visit',
        'official_meeting' => 'Official Meeting',
        'interview' => 'Interview',
        'delivery' => 'Delivery',
        'maintenance_work' => 'Maintenance Work',
        'emergency' => 'Emergency',
        'custom' => 'Custom',
    ];

    public const STATUSES = [
        'pre_registered',
        'awaiting_host',
        'waiting',
        'approved',
        'active',
        'completed',
        'overstay',
        'denied',
        'cancelled',
    ];

    public const ACTIVE_STATUSES = ['pre_registered', 'awaiting_host', 'waiting', 'approved', 'active', 'overstay'];

    protected $fillable = [
        'tenant_id',
        'token_number',
        'visitor_id',
        'visitor_name',
        'visitor_name_bn',
        'visitor_mobile',
        'visitor_photo_url',
        'visitor_id_type',
        'visitor_id_number',
        'organization',
        'is_preregistered',
        'expected_visit_at',
        'host_type',
        'host_id',
        'host_user_id',
        'host_name',
        'host_details',
        'alternate_host_user_id',
        'relation',
        'purpose',
        'custom_purpose',
        'vehicle_number',
        'items_brought',
        'entry_gate_id',
        'meeting_room_id',
        'meeting_room_from',
        'meeting_room_to',
        'waiting_area',
        'status',
        'entry_time',
        'exit_time',
        'duration_minutes',
        'visit_duration_limit_minutes',
        'badge_number',
        'badge_printed',
        'badge_print_count',
        'badge_printed_at',
        'badge_color',
        'badge_returned',
        'badge_returned_at',
        'badge_unreturned_alerted_at',
        'host_notified_at',
        'host_responded_at',
        'host_response',
        'host_response_note',
        'timeout_at',
        'timeout_processed_at',
        'security_decision',
        'decided_by',
        'decided_at',
        'decision_notes',
        'verification_result',
        'overstay_reminder_sent_at',
        'overstay_alert_sent_at',
        'overstay_exceeded_at',
        'extension_minutes',
        'extension_reason',
        'extension_status',
        'extension_requested_at',
        'extension_decided_by',
        'extension_decided_at',
        'extension_note',
        'security_notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_preregistered' => 'boolean',
            'expected_visit_at' => 'datetime',
            'host_details' => 'array',
            'items_brought' => 'array',
            'meeting_room_from' => 'datetime',
            'meeting_room_to' => 'datetime',
            'entry_time' => 'datetime',
            'exit_time' => 'datetime',
            'duration_minutes' => 'integer',
            'visit_duration_limit_minutes' => 'integer',
            'badge_printed' => 'boolean',
            'badge_print_count' => 'integer',
            'badge_printed_at' => 'datetime',
            'badge_returned' => 'boolean',
            'badge_returned_at' => 'datetime',
            'badge_unreturned_alerted_at' => 'datetime',
            'host_notified_at' => 'datetime',
            'host_responded_at' => 'datetime',
            'timeout_at' => 'datetime',
            'timeout_processed_at' => 'datetime',
            'decided_at' => 'datetime',
            'overstay_reminder_sent_at' => 'datetime',
            'overstay_alert_sent_at' => 'datetime',
            'overstay_exceeded_at' => 'datetime',
            'extension_minutes' => 'integer',
            'extension_requested_at' => 'datetime',
            'extension_decided_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class);
    }

    public function hostUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_user_id');
    }

    public function alternateHost(): BelongsTo
    {
        return $this->belongsTo(User::class, 'alternate_host_user_id');
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(SecurityGate::class, 'entry_gate_id');
    }

    public function meetingRoom(): BelongsTo
    {
        return $this->belongsTo(VisitorMeetingRoom::class, 'meeting_room_id');
    }

    public function badgeLogs(): HasMany
    {
        return $this->hasMany(VisitorBadgeLog::class, 'visit_id');
    }

    public function overstayLogs(): HasMany
    {
        return $this->hasMany(VisitorOverstayLog::class, 'visit_id');
    }
}
