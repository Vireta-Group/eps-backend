<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenAutoRechargeSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_auto_recharge_settings';

    public const SOURCES = ['saved_card', 'bkash_autopay'];

    protected $fillable = [
        'tenant_id',
        'wallet_id',
        'trigger_below',
        'recharge_amount',
        'source',
        'is_enabled',
        'configured_by',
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
            'trigger_below' => 'decimal:2',
            'recharge_amount' => 'decimal:2',
            'is_enabled' => 'boolean',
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
