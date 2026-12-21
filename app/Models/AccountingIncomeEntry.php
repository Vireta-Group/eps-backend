<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingIncomeEntry extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_income_entries';

    public const KIND_DONATION = 'donation';

    public const KIND_GOVERNMENT_GRANT = 'government_grant';

    public const KIND_BANK_INTEREST = 'bank_interest';

    public const KIND_EVENT = 'event';

    public const KIND_CUSTOM = 'custom';

    public const KIND_OTHER = 'other';

    public const KINDS = [
        self::KIND_DONATION,
        self::KIND_GOVERNMENT_GRANT,
        self::KIND_BANK_INTEREST,
        self::KIND_EVENT,
        self::KIND_CUSTOM,
        self::KIND_OTHER,
    ];

    public const DONATION_TYPE_GENERAL = 'general';

    public const DONATION_TYPE_RESTRICTED = 'restricted';

    public const DONATION_TYPE_SCHOLARSHIP = 'scholarship_fund';

    public const DONATION_TYPE_INFRASTRUCTURE = 'infrastructure_fund';

    public const DONATION_TYPE_CUSTOM = 'custom_purpose';

    public const DONATION_TYPES = [
        self::DONATION_TYPE_GENERAL,
        self::DONATION_TYPE_RESTRICTED,
        self::DONATION_TYPE_SCHOLARSHIP,
        self::DONATION_TYPE_INFRASTRUCTURE,
        self::DONATION_TYPE_CUSTOM,
    ];

    public const EVENT_INCOME_TYPES = ['ticket_sale', 'stall_rent', 'sponsorship', 'registration_fee'];

    protected $fillable = [
        'tenant_id',
        'income_kind',
        'income_category_id',
        'income_account_id',
        'received_in_account_id',
        'amount',
        'tds_amount',
        'tds_account_id',
        'entry_date',
        'payment_method',
        'receipt_number',
        'reference_number',
        'donor_name',
        'donor_info',
        'donation_type',
        'fund_id',
        'grant_authority',
        'grant_purpose',
        'documentation_path',
        'utilization_amount',
        'utilization_report',
        'utilization_submitted_at',
        'event_name',
        'event_income_type',
        'bank_account_id',
        'recurring_income_id',
        'voucher_id',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'tds_amount' => 'decimal:2',
            'utilization_amount' => 'decimal:2',
            'entry_date' => 'date:Y-m-d',
            'utilization_submitted_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function incomeCategory(): BelongsTo
    {
        return $this->belongsTo(AccountingIncomeCategory::class, 'income_category_id');
    }

    public function incomeAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'income_account_id');
    }

    public function receivedInAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'received_in_account_id');
    }

    public function tdsAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'tds_account_id');
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(AccountingRestrictedFund::class, 'fund_id');
    }

    public function recurringIncome(): BelongsTo
    {
        return $this->belongsTo(AccountingRecurringIncome::class, 'recurring_income_id');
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
