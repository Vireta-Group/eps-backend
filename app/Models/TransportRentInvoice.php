<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransportRentInvoice extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'transport_rent_invoices';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_OVERDUE = 'overdue';

    protected $fillable = [
        'tenant_id',
        'contract_id',
        'invoice_number',
        'invoice_date',
        'period_year',
        'period_month',
        'amount',
        'due_date',
        'paid_amount',
        'paid_at',
        'payment_method',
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
            'invoice_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'due_date' => 'date:Y-m-d',
            'paid_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(VehicleRentContract::class, 'contract_id');
    }
}
