<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelOutPass extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_out_passes';

    public const STATUS_PENDING_PARENT = 'pending_parent';

    public const STATUS_PENDING_WARDEN = 'pending_warden';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_OUT = 'out';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_EXPIRED = 'expired';

    public const PASS_TYPES = ['day', 'night', 'weekend', 'festival', 'emergency'];

    protected $fillable = [
        'tenant_id',
        'pass_code',
        'student_id',
        'pass_type',
        'destination',
        'purpose',
        'out_time',
        'expected_return_time',
        'companion_name',
        'companion_phone',
        'companion_relation',
        'status',
        'parent_notified',
        'parent_response',
        'parent_responded_at',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'actual_return_time',
        'late_minutes',
        'is_late',
        'escalation_level',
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
            'out_time' => 'datetime',
            'expected_return_time' => 'datetime',
            'parent_responded_at' => 'datetime',
            'approved_at' => 'datetime',
            'actual_return_time' => 'datetime',
            'parent_notified' => 'boolean',
            'is_late' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }
}
