<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryPurchaseRequest extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_purchase_requests';

    public const STATUS_PENDING = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'tenant_id',
        'request_number',
        'recommendation_id',
        'requested_by',
        'requested_at',
        'priority',
        'status',
        'total_estimated_cost',
        'notes',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'sent_to_procurement_at',
        'procurement_reference',
        'completed_at',
        'received_by',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'total_estimated_cost' => 'decimal:2',
            'approved_at' => 'datetime',
            'sent_to_procurement_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function recommendation(): BelongsTo
    {
        return $this->belongsTo(LibraryPurchaseRecommendation::class, 'recommendation_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(LibraryPurchaseRequestItem::class, 'purchase_request_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
