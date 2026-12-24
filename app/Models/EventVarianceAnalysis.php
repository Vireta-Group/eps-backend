<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventVarianceAnalysis extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_variance_analyses';

    public const TYPE_ON_BUDGET = 'on_budget';

    public const TYPE_UNDER_BUDGET = 'under_budget';

    public const TYPE_OVER_BUDGET = 'over_budget';

    public const TYPES = [self::TYPE_ON_BUDGET, self::TYPE_UNDER_BUDGET, self::TYPE_OVER_BUDGET];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'budget_item_id',
        'category',
        'budget_amount',
        'actual_amount',
        'variance_amount',
        'variance_percent',
        'variance_type',
        'variance_reason',
        'lesson_learned',
        'action_plan',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'budget_amount' => 'decimal:2',
            'actual_amount' => 'decimal:2',
            'variance_amount' => 'decimal:2',
            'variance_percent' => 'decimal:2',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function budgetItem(): BelongsTo
    {
        return $this->belongsTo(EventBudgetItem::class, 'budget_item_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
