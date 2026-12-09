<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DriverSalaryComponent extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'driver_salary_components';

    protected $fillable = [
        'tenant_id',
        'driver_id',
        'basic_salary',
        'trip_allowance_per_trip',
        'fuel_allowance_monthly',
        'mobile_allowance_monthly',
        'overtime_rate_per_trip',
        'night_allowance_per_trip',
        'festival_bonus',
        'advance_recovery_monthly',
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
            'basic_salary' => 'decimal:2',
            'trip_allowance_per_trip' => 'decimal:2',
            'fuel_allowance_monthly' => 'decimal:2',
            'mobile_allowance_monthly' => 'decimal:2',
            'overtime_rate_per_trip' => 'decimal:2',
            'night_allowance_per_trip' => 'decimal:2',
            'festival_bonus' => 'decimal:2',
            'advance_recovery_monthly' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }
}
