<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenWalletTransaction extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_wallet_transactions';

    public const TXN_RECHARGE = 'recharge';

    public const TXN_PURCHASE = 'purchase';

    public const TXN_VOID_RESTORE = 'void_restore';

    public const TXN_REFUND = 'refund';

    public const TXN_ADJUSTMENT = 'adjustment';

    protected $fillable = [
        'tenant_id',
        'wallet_id',
        'txn_type',
        'amount',
        'balance_after',
        'payment_method',
        'reference_no',
        'pos_sale_id',
        'performed_by',
        'note',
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
            'amount' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(CanteenWallet::class, 'wallet_id');
    }
}
