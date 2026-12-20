<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenWalletLimit extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_wallet_limits';

    protected $fillable = [
        'tenant_id',
        'wallet_id',
        'daily_limit',
        'category_limits',
        'time_limits',
        'low_balance_threshold',
        'purchase_blocked_outside_time',
        'emergency_override',
        'set_by',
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
            'daily_limit' => 'decimal:2',
            'category_limits' => 'array',
            'time_limits' => 'array',
            'low_balance_threshold' => 'decimal:2',
            'purchase_blocked_outside_time' => 'boolean',
            'emergency_override' => 'boolean',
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
