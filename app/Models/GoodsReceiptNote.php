<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GoodsReceiptNote extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'goods_receipt_notes';

    protected $fillable = [
        'tenant_id',
        'vendor_id',
        'purchase_order_id',
        'grn_number',
        'receipt_date',
        'received_by',
        'condition',
        'delivery_note_number',
        'total_amount',
        'payable_voucher_id',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'receipt_date' => 'date:Y-m-d',
            'total_amount' => 'decimal:2',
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

    public function items(): HasMany
    {
        return $this->hasMany(GoodsReceiptNoteItem::class, 'goods_receipt_note_id');
    }

    public function payableVoucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'payable_voucher_id');
    }
}
