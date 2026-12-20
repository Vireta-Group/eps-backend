<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenWeeklyPlanItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_weekly_plan_items';

    protected $fillable = [
        'tenant_id',
        'weekly_plan_id',
        'day_of_week',
        'meal_type',
        'item_id',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function weeklyPlan(): BelongsTo
    {
        return $this->belongsTo(CanteenWeeklyPlan::class, 'weekly_plan_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CanteenItem::class, 'item_id');
    }
}
