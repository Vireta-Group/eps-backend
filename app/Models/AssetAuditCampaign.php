<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetAuditCampaign extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_audit_campaigns';

    public const STATUS_PLANNED = 'planned';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PLANNED => 'Planned',
        self::STATUS_IN_PROGRESS => 'In Progress',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'audit_number',
        'title',
        'audit_year',
        'start_date',
        'end_date',
        'scope_filters',
        'instructions',
        'status',
        'asset_list_generated_at',
        'expected_asset_count',
        'verified_count',
        'present_but_damaged_count',
        'missing_count',
        'extra_count',
        'pending_count',
        'started_at',
        'started_by',
        'completed_at',
        'completed_by',
        'certificate_number',
        'certificate_issued_date',
        'certificate_generated_at',
        'certificate_summary',
        'certificate_file_path',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'audit_year' => 'integer',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'scope_filters' => 'array',
            'expected_asset_count' => 'integer',
            'verified_count' => 'integer',
            'present_but_damaged_count' => 'integer',
            'missing_count' => 'integer',
            'extra_count' => 'integer',
            'pending_count' => 'integer',
            'asset_list_generated_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'certificate_issued_date' => 'date:Y-m-d',
            'certificate_generated_at' => 'datetime',
            'certificate_summary' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(AssetAuditItem::class, 'campaign_id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(AssetAuditAdjustment::class, 'campaign_id');
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
