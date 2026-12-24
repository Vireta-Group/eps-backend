<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SecurityGatePass extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_gate_passes';

    public const HOLDER_TYPES = ['student', 'staff', 'visitor'];

    public const TYPES = [
        'student' => [
            'early_departure' => 'Early Departure Pass',
            'reentry' => 'Re-entry Pass',
            'field_trip' => 'Field Trip Pass',
            'medical_emergency' => 'Medical Emergency Pass',
        ],
        'staff' => [
            'official_duty' => 'Official Duty Pass',
            'early_departure' => 'Early Departure Pass',
            'external_meeting' => 'External Meeting Pass',
        ],
        'visitor' => [
            'temporary_access' => 'Temporary Access Pass',
            'one_time' => 'One-time Entry Pass',
        ],
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_USED = 'used';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_ISSUED,
        self::STATUS_USED,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'tenant_id',
        'pass_number',
        'holder_type',
        'holder_id',
        'holder_code',
        'holder_name',
        'holder_photo_url',
        'school_class_id',
        'school_section_id',
        'class_name',
        'section_name',
        'department',
        'pass_type',
        'purpose',
        'exit_time',
        'expected_return_time',
        'is_reentry',
        'approver_role',
        'approved_by',
        'approved_at',
        'issued_by',
        'issued_at',
        'expires_at',
        'qr_token',
        'status',
        'used_at',
        'exit_gate_log_id',
        'reentry_gate_log_id',
        'rejection_reason',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'exit_time' => 'datetime',
            'expected_return_time' => 'datetime',
            'is_reentry' => 'boolean',
            'approved_at' => 'datetime',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(SecurityGatePassEvent::class, 'gate_pass_id')->orderBy('created_at');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
