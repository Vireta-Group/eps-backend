<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class EmergencyDrill extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_drills';

    public const TYPES = [
        'fire' => 'Fire Drill',
        'earthquake' => 'Earthquake Drill',
        'security_lockdown' => 'Security Lockdown Drill',
        'medical' => 'Medical Emergency Drill',
        'evacuation' => 'Evacuation Drill',
        'combined' => 'Combined Drill',
    ];

    public const STATUSES = ['scheduled', 'in_progress', 'completed', 'cancelled'];

    public const ISSUES = [
        'slow_response' => 'Slow Response',
        'blocking_exit_routes' => 'Blocking of Exit Routes',
        'equipment_not_found' => 'Equipment Not Found',
        'communication_breakdown' => 'Communication Breakdown',
        'unruly_behavior' => 'Unruly Behavior',
    ];

    protected $fillable = [
        'tenant_id',
        'drill_code',
        'drill_type',
        'title',
        'scheduled_at',
        'is_announced',
        'coordinator_id',
        'coordinator_name',
        'observers',
        'expected_duration_minutes',
        'participating_groups',
        'location',
        'status',
        'started_at',
        'ended_at',
        'actual_duration_minutes',
        'evacuation_time_seconds',
        'assembly_completion_time_seconds',
        'all_clear_signal_time_seconds',
        'headcount_accuracy_percent',
        'reminder_sent_at',
        'cancellation_reason',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'is_announced' => 'boolean',
            'observers' => 'array',
            'participating_groups' => 'array',
            'expected_duration_minutes' => 'integer',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'actual_duration_minutes' => 'integer',
            'evacuation_time_seconds' => 'integer',
            'assembly_completion_time_seconds' => 'integer',
            'all_clear_signal_time_seconds' => 'integer',
            'headcount_accuracy_percent' => 'float',
            'reminder_sent_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function coordinator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coordinator_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function evaluation(): HasOne
    {
        return $this->hasOne(EmergencyDrillEvaluation::class, 'drill_id');
    }

    public function actionItems(): HasMany
    {
        return $this->hasMany(EmergencyDrillActionItem::class, 'drill_id');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(EmergencyDrillCertificate::class, 'drill_id');
    }
}
