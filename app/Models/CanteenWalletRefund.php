<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenWalletRefund extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_wallet_refunds';

    public const REASONS = ['tc_leave', 'year_end', 'wallet_close', 'system_error'];

    public const STATUSES = ['pending', 'approved', 'paid', 'rejected'];

    public const METHODS = ['cash', 'bank_transfer', 'bkash', 'nagad'];

    protected $fillable = [
        'tenant_id',
        'wallet_id',
        'reason',
        'requested_amount',
        'refunded_amount',
        'refund_method',
        'status',
        'notes',
        'approved_by',
        'approved_at',
        'paid_at',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
        'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'requested_amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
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

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
