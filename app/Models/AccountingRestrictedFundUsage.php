<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingRestrictedFundUsage extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_restricted_fund_usages';

    protected $fillable = [
        'tenant_id',
        'fund_id',
        'amount',
        'usage_date',
        'purpose',
        'description',
        'voucher_id',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'usage_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(AccountingRestrictedFund::class, 'fund_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'voucher_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
