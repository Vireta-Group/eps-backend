<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LateFineSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'late_fine_settings';

    public const CALC_FIXED_DAILY = 'fixed_daily';

    public const CALC_PERCENTAGE_DAILY = 'percentage_daily';

    public const CALC_SLAB_BASED = 'slab_based';

    public const APPLIES_TUITION_ONLY = 'tuition_only';

    public const APPLIES_ALL_FEES = 'all_fees';

    public const CAP_NONE = 'none';

    public const CAP_FIXED = 'fixed';

    public const CAP_PERCENTAGE = 'percentage';

    protected $fillable = [
        'tenant_id',
        'calc_type',
        'daily_rate',
        'daily_percentage',
        'slabs',
        'applies_to',
        'grace_period_days',
        'count_weekends',
        'count_holidays',
        'cap_type',
        'cap_value',
        'notify_on_cap',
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
            'daily_rate' => 'decimal:2',
            'daily_percentage' => 'decimal:2',
            'slabs' => 'array',
            'grace_period_days' => 'integer',
            'count_weekends' => 'boolean',
            'count_holidays' => 'boolean',
            'cap_value' => 'decimal:2',
            'notify_on_cap' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
