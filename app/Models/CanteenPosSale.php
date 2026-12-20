<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CanteenPosSale extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_pos_sales';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled'; // payment এর আগে

    public const STATUS_VOIDED = 'voided'; // payment এর পরে

    public const PAYMENT_METHODS = ['wallet', 'cash', 'mixed', 'split'];

    public const CUSTOMER_TYPES = ['student', 'staff', 'visitor', 'anonymous'];

    public const SALE_MODES = ['normal', 'quick', 'rush'];

    protected $fillable = [
        'tenant_id',
        'receipt_number',
        'cashier_id',
        'wallet_id',
        'customer_type',
        'customer_name',
        'parent_sale_id',
        'sale_mode',
        'subtotal',
        'discount',
        'tax',
        'total_amount',
        'payment_method',
        'wallet_paid',
        'cash_paid',
        'change_given',
        'status',
        'note',
        'receipt_printed',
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
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'wallet_paid' => 'decimal:2',
            'cash_paid' => 'decimal:2',
            'change_given' => 'decimal:2',
            'receipt_printed' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(CanteenWallet::class, 'wallet_id');
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(CanteenPosSaleItem::class, 'pos_sale_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CanteenPosSalePayment::class, 'pos_sale_id');
    }

    public function voidRecord(): HasOne
    {
        return $this->hasOne(CanteenSaleVoid::class, 'pos_sale_id');
    }
}
