<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CanteenMealBill extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_meal_bills';

    public const BILL_METHODS = ['fixed_monthly', 'attendance_based', 'hybrid'];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_SENT_TO_FEES = 'sent_to_fees';

    protected $fillable = [
        'tenant_id',
        'student_id',
        'bill_month',
        'bill_method',
        'meals_available',
        'meals_taken',
        'meals_missed',
        'fixed_rate',
        'per_meal_rate',
        'meal_charge',
        'absence_deduction',
        'extra_meal_charge',
        'guest_meal_charge',
        'total_amount',
        'status',
        'confirmed_at',
        'confirmed_by',
        'fee_bill_id',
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
            'bill_month' => 'date:Y-m-d',
            'meals_available' => 'integer',
            'meals_taken' => 'integer',
            'meals_missed' => 'integer',
            'fixed_rate' => 'decimal:2',
            'per_meal_rate' => 'decimal:2',
            'meal_charge' => 'decimal:2',
            'absence_deduction' => 'decimal:2',
            'extra_meal_charge' => 'decimal:2',
            'guest_meal_charge' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function billItems(): HasMany
    {
        return $this->hasMany(CanteenMealBillItem::class, 'meal_bill_id');
    }
}
