<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetMaintenanceCostEstimate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_maintenance_cost_estimates';

    public const LEVEL_MAINTENANCE_HEAD = 'maintenance_head';

    public const LEVEL_ADMIN = 'admin';

    public const LEVEL_PRINCIPAL = 'principal';

    public const APPROVAL_LEVELS = [
        self::LEVEL_MAINTENANCE_HEAD => 'Maintenance Head',
        self::LEVEL_ADMIN => 'Admin',
        self::LEVEL_PRINCIPAL => 'Principal',
    ];

    public const THRESHOLD_MAINTENANCE_HEAD_MAX = 5000.00;

    public const THRESHOLD_ADMIN_MAX = 25000.00;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REAPPROVAL_REQUIRED = 'reapproval_required';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending Approval',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
        self::STATUS_REAPPROVAL_REQUIRED => 'Re-approval Required',
    ];

    protected $fillable = [
        'tenant_id',
        'request_id',
        'estimate_number',
        'labor_cost',
        'parts_cost',
        'transportation_cost',
        'other_cost',
        'estimated_total',
        'notes',
        'status',
        'required_approval_level',
        'is_emergency_post_approval',
        'previous_estimate_id',
        'is_reapproval',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'labor_cost' => 'decimal:2',
            'parts_cost' => 'decimal:2',
            'transportation_cost' => 'decimal:2',
            'other_cost' => 'decimal:2',
            'estimated_total' => 'decimal:2',
            'is_emergency_post_approval' => 'boolean',
            'is_reapproval' => 'boolean',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceRequest::class, 'request_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(AssetMaintenanceCostApproval::class, 'estimate_id');
    }

    public function previousEstimate(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_estimate_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
