<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DriverPayslip extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'driver_payslips';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_GENERATED = 'generated';

    public const STATUS_PAID = 'paid';

    protected $fillable = [
        'tenant_id',
        'driver_id',
        'payslip_number',
        'payslip_year',
        'payslip_month',
        'trips_completed',
        'extra_trips',
        'night_trips',
        'basic_salary',
        'trip_allowance',
        'fuel_allowance',
        'mobile_allowance',
        'overtime_pay',
        'night_allowance',
        'festival_bonus',
        'attendance_deduction',
        'traffic_fine_deduction',
        'advance_recovery',
        'gross_salary',
        'total_deductions',
        'net_salary',
        'status',
        'paid_at',
        'paid_by',
        'payment_method',
        'payment_reference',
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
            'trip_allowance' => 'decimal:2',
            'fuel_allowance' => 'decimal:2',
            'mobile_allowance' => 'decimal:2',
            'overtime_pay' => 'decimal:2',
            'night_allowance' => 'decimal:2',
            'festival_bonus' => 'decimal:2',
            'attendance_deduction' => 'decimal:2',
            'traffic_fine_deduction' => 'decimal:2',
            'advance_recovery' => 'decimal:2',
            'gross_salary' => 'decimal:2',
            'total_deductions' => 'decimal:2',
            'net_salary' => 'decimal:2',
            'paid_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }
}
