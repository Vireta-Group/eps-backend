<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventBudgetItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_budget_items';

    protected $fillable = [
        'tenant_id',
        'budget_id',
        'event_id',
        'category',
        'sub_item_name',
        'description',
        'estimated_amount',
        'approved_amount',
        'actual_amount',
        'sort_order',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'estimated_amount' => 'decimal:2',
            'approved_amount' => 'decimal:2',
            'actual_amount' => 'decimal:2',
            'sort_order' => 'integer',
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

    public function effectiveApproved(): float
    {
        return $this->approved_amount !== null
            ? (float) $this->approved_amount
            : (float) $this->estimated_amount;
    }
}
