<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenWalletSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_wallet_settings';

    public const FREQUENCIES = ['once', 'every_txn', 'daily'];

    protected $fillable = [
        'tenant_id',
        'min_recharge',
        'max_recharge',
        'low_balance_threshold',
        'low_balance_frequency',
        'credit_limit_allowed',
        'staff_override_allowed',
        'void_time_limit_hours',
        'receipt_print_default',
        'qr_validity_minutes',
        'rush_hour_active',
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
            'min_recharge' => 'decimal:2',
            'max_recharge' => 'decimal:2',
            'low_balance_threshold' => 'decimal:2',
            'credit_limit_allowed' => 'decimal:2',
            'void_time_limit_hours' => 'integer',
            'receipt_print_default' => 'boolean',
            'qr_validity_minutes' => 'integer',
            'rush_hour_active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
