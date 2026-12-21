<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VendorInvoice extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'vendor_invoices';

    public const STATUS_PENDING_MATCHING = 'pending_matching';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_DISCREPANCY = 'discrepancy';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING_MATCHING,
        self::STATUS_MATCHED,
        self::STATUS_DISCREPANCY,
        self::STATUS_PARTIAL,
        self::STATUS_PAID,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'tenant_id',
        'vendor_id',
        'purchase_order_id',
        'goods_receipt_note_id',
        'invoice_number',
        'invoice_date',
        'due_date',
        'subtotal',
        'tax_amount',
        'discount_amount',
        'total_amount',
        'paid_amount',
        'balance_amount',
        'status',
        'is_on_hold',
        'discrepancy_notes',
        'matching_result',
        'invoice_file_path',
        'voucher_id',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'balance_amount' => 'decimal:2',
            'is_on_hold' => 'boolean',
            'matching_result' => 'array',
            'is_demo' => 'boolean',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function goodsReceiptNote(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptNote::class, 'goods_receipt_note_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(VendorInvoiceItem::class, 'vendor_invoice_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(VendorPayment::class, 'vendor_invoice_id');
    }
}
