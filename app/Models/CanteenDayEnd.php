<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenDayEnd extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_day_ends';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    protected $fillable = [
        'tenant_id',
        'day_date',
        'cash_sales',
        'wallet_sales',
        'guest_meal_income',
        'vendor_rent_income',
        'total_income',
        'raw_material_used',
        'staff_salary',
        'utility',
        'wastage_cost',
        'other_expense',
        'total_expense',
        'profit_loss',
        'profit_margin_percent',
        'system_cash_total',
        'cash_counted',
        'cash_discrepancy',
        'discrepancy_note',
        'status',
        'confirmed_by',
        'confirmed_at',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
        'confirmed_by',
    ];

    protected function casts(): array
    {
        return [
            'day_date' => 'date:Y-m-d',
            'cash_sales' => 'decimal:2',
            'wallet_sales' => 'decimal:2',
            'guest_meal_income' => 'decimal:2',
            'vendor_rent_income' => 'decimal:2',
            'total_income' => 'decimal:2',
            'raw_material_used' => 'decimal:2',
            'staff_salary' => 'decimal:2',
            'utility' => 'decimal:2',
            'wastage_cost' => 'decimal:2',
            'other_expense' => 'decimal:2',
            'total_expense' => 'decimal:2',
            'profit_loss' => 'decimal:2',
            'profit_margin_percent' => 'decimal:2',
            'system_cash_total' => 'decimal:2',
            'cash_counted' => 'decimal:2',
            'cash_discrepancy' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
