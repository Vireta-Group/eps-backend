<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventBudget extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_budgets';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SUBMITTED,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    public const WARNING_THRESHOLD = 90;

    protected $fillable = [
        'tenant_id',
        'event_id',
        'title',
        'currency',
        'contingency_percent',
        'total_estimated',
        'total_approved',
        'total_used',
        'status',
        'revision_count',
        'submitted_by',
        'submitted_at',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'locked_by',
        'locked_at',
        'warning_notified_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'contingency_percent' => 'decimal:2',
            'total_estimated' => 'decimal:2',
            'total_approved' => 'decimal:2',
            'total_used' => 'decimal:2',
            'revision_count' => 'integer',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'locked_at' => 'datetime',
            'warning_notified_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(EventBudgetItem::class, 'budget_id')->orderBy('sort_order');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(EventBudgetRevision::class, 'budget_id')->orderByDesc('revision_number');
    }

    public function isLocked(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_REJECTED], true);
    }
}
