<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AssetDisposal extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_disposals';

    public const TYPE_SALE = 'sale';

    public const TYPE_SCRAP_WRITE_OFF = 'scrap_write_off';

    public const TYPE_DONATION = 'donation';

    public const TYPE_EXCHANGE_TRADE_IN = 'exchange_trade_in';

    public const TYPE_TRANSFER = 'transfer';

    public const TYPE_THEFT_LOSS = 'theft_loss';

    public const TYPES = [
        self::TYPE_SALE => 'Sale',
        self::TYPE_SCRAP_WRITE_OFF => 'Scrap / Write-off',
        self::TYPE_DONATION => 'Donation',
        self::TYPE_EXCHANGE_TRADE_IN => 'Exchange / Trade-in',
        self::TYPE_TRANSFER => 'Transfer',
        self::TYPE_THEFT_LOSS => 'Theft / Loss',
    ];

    public const METHOD_AUCTION = 'auction';

    public const METHOD_DIRECT_SALE = 'direct_sale';

    public const METHOD_EMPLOYEE_PURCHASE = 'employee_purchase';

    public const METHOD_BULK_SALE = 'bulk_sale';

    public const METHOD_BEYOND_REPAIR = 'beyond_repair';

    public const METHOD_FULLY_DEPRECIATED = 'fully_depreciated';

    public const METHOD_OBSOLETE = 'obsolete';

    public const METHOD_ENVIRONMENTAL_HAZARD = 'environmental_hazard';

    public const METHOD_EDUCATIONAL_INSTITUTION = 'educational_institution';

    public const METHOD_NGO_CHARITY = 'ngo_charity';

    public const METHOD_EXCHANGE = 'exchange';

    public const METHOD_BRANCH_TRANSFER = 'branch_transfer';

    public const METHOD_ORGANIZATION_TRANSFER = 'organization_transfer';

    public const METHOD_THEFT = 'theft';

    public const METHOD_LOSS = 'loss';

    public const METHODS = [
        self::METHOD_AUCTION => 'Auction (Highest Bidder)',
        self::METHOD_DIRECT_SALE => 'Direct Sale (Fixed Price)',
        self::METHOD_EMPLOYEE_PURCHASE => 'Employee Purchase (Staff Priority)',
        self::METHOD_BULK_SALE => 'Bulk Sale (Same Category Asset)',
        self::METHOD_BEYOND_REPAIR => 'Beyond Repair',
        self::METHOD_FULLY_DEPRECIATED => 'Fully Depreciated',
        self::METHOD_OBSOLETE => 'Obsolete Technology',
        self::METHOD_ENVIRONMENTAL_HAZARD => 'Environmental Hazard',
        self::METHOD_EDUCATIONAL_INSTITUTION => 'Other Educational Institution',
        self::METHOD_NGO_CHARITY => 'NGO / Charity',
        self::METHOD_EXCHANGE => 'Exchange / Trade-in',
        self::METHOD_BRANCH_TRANSFER => 'Other Branch Transfer',
        self::METHOD_ORGANIZATION_TRANSFER => 'Other Organization Transfer',
        self::METHOD_THEFT => 'Theft',
        self::METHOD_LOSS => 'Loss',
    ];

    public const TYPE_METHODS = [
        self::TYPE_SALE => [
            self::METHOD_AUCTION,
            self::METHOD_DIRECT_SALE,
            self::METHOD_EMPLOYEE_PURCHASE,
            self::METHOD_BULK_SALE,
        ],
        self::TYPE_SCRAP_WRITE_OFF => [
            self::METHOD_BEYOND_REPAIR,
            self::METHOD_FULLY_DEPRECIATED,
            self::METHOD_OBSOLETE,
            self::METHOD_ENVIRONMENTAL_HAZARD,
        ],
        self::TYPE_DONATION => [
            self::METHOD_EDUCATIONAL_INSTITUTION,
            self::METHOD_NGO_CHARITY,
        ],
        self::TYPE_EXCHANGE_TRADE_IN => [
            self::METHOD_EXCHANGE,
        ],
        self::TYPE_TRANSFER => [
            self::METHOD_BRANCH_TRANSFER,
            self::METHOD_ORGANIZATION_TRANSFER,
        ],
        self::TYPE_THEFT_LOSS => [
            self::METHOD_THEFT,
            self::METHOD_LOSS,
        ],
    ];

    public const REASON_FULLY_DEPRECIATED = 'fully_depreciated';

    public const REASON_BEYOND_ECONOMICAL_REPAIR = 'beyond_economical_repair';

    public const REASON_OBSOLETE_TECHNOLOGY = 'obsolete_technology';

    public const REASON_PHYSICAL_DAMAGE = 'physical_damage';

    public const REASON_POLICY_DECISION = 'policy_decision';

    public const REASON_CUSTOM = 'custom';

    public const REASONS = [
        self::REASON_FULLY_DEPRECIATED => 'Fully Depreciated',
        self::REASON_BEYOND_ECONOMICAL_REPAIR => 'Beyond Economical Repair',
        self::REASON_OBSOLETE_TECHNOLOGY => 'Obsolete Technology',
        self::REASON_PHYSICAL_DAMAGE => 'Physical Damage',
        self::REASON_POLICY_DECISION => 'Policy Decision',
        self::REASON_CUSTOM => 'Custom Reason',
    ];

    public const LEVEL_ADMIN = 'admin';

    public const LEVEL_PRINCIPAL = 'principal';

    public const LEVEL_MANAGING_COMMITTEE = 'managing_committee';

    public const APPROVAL_LEVELS = [
        self::LEVEL_ADMIN => 'Admin Approval',
        self::LEVEL_PRINCIPAL => 'Principal Approval',
        self::LEVEL_MANAGING_COMMITTEE => 'Managing Committee Approval',
    ];

    public const THRESHOLD_LOW_MAX = 10000.00;

    public const THRESHOLD_MEDIUM_MAX = 50000.00;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_DEFERRED = 'deferred';

    public const STATUS_ALTERNATIVE_RECOMMENDED = 'alternative_recommended';

    public const STATUS_DISPOSED = 'disposed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_PENDING_APPROVAL => 'Pending Approval',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
        self::STATUS_DEFERRED => 'Deferred',
        self::STATUS_ALTERNATIVE_RECOMMENDED => 'Alternative Recommended',
        self::STATUS_DISPOSED => 'Disposed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    public const GAIN_LOSS_GAIN = 'gain';

    public const GAIN_LOSS_LOSS = 'loss';

    public const GAIN_LOSS_NONE = 'none';

    public const ACCOUNTING_PENDING = 'pending';

    public const ACCOUNTING_POSTED = 'posted';

    public const ACCOUNTING_NOT_REQUIRED = 'not_required';

    public const DONATION_RECIPIENT_TYPES = [
        'educational_institution' => 'Other Educational Institution',
        'ngo_charity' => 'NGO / Charity',
        'other' => 'Other',
    ];

    public const TRANSFER_DESTINATION_TYPES = [
        'branch' => 'Other Branch',
        'organization' => 'Other Organization',
    ];

    public const DOCUMENT_TYPES = [
        'sale_agreement' => 'Sale Agreement',
        'receipt' => 'Receipt',
        'donation_letter' => 'Donation Letter',
        'disposal_certificate' => 'Disposal Certificate',
    ];

    public const CHECKLIST_KEYS = [
        'asset_returned' => 'Asset Returned/Collected',
        'data_wiped' => 'Data Wiped (IT Asset)',
        'license_deactivated' => 'License Deactivated',
        'insurance_cancelled' => 'Insurance Cancelled',
        'registration_cancelled' => 'Registration Cancelled (Vehicle)',
        'photo_documentation' => 'Photo Documentation',
        'valuation_done' => 'Valuation Done',
        'approval_obtained' => 'Approval Obtained',
    ];

    protected $fillable = [
        'tenant_id',
        'asset_id',
        'disposal_number',
        'disposal_type',
        'disposal_method',
        'disposal_date',
        'reason',
        'custom_reason',
        'original_cost',
        'accumulated_depreciation',
        'current_book_value',
        'estimated_value',
        'disposal_value',
        'scrap_value',
        'gain_loss_amount',
        'gain_loss_type',
        'buyer_name',
        'buyer_contact',
        'buyer_organization',
        'buyer_address',
        'payment_method',
        'payment_date',
        'donation_recipient_name',
        'donation_recipient_type',
        'donation_recipient_contact',
        'scrap_dealer_name',
        'scrap_dealer_contact',
        'police_report_reference',
        'insurance_claim_reference',
        'insurance_claim_amount',
        'transfer_destination_type',
        'transfer_destination_name',
        'exchange_new_asset_description',
        'exchange_value',
        'related_documents',
        'supporting_evidence',
        'disposed_by',
        'witness_user_id',
        'witness_name',
        'witness_contact',
        'remarks',
        'asset_returned',
        'data_wiped',
        'license_deactivated',
        'insurance_cancelled',
        'registration_cancelled',
        'photo_documentation',
        'valuation_done',
        'approval_obtained',
        'pre_disposal_completed_at',
        'checklist_completed_by',
        'status',
        'approval_level',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'defer_review_date',
        'alternative_action',
        'disposed_at',
        'auto_post',
        'accounting_status',
        'accounting_voucher_id',
        'posted_at',
        'posted_by',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'disposal_date' => 'date:Y-m-d',
            'original_cost' => 'decimal:2',
            'accumulated_depreciation' => 'decimal:2',
            'current_book_value' => 'decimal:2',
            'estimated_value' => 'decimal:2',
            'disposal_value' => 'decimal:2',
            'scrap_value' => 'decimal:2',
            'gain_loss_amount' => 'decimal:2',
            'insurance_claim_amount' => 'decimal:2',
            'exchange_value' => 'decimal:2',
            'related_documents' => 'array',
            'supporting_evidence' => 'array',
            'payment_date' => 'date:Y-m-d',
            'asset_returned' => 'boolean',
            'data_wiped' => 'boolean',
            'license_deactivated' => 'boolean',
            'insurance_cancelled' => 'boolean',
            'registration_cancelled' => 'boolean',
            'photo_documentation' => 'boolean',
            'valuation_done' => 'boolean',
            'approval_obtained' => 'boolean',
            'auto_post' => 'boolean',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'defer_review_date' => 'date:Y-m-d',
            'disposed_at' => 'datetime',
            'posted_at' => 'datetime',
            'pre_disposal_completed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(AssetDisposalApproval::class, 'disposal_id');
    }

    public function committees(): HasMany
    {
        return $this->hasMany(AssetDisposalCommittee::class, 'disposal_id');
    }

    public function latestCommittee(): HasOne
    {
        return $this->hasOne(AssetDisposalCommittee::class, 'disposal_id')->latestOfMany();
    }

    public function accountingVoucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'accounting_voucher_id');
    }

    public function disposedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disposed_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
