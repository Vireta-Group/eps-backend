<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenWalletRecharge extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_wallet_recharges';

    public const SOURCES = ['counter', 'online', 'bulk', 'auto'];

    public const METHODS = ['cash', 'bkash', 'nagad', 'card', 'bank_transfer'];

    protected $fillable = [
        'tenant_id',
        'wallet_id',
        'amount',
        'payment_method',
        'reference_no',
        'source',
        'recharged_by',
        'parent_user_id',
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

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(CanteenWallet::class, 'wallet_id');
    }
}
