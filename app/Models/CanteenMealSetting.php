<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenMealSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_meal_settings';

    public const BILLING_METHODS = ['fixed_monthly', 'attendance_based', 'hybrid'];

    protected $fillable = [
        'tenant_id',
        'billing_method',
        'fixed_monthly_rate',
        'per_meal_rate',
        'absence_deduction_per_meal',
        'absence_chargeable',
        'guest_meal_price',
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
            'fixed_monthly_rate' => 'decimal:2',
            'per_meal_rate' => 'decimal:2',
            'absence_deduction_per_meal' => 'decimal:2',
            'absence_chargeable' => 'boolean',
            'guest_meal_price' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
