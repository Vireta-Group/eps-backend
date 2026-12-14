<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelUtilityBill extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_utility_bills';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const UTILITY_TYPES = ['electricity', 'water', 'gas', 'internet', 'generator'];

    protected $fillable = [
        'tenant_id',
        'building_id',
        'utility_type',
        'bill_year',
        'bill_month',
        'opening_reading',
        'closing_reading',
        'units_consumed',
        'rate_per_unit',
        'amount',
        'invoice_path',
        'payment_method',
        'paid_at',
        'status',
        'per_head_allocation',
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
            'opening_reading' => 'decimal:2',
            'closing_reading' => 'decimal:2',
            'units_consumed' => 'decimal:2',
            'rate_per_unit' => 'decimal:2',
            'amount' => 'decimal:2',
            'per_head_allocation' => 'decimal:2',
            'paid_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(HostelBuilding::class, 'building_id');
    }
}
