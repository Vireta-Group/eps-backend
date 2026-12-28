<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniDonation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donations';

    public const TYPE_ONE_TIME = 'one_time';

    public const TYPE_RECURRING = 'recurring';

    public const TYPE_IN_KIND = 'in_kind';

    public const TYPES = [
        self::TYPE_ONE_TIME => 'One-time Donation',
        self::TYPE_RECURRING => 'Recurring Donation',
        self::TYPE_IN_KIND => 'In-kind Donation',
    ];

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_QUARTERLY = 'quarterly';

    public const FREQUENCY_ANNUAL = 'annual';

    public const FREQUENCIES = [
        self::FREQUENCY_MONTHLY => 'Monthly',
        self::FREQUENCY_QUARTERLY => 'Quarterly',
        self::FREQUENCY_ANNUAL => 'Annual',
    ];

    public const METHOD_BKASH = 'bkash';

    public const METHOD_NAGAD = 'nagad';

    public const METHOD_ROCKET = 'rocket';

    public const METHOD_CARD = 'card';

    public const METHOD_BANK_TRANSFER = 'bank_transfer';

    public const METHOD_PAYPAL = 'paypal';

    public const METHOD_IN_KIND = 'in_kind';

    public const PAYMENT_METHODS = [
        self::METHOD_BKASH => 'bKash',
        self::METHOD_NAGAD => 'Nagad',
        self::METHOD_ROCKET => 'Rocket',
        self::METHOD_CARD => 'Credit/Debit Card',
        self::METHOD_BANK_TRANSFER => 'Bank Transfer',
        self::METHOD_PAYPAL => 'PayPal (International)',
        self::METHOD_IN_KIND => 'In-kind',
    ];

    public const ONLINE_METHODS = [
        self::METHOD_BKASH,
        self::METHOD_NAGAD,
        self::METHOD_ROCKET,
        self::METHOD_CARD,
        self::METHOD_BANK_TRANSFER,
        self::METHOD_PAYPAL,
    ];

    public const PAYMENT_STATUS_PENDING = 'pending';

    public const PAYMENT_STATUS_PAID = 'paid';

    public const PAYMENT_STATUS_FAILED = 'failed';

    public const PAYMENT_STATUS_CANCELLED = 'cancelled';

    public const PAYMENT_STATUSES = [
        self::PAYMENT_STATUS_PENDING => 'Pending',
        self::PAYMENT_STATUS_PAID => 'Paid',
        self::PAYMENT_STATUS_FAILED => 'Failed',
        self::PAYMENT_STATUS_CANCELLED => 'Cancelled',
    ];

    public const IN_KIND_BOOKS = 'books';

    public const IN_KIND_EQUIPMENT = 'equipment';

    public const IN_KIND_FURNITURE = 'furniture';

    public const IN_KIND_OTHER = 'other';

    public const IN_KIND_CATEGORIES = [
        self::IN_KIND_BOOKS => 'Books',
        self::IN_KIND_EQUIPMENT => 'Equipment',
        self::IN_KIND_FURNITURE => 'Furniture',
        self::IN_KIND_OTHER => 'Other',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'alumni_id',
        'account_id',
        'donation_number',
        'donor_name',
        'donor_email',
        'donor_mobile',
        'organization',
        'batch_year',
        'message',
        'is_anonymous',
        'is_corporate',
        'company_name',
        'company_registration_number',
        'authorized_person_name',
        'authorized_person_designation',
        'authorized_person_email',
        'authorized_person_mobile',
        'agreement_reference',
        'agreement_document_url',
        'donation_type',
        'recurring_frequency',
        'recurring_id',
        'in_kind_category',
        'in_kind_description',
        'estimated_value',
        'amount',
        'payment_method',
        'transaction_id',
        'payment_status',
        'status',
        'paid_at',
        'tax_exemption_applicable',
        'tax_number',
        'donor_tin',
        'accounting_sync_status',
        'accounting_sync_error',
        'accounting_income_entry_id',
        'accounting_fund_id',
        'notes',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'batch_year' => 'integer',
            'is_anonymous' => 'boolean',
            'is_corporate' => 'boolean',
            'estimated_value' => 'decimal:2',
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'tax_exemption_applicable' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AlumniDonationCampaign::class, 'campaign_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'account_id');
    }

    public function accountingIncomeEntry(): BelongsTo
    {
        return $this->belongsTo(AccountingIncomeEntry::class, 'accounting_income_entry_id');
    }

    public function accountingFund(): BelongsTo
    {
        return $this->belongsTo(AccountingRestrictedFund::class, 'accounting_fund_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(AlumniDonationReceipt::class, 'donation_id');
    }

    public function duplicateRequests(): HasMany
    {
        return $this->hasMany(AlumniDonationDuplicateReceiptRequest::class, 'donation_id');
    }

    public function taxCertificates(): HasMany
    {
        return $this->hasMany(AlumniDonationTaxCertificate::class, 'donation_id');
    }
}
