<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenVendorRentInvoice extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_vendor_rent_invoices';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_OVERDUE = 'overdue';

    public const STATUS_CANCELLED = 'cancelled';

    public const PAYMENT_METHODS = ['cash', 'bank_transfer', 'bkash', 'nagad'];

    protected $fillable = [
        'tenant_id',
        'contract_id',
        'invoice_number',
        'invoice_month',
        'rent_amount',
        'penalty_amount',
        'total_amount',
        'due_date',
        'status',
        'paid_date',
        'payment_method',
        'payment_reference',
        'emailed_at',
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
            'invoice_month' => 'date:Y-m-d',
            'rent_amount' => 'decimal:2',
            'penalty_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'due_date' => 'date:Y-m-d',
            'paid_date' => 'date:Y-m-d',
            'emailed_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(CanteenVendorContract::class, 'contract_id');
    }
}
