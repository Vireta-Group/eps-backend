<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AssetAllocation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_allocations';

    public const TYPE_LOCATION = 'location';

    public const TYPE_PERSON = 'person';

    public const ALLOCATION_TYPES = [
        self::TYPE_LOCATION => 'Location Based (Room/Building)',
        self::TYPE_PERSON => 'Person Based (Custodian)',
    ];

    public const LOCATION_TYPES = [
        'classroom' => 'Classroom',
        'lab' => 'Lab',
        'office' => 'Office',
        'library' => 'Library',
        'canteen' => 'Canteen',
        'medical_room' => 'Medical Room',
        'sports_ground' => 'Sports Ground',
        'hostel_room' => 'Hostel Room',
        'common_area' => 'Common Area',
        'custom' => 'Custom Location',
    ];

    public const PERSON_TYPES = [
        'teacher' => 'Teacher',
        'staff' => 'Staff',
        'department' => 'Department',
        'student' => 'Student (Special Case)',
    ];

    public const CONDITION_NEW = 'new';

    public const CONDITION_GOOD = 'good';

    public const CONDITION_FAIR = 'fair';

    public const CONDITION_POOR = 'poor';

    public const CONDITIONS = [
        self::CONDITION_NEW => 'New',
        self::CONDITION_GOOD => 'Good',
        self::CONDITION_FAIR => 'Fair',
        self::CONDITION_POOR => 'Poor',
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_RETURNED = 'returned';

    public const STATUSES = [
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_RETURNED => 'Returned',
    ];

    public const ACK_PENDING = 'pending';

    public const ACK_ACKNOWLEDGED = 'acknowledged';

    public const ACK_NOT_REQUIRED = 'not_required';

    public const ACKNOWLEDGEMENT_STATUSES = [
        self::ACK_PENDING => 'Pending',
        self::ACK_ACKNOWLEDGED => 'Acknowledged',
        self::ACK_NOT_REQUIRED => 'Not Required',
    ];

    public const ACK_METHOD_CLICK = 'click';

    public const ACK_METHOD_SIGNATURE = 'signature';

    public const ACKNOWLEDGEMENT_METHODS = [
        self::ACK_METHOD_CLICK => 'Acknowledgement Click',
        self::ACK_METHOD_SIGNATURE => 'Digital Signature',
    ];

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'allocation_type',
        'location_type',
        'location_name',
        'location_floor',
        'map_position_x',
        'map_position_y',
        'person_type',
        'person_id',
        'person_name',
        'department_id',
        'recipient_user_id',
        'recipient_name',
        'allocation_date',
        'expected_return_date',
        'purpose',
        'condition_at_allocation',
        'condition_photos',
        'allocated_by',
        'acknowledgement_required',
        'acknowledgement_status',
        'acknowledged_at',
        'acknowledged_by',
        'acknowledgement_method',
        'acknowledgement_signature',
        'confirmed_condition',
        'acknowledgement_notes',
        'acknowledgement_reminder_count',
        'last_ack_reminder_at',
        'status',
        'returned_at',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'allocation_date' => 'date:Y-m-d',
            'expected_return_date' => 'date:Y-m-d',
            'condition_photos' => 'array',
            'acknowledgement_required' => 'boolean',
            'acknowledged_at' => 'datetime',
            'acknowledgement_reminder_count' => 'integer',
            'last_ack_reminder_at' => 'datetime',
            'returned_at' => 'datetime',
            'map_position_x' => 'decimal:2',
            'map_position_y' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        // Allocation history is immutable and cannot be deleted.
        static::deleting(function (): void {
            throw new \RuntimeException('Asset allocation history is immutable and cannot be deleted.');
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function allocatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allocated_by');
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function returnRequests(): HasMany
    {
        return $this->hasMany(AssetReturnRequest::class, 'allocation_id');
    }

    public function returnRequest(): HasOne
    {
        return $this->hasOne(AssetReturnRequest::class, 'allocation_id');
    }
}
