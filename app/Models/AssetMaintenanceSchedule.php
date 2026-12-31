<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetMaintenanceSchedule extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_maintenance_schedules';

    public const FREQUENCY_DAILY = 'daily';

    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_QUARTERLY = 'quarterly';

    public const FREQUENCY_SEMI_ANNUAL = 'semi_annual';

    public const FREQUENCY_ANNUAL = 'annual';

    public const FREQUENCY_CUSTOM_INTERVAL = 'custom_interval';

    public const FREQUENCY_USAGE_BASED = 'usage_based';

    public const FREQUENCIES = [
        self::FREQUENCY_DAILY => 'Daily',
        self::FREQUENCY_WEEKLY => 'Weekly',
        self::FREQUENCY_MONTHLY => 'Monthly',
        self::FREQUENCY_QUARTERLY => 'Quarterly',
        self::FREQUENCY_SEMI_ANNUAL => 'Semi-annual',
        self::FREQUENCY_ANNUAL => 'Annual',
        self::FREQUENCY_CUSTOM_INTERVAL => 'Custom Interval (Every X Days)',
        self::FREQUENCY_USAGE_BASED => 'Usage Based (Every X km or X hours)',
    ];

    public const ASSIGNMENT_INTERNAL = 'internal_staff';

    public const ASSIGNMENT_EXTERNAL = 'external_vendor';

    public const ASSIGNMENT_TYPES = [
        self::ASSIGNMENT_INTERNAL => 'Internal Staff',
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

    public const USAGE_KM = 'km';

    public const USAGE_HOURS = 'hours';

    public const USAGE_METRICS = [
        self::USAGE_KM => 'Kilometers (km)',
        self::USAGE_HOURS => 'Hours',
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUSES = [
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_PAUSED => 'Paused',
    ];

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'category_id',
        'schedule_number',
        'task_name',
        'description',
        'frequency',
        'day_of_week',
        'day_of_month',
        'custom_interval_days',
        'usage_metric',
        'usage_interval',
        'current_usage',
        'last_usage_recorded_at',
        'estimated_duration_hours',
        'assignment_type',
        'assigned_user_id',
        'assigned_vendor_id',
        'assigned_name',
        'estimated_cost',
        'checklist',
        'tools_required',
        'priority',
        'service_interruption',
        'interruption_details',
        'next_due_date',
        'last_completed_date',
        'last_work_order_id',
        'status',
        'due_processed_at',
        'overdue_notified_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'day_of_month' => 'integer',
            'custom_interval_days' => 'integer',
            'usage_interval' => 'decimal:2',
            'current_usage' => 'decimal:2',
            'last_usage_recorded_at' => 'datetime',
            'estimated_duration_hours' => 'decimal:2',
            'estimated_cost' => 'decimal:2',
            'checklist' => 'array',
            'tools_required' => 'array',
            'service_interruption' => 'boolean',
            'next_due_date' => 'date:Y-m-d',
            'last_completed_date' => 'date:Y-m-d',
            'due_processed_at' => 'datetime',
            'overdue_notified_at' => 'datetime',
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

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'category_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function assignedVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'assigned_vendor_id');
    }

    public function workOrders(): HasMany
    {
        return $this->hasMany(AssetMaintenanceRequest::class, 'schedule_id');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(AssetMaintenanceCertificate::class, 'schedule_id');
    }
}
