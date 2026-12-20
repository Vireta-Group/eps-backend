<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CanteenWeeklyPlanTemplate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_weekly_plan_templates';

    protected $fillable = [
        'tenant_id',
        'template_name',
        'plan_type',
        'notes',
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
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function templateItems(): HasMany
    {
        return $this->hasMany(CanteenWeeklyPlanTemplateItem::class, 'template_id');
    }
}
