<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CanteenWeeklyPlan extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_weekly_plans';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public const PLAN_TYPES = ['residential', 'day_student'];

    protected $fillable = [
        'tenant_id',
        'plan_name',
        'plan_type',
        'week_start',
        'status',
        'estimated_cost',
        'source',
        'nutritional_checklist_done',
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
            'week_start' => 'date:Y-m-d',
            'estimated_cost' => 'decimal:2',
            'nutritional_checklist_done' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function planItems(): HasMany
    {
        return $this->hasMany(CanteenWeeklyPlanItem::class, 'weekly_plan_id');
    }
}
