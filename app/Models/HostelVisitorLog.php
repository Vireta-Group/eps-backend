<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelVisitorLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_visitor_logs';

    public const STATUS_AT_GATE = 'at_gate';

    public const STATUS_INSIDE = 'inside';

    public const STATUS_EXITED = 'exited';

    public const STATUS_DENIED = 'denied';

    public const VERIFICATION_STATUSES = ['verified', 'unknown', 'blocked', 'failed'];

    public const VISIT_PURPOSES = ['personal', 'drop_off', 'emergency', 'parent_meeting'];

    protected $fillable = [
        'tenant_id',
        'name_en',
        'name_bn',
        'nid_number',
        'phone',
        'photo_path',
        'host_student_id',
        'host_room_id',
        'relation',
        'visit_purpose',
        'entry_time',
        'expected_exit_time',
        'actual_exit_time',
        'vehicle_number',
        'items_brought',
        'badge_code',
        'id_verification',
        'host_notified',
        'host_response',
        'host_responded_at',
        'extended_minutes',
        'extension_reason',
        'extended_by',
        'status',
        'is_overstay',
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
            'entry_time' => 'datetime',
            'expected_exit_time' => 'datetime',
            'actual_exit_time' => 'datetime',
            'host_responded_at' => 'datetime',
            'host_notified' => 'boolean',
            'is_overstay' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function hostStudent(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'host_student_id');
    }

    public function hostRoom(): BelongsTo
    {
        return $this->belongsTo(HostelRoom::class, 'host_room_id');
    }
}
