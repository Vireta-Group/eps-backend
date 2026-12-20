<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenMealBillItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_meal_bill_items';

    protected $fillable = [
        'tenant_id',
        'meal_bill_id',
        'meal_date',
        'meal_type',
        'status',
        'amount',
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
            'meal_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function mealBill(): BelongsTo
    {
        return $this->belongsTo(CanteenMealBill::class, 'meal_bill_id');
    }
}
