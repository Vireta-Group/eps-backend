<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetMaintenanceCostApproval extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_maintenance_cost_approvals';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
    ];

    protected $fillable = [
        'tenant_id',
        'estimate_id',
        'request_id',
        'approval_level',
        'amount',
        'status',
        'is_reapproval',
        'approved_by',
        'approved_at',
        'comments',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'is_reapproval' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceCostEstimate::class, 'estimate_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceRequest::class, 'request_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
