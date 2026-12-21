<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingPettyCashFund extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_petty_cash_funds';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_INACTIVE];

    protected $fillable = [
        'tenant_id',
        'name',
        'custodian_id',
        'account_id',
        'imprest_amount',
        'replenishment_limit',
        'current_balance',
        'opening_voucher_id',
        'status',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'imprest_amount' => 'decimal:2',
            'replenishment_limit' => 'decimal:2',
            'current_balance' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function custodian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'custodian_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function openingVoucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'opening_voucher_id');
    }

    public function requests(): HasMany
    {
        return $this->hasMany(AccountingPettyCashRequest::class, 'fund_id');
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(AccountingPettyCashVoucher::class, 'fund_id');
    }

    public function replenishments(): HasMany
    {
        return $this->hasMany(AccountingPettyCashReplenishment::class, 'fund_id');
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(AccountingPettyCashReconciliation::class, 'fund_id');
    }
}
