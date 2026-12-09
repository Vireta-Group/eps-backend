<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransportExpense extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'transport_expenses';

    public const EXPENSE_TYPES = [
        'fuel', 'maintenance', 'driver_salary', 'helper_salary', 'vehicle_rent',
        'toll', 'parking', 'traffic_fine', 'tyre_battery', 'insurance_premium',
        'registration_renewal', 'washing', 'depreciation', 'custom',
    ];

    protected $fillable = [
        'tenant_id',
        'expense_type',
        'custom_category',
        'vehicle_id',
        'route_id',
        'driver_id',
        'expense_date',
        'amount',
        'description',
        'vendor',
        'receipt_path',
        'deduct_from_driver',
        'source',
        'source_reference_id',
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
            'expense_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'deduct_from_driver' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'route_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }
}
