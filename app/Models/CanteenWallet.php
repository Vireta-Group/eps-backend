<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CanteenWallet extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_wallets';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'tenant_id',
        'wallet_id',
        'student_id',
        'user_id',
        'balance',
        'status',
        'last_transaction_at',
        'card_number',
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
            'balance' => 'decimal:2',
            'last_transaction_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(CanteenWalletTransaction::class, 'wallet_id');
    }

    public function recharges(): HasMany
    {
        return $this->hasMany(CanteenWalletRecharge::class, 'wallet_id');
    }

    public function autoRecharge(): HasOne
    {
        return $this->hasOne(CanteenAutoRechargeSetting::class, 'wallet_id');
    }

    public function limits(): HasOne
    {
        return $this->hasOne(CanteenWalletLimit::class, 'wallet_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(CanteenWalletRefund::class, 'wallet_id');
    }

    public function posSales(): HasMany
    {
        return $this->hasMany(CanteenPosSale::class, 'wallet_id');
    }

    /**
     * Holder এর নাম (Student বা Staff)।
     */
    public function getHolderNameAttribute(): ?string
    {
        return $this->student?->name_bn ?? $this->user?->name_bn ?? $this->user?->name_en;
    }
}
