<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VehicleRentContract extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'vehicle_rent_contracts';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'tenant_id',
        'contract_number',
        'renter_name',
        'renter_phone',
        'renter_address',
        'vehicle_id',
        'rent_start_date',
        'rent_end_date',
        'monthly_rent_amount',
        'security_deposit',
        'agreement_path',
        'payment_day',
        'status',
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
            'rent_start_date' => 'date:Y-m-d',
            'rent_end_date' => 'date:Y-m-d',
            'monthly_rent_amount' => 'decimal:2',
            'security_deposit' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(TransportRentInvoice::class, 'contract_id');
    }
}
