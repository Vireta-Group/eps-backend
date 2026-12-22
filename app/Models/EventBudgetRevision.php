<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventBudgetRevision extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_budget_revisions';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id',
        'budget_id',
        'event_id',
        'revision_number',
        'reason',
        'change_summary',
        'previous_total',
        'new_total',
        'difference',
        'previous_snapshot',
        'proposed_snapshot',
        'status',
        'requested_by',
        'requested_at',
        'reviewed_by',
        'reviewed_at',
        'review_comments',
    ];

    protected function casts(): array
    {
        return [
            'revision_number' => 'integer',
            'previous_total' => 'decimal:2',
            'new_total' => 'decimal:2',
            'difference' => 'decimal:2',
            'previous_snapshot' => 'array',
            'proposed_snapshot' => 'array',
            'requested_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(EventBudget::class, 'budget_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }
}
