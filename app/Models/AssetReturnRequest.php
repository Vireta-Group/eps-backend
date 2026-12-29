<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AssetReturnRequest extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_return_requests';

    public const CONDITION_GOOD = 'good';

    public const CONDITION_MINOR_DAMAGE = 'minor_damage';

    public const CONDITION_MAJOR_DAMAGE = 'major_damage';

    public const CONDITION_NON_FUNCTIONAL = 'non_functional';

    public const RETURN_CONDITIONS = [
        self::CONDITION_GOOD => 'Good',
        self::CONDITION_MINOR_DAMAGE => 'Minor Damage',
        self::CONDITION_MAJOR_DAMAGE => 'Major Damage',
        self::CONDITION_NON_FUNCTIONAL => 'Non-functional',
    ];

    public const ASSESSMENT_NO_DAMAGE = 'no_damage';

    public const ASSESSMENT_NORMAL_WEAR = 'normal_wear_and_tear';

    public const ASSESSMENT_ACTUAL_DAMAGE = 'actual_damage';

    public const DAMAGE_ASSESSMENTS = [
        self::ASSESSMENT_NO_DAMAGE => 'No Damage',
        self::ASSESSMENT_NORMAL_WEAR => 'Normal Wear and Tear',
        self::ASSESSMENT_ACTUAL_DAMAGE => 'Actual Damage',
    ];

    public const RESPONSIBLE_STAFF = 'staff';

    public const RESPONSIBLE_STUDENT = 'student';

    public const RESPONSIBLE_OTHER = 'other';

    public const RESPONSIBLE_TYPES = [
        self::RESPONSIBLE_STAFF => 'Staff',
        self::RESPONSIBLE_STUDENT => 'Student',
        self::RESPONSIBLE_OTHER => 'Other',
    ];

    public const CHARGE_SALARY_DEDUCTION = 'salary_deduction';

    public const CHARGE_STUDENT_FINE = 'student_fine';

    public const CHARGE_MANUAL = 'manual';

    public const CHARGE_NONE = 'none';

    public const CHARGE_PROCESS_TYPES = [
        self::CHARGE_SALARY_DEDUCTION => 'Salary Deduction (Staff)',
        self::CHARGE_STUDENT_FINE => 'Fine (Student)',
        self::CHARGE_MANUAL => 'Manual Recovery',
        self::CHARGE_NONE => 'None',
    ];

    public const CHARGE_STATUS_PENDING = 'pending';

    public const CHARGE_STATUS_PROCESSED = 'processed';

    public const CHARGE_STATUS_NOT_APPLICABLE = 'not_applicable';

    public const CHARGE_PROCESS_STATUSES = [
        self::CHARGE_STATUS_PENDING => 'Pending',
        self::CHARGE_STATUS_PROCESSED => 'Processed',
        self::CHARGE_STATUS_NOT_APPLICABLE => 'Not Applicable',
    ];

    public const POST_STATUS_IDLE = 'idle';

    public const POST_STATUS_UNDER_REPAIR = 'under_repair';

    public const POST_STATUS_MAINTENANCE_QUEUE = 'maintenance_queue';

    public const POST_RETURN_STATUSES = [
        self::POST_STATUS_IDLE => 'Available / Idle',
        self::POST_STATUS_UNDER_REPAIR => 'Under Repair',
        self::POST_STATUS_MAINTENANCE_QUEUE => 'Maintenance Queue',
    ];

    protected $fillable = [
        'tenant_id',
        'allocation_id',
        'asset_id',
        'return_number',
        'return_date',
        'returned_by',
        'returned_by_name',
        'received_by',
        'received_by_name',
        'allocation_condition',
        'condition_at_return',
        'condition_degraded',
        'damage_assessment',
        'damage_description',
        'damage_photos',
        'notes',
        'responsible_person_type',
        'responsible_person_id',
        'responsible_person_name',
        'repair_cost_estimate',
        'damage_charge',
        'charge_process_type',
        'charge_process_status',
        'charge_reference',
        'charge_notes',
        'charge_processed_at',
        'charge_processed_by',
        'post_return_status',
        'maintenance_required',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'return_date' => 'date:Y-m-d',
            'condition_degraded' => 'boolean',
            'damage_photos' => 'array',
            'repair_cost_estimate' => 'decimal:2',
            'damage_charge' => 'decimal:2',
            'charge_processed_at' => 'datetime',
            'maintenance_required' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Return history is immutable and cannot be deleted.
        static::deleting(function (): void {
            throw new \RuntimeException('Asset return history is immutable and cannot be deleted.');
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(AssetAllocation::class, 'allocation_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function chargeProcessedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'charge_processed_by');
    }

    public function maintenanceRequest(): HasOne
    {
        return $this->hasOne(AssetMaintenanceRequest::class, 'return_request_id');
    }
}
