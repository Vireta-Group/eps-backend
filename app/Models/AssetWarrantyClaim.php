<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetWarrantyClaim extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_warranty_claims';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_SUBMITTED => 'Submitted',
        self::STATUS_IN_PROGRESS => 'In Progress',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
        self::STATUS_COMPLETED => 'Completed',
    ];

    public const OPEN_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_SUBMITTED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_APPROVED,
    ];

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'claim_number',
        'claim_date',
        'issue_description',
        'claim_status',
        'repair_under_warranty',
        'resolution',
        'resolved_at',
        'documents',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'claim_date' => 'date:Y-m-d',
            'repair_under_warranty' => 'boolean',
            'resolved_at' => 'datetime',
            'documents' => 'array',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(AssetWarrantyClaimHistory::class, 'claim_id')->orderBy('created_at');
    }
}
