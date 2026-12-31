<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AssetMaintenanceRequest extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_maintenance_requests';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_RETURN_DAMAGE = 'return_damage';

    public const SOURCE_RETURN_NON_FUNCTIONAL = 'return_non_functional';

    public const SOURCE_PREVENTIVE_SCHEDULE = 'preventive_schedule';

    public const SOURCES = [
        self::SOURCE_MANUAL => 'Manual',
        self::SOURCE_RETURN_DAMAGE => 'Return Damage',
        self::SOURCE_RETURN_NON_FUNCTIONAL => 'Return Non-functional',
        self::SOURCE_PREVENTIVE_SCHEDULE => 'Preventive Schedule',
    ];

    public const REQUEST_TYPE_REPAIR = 'repair';

    public const REQUEST_TYPE_PREVENTIVE = 'preventive';

    public const REQUEST_TYPES = [
        self::REQUEST_TYPE_REPAIR => 'Repair',
        self::REQUEST_TYPE_PREVENTIVE => 'Preventive',
    ];

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_ASSIGNED = 'assigned';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_PENDING_PARTS = 'pending_parts';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_SUBMITTED => 'Submitted',
        self::STATUS_ASSIGNED => 'Assigned',
        self::STATUS_IN_PROGRESS => 'In Progress',
        self::STATUS_PENDING_PARTS => 'Pending Parts',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_VERIFIED => 'Verified',
        self::STATUS_CLOSED => 'Closed',
    ];

    public const STATUS_FLOW = [
        self::STATUS_SUBMITTED,
        self::STATUS_ASSIGNED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_PENDING_PARTS,
        self::STATUS_COMPLETED,
        self::STATUS_VERIFIED,
        self::STATUS_CLOSED,
    ];

    public const TRANSITIONS = [
        self::STATUS_SUBMITTED => [self::STATUS_ASSIGNED],
        self::STATUS_ASSIGNED => [self::STATUS_IN_PROGRESS],
        self::STATUS_IN_PROGRESS => [self::STATUS_PENDING_PARTS, self::STATUS_COMPLETED],
        self::STATUS_PENDING_PARTS => [self::STATUS_IN_PROGRESS, self::STATUS_COMPLETED],
        self::STATUS_COMPLETED => [self::STATUS_VERIFIED],
        self::STATUS_VERIFIED => [self::STATUS_CLOSED],
        self::STATUS_CLOSED => [],
    ];

    public const OPEN_STATUSES = [
        self::STATUS_SUBMITTED,
        self::STATUS_ASSIGNED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_PENDING_PARTS,
        self::STATUS_COMPLETED,
        self::STATUS_VERIFIED,
    ];

    public const DONE_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_VERIFIED,
        self::STATUS_CLOSED,
    ];

    public const ISSUE_NOT_WORKING = 'not_working';

    public const ISSUE_PARTIALLY_WORKING = 'partially_working';

    public const ISSUE_PHYSICAL_DAMAGE = 'physical_damage';

    public const ISSUE_PERFORMANCE = 'performance_issue';

    public const ISSUE_SAFETY_HAZARD = 'safety_hazard';

    public const ISSUE_NOISE = 'noise_abnormal_sound';

    public const ISSUE_LEAKAGE = 'leakage';

    public const ISSUE_CUSTOM = 'custom';

    public const ISSUE_PREVENTIVE = 'preventive_maintenance';

    public const ISSUE_TYPES = [
        self::ISSUE_NOT_WORKING => 'Not Working',
        self::ISSUE_PARTIALLY_WORKING => 'Partially Working',
        self::ISSUE_PHYSICAL_DAMAGE => 'Physical Damage',
        self::ISSUE_PERFORMANCE => 'Performance Issue',
        self::ISSUE_SAFETY_HAZARD => 'Safety Hazard',
        self::ISSUE_NOISE => 'Noise/Abnormal Sound',
        self::ISSUE_LEAKAGE => 'Leakage',
        self::ISSUE_CUSTOM => 'Custom Issue',
        self::ISSUE_PREVENTIVE => 'Preventive Maintenance',
    ];

    public const URGENCY_NORMAL = 'normal';

    public const URGENCY_URGENT = 'urgent';

    public const URGENCY_CRITICAL = 'critical';

    public const URGENCY_EMERGENCY = 'emergency';

    public const URGENCIES = [
        self::URGENCY_NORMAL => 'Normal',
        self::URGENCY_URGENT => 'Urgent',
        self::URGENCY_CRITICAL => 'Critical',
        self::URGENCY_EMERGENCY => 'Emergency',
    ];

    public const SLA_HOURS = [
        self::URGENCY_NORMAL => 168,
        self::URGENCY_URGENT => 48,
        self::URGENCY_CRITICAL => 24,
        self::URGENCY_EMERGENCY => 0,
    ];

    public const ASSIGNMENT_INTERNAL = 'internal_staff';

    public const ASSIGNMENT_EXTERNAL = 'external_vendor';

    public const ASSIGNMENT_TYPES = [
        self::ASSIGNMENT_INTERNAL => 'Internal Maintenance Staff',
        self::ASSIGNMENT_EXTERNAL => 'External Vendor',
    ];

    public const PRIORITY_CRITICAL = 'critical';

    public const PRIORITY_NORMAL = 'normal';

    public const PRIORITY_LOW = 'low';

    public const PRIORITIES = [
        self::PRIORITY_CRITICAL => 'Critical',
        self::PRIORITY_NORMAL => 'Normal',
        self::PRIORITY_LOW => 'Low',
    ];

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'return_request_id',
        'schedule_id',
        'request_number',
        'request_type',
        'source',
        'issue_type',
        'issue_description',
        'urgency_level',
        'priority',
        'status',
        'request_date',
        'requested_at',
        'requested_by',
        'requester_name',
        'asset_location',
        'photos',
        'notes',
        'auto_created',
        'sla_hours',
        'sla_due_at',
        'sla_breached',
        'sla_breached_at',
        'sla_escalated_at',
        'assignment_type',
        'assigned_user_id',
        'assigned_vendor_id',
        'assigned_name',
        'assigned_at',
        'assigned_by',
        'auto_assigned',
        'assignment_rule_id',
        'is_emergency_repair',
        'is_warranty_work',
        'warranty_reference',
        'started_at',
        'completed_at',
        'verified_at',
        'closed_at',
        'verified_by',
        'closed_by',
        'completion_notes',
        'verification_notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'request_date' => 'date:Y-m-d',
            'requested_at' => 'datetime',
            'photos' => 'array',
            'auto_created' => 'boolean',
            'sla_hours' => 'integer',
            'sla_due_at' => 'datetime',
            'sla_breached' => 'boolean',
            'sla_breached_at' => 'datetime',
            'sla_escalated_at' => 'datetime',
            'assigned_at' => 'datetime',
            'auto_assigned' => 'boolean',
            'is_emergency_repair' => 'boolean',
            'is_warranty_work' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'verified_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function returnRequest(): BelongsTo
    {
        return $this->belongsTo(AssetReturnRequest::class, 'return_request_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceSchedule::class, 'schedule_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function assignedVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'assigned_vendor_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function assignmentRule(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceAssignmentRule::class, 'assignment_rule_id');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(AssetMaintenanceUpdate::class, 'request_id')->orderBy('created_at');
    }

    public function estimates(): HasMany
    {
        return $this->hasMany(AssetMaintenanceCostEstimate::class, 'request_id')->orderByDesc('created_at');
    }

    public function costRecord(): HasOne
    {
        return $this->hasOne(AssetMaintenanceCostRecord::class, 'request_id');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(AssetMaintenanceCertificate::class, 'request_id');
    }

    public function downtimeRecords(): HasMany
    {
        return $this->hasMany(AssetDowntimeRecord::class, 'request_id');
    }
}
