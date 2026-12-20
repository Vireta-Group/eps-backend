<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenGuestMeal extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_guest_meals';

    public const BOOKING_TYPES = ['pre_booked', 'walk_in'];

    public const PAYMENT_METHODS = ['cash', 'host_wallet'];

    protected $fillable = [
        'tenant_id',
        'guest_name',
        'host_student_id',
        'meal_type',
        'meal_date',
        'number_of_guests',
        'special_requirement',
        'booking_type',
        'per_guest_price',
        'total_amount',
        'payment_method',
        'wallet_id',
        'payment_status',
        'receipt_number',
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
            'number_of_guests' => 'integer',
            'per_guest_price' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function hostStudent(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'host_student_id');
    }
}
