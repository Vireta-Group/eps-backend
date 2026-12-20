<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenSaleVoid extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_sale_voids';

    protected $fillable = [
        'tenant_id',
        'pos_sale_id',
        'reason',
        'voided_by',
        'wallet_restored',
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
            'wallet_restored' => 'decimal:2',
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

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }
}
