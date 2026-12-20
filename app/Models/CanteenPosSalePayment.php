<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenPosSalePayment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_pos_sale_payments';

    protected $fillable = [
        'tenant_id',
        'pos_sale_id',
        'payment_method',
        'wallet_id',
        'amount',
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
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function posSale(): BelongsTo
    {
        return $this->belongsTo(CanteenPosSale::class, 'pos_sale_id');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(CanteenWallet::class, 'wallet_id');
    }
}
