<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingExpense extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_expenses';

    public const TYPE_SALARY = 'salary';

    public const TYPE_UTILITY = 'utility';

    public const TYPE_MAINTENANCE = 'maintenance';

    public const TYPE_ACADEMIC = 'academic';

    public const TYPE_ADMINISTRATIVE = 'administrative';

    public const TYPE_PETTY_CASH = 'petty_cash';

    public const TYPE_OTHER = 'other';

    public const TYPES = [
        self::TYPE_SALARY,
        self::TYPE_UTILITY,
        self::TYPE_MAINTENANCE,
        self::TYPE_ACADEMIC,
        self::TYPE_ADMINISTRATIVE,
        self::TYPE_PETTY_CASH,
        self::TYPE_OTHER,
    ];

    public const UTILITY_CATEGORIES = ['electricity', 'water', 'gas', 'internet', 'phone'];

    public const MAINTENANCE_TYPES = [
        'building',
        'equipment',
        'vehicle',
        'computer_it',
        'furniture',
        'plumbing_electrical',
    ];

    public const ACADEMIC_CATEGORIES = [
        'textbook_reference',
        'laboratory_consumables',
        'stationery_office',
        'sports_equipment',
        'musical_instrument',
        'art_craft',
        'examination_material',
        'software_license',
        'training_development',
        'external_expert',
    ];

    public const ADMINISTRATIVE_CATEGORIES = [
        'office_rent',
        'office_supplies',
        'printing_photocopy',
        'postage_courier',
        'legal_fee',
        'audit_fee',
        'bank_charges',
        'insurance_premium',
        'advertisement_marketing',
        'hospitality_entertainment',
        'miscellaneous',
    ];

    public const PAYMENT_METHODS = ['cash', 'cheque', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'card'];

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SENT_BACK = 'sent_back';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING_APPROVAL,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_SENT_BACK,
        self::STATUS_PAID,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'tenant_id',
        'expense_number',
        'expense_type',
        'category',
        'maintenance_type',
        'expense_date',
        'due_date',
        'amount',
        'description',
        'payment_method',
        'reference_number',
        'invoice_path',
        'provider_name',
        'bill_month',
        'units_consumed',
        'cost_center',
        'vendor_id',
        'vendor_name',
        'vendor_invoice_id',
        'account_id',
        'liability_account_id',
        'recurring_expense_id',
        'recurrence_date',
        'petty_cash_fund_id',
        'source_type',
        'source_id',
        'approval_level_id',
        'required_approver_role',
        'approver_user_id',
        'status',
        'rejection_reason',
        'submitted_at',
        'sla_due_at',
        'approved_by',
        'approved_at',
        'voucher_id',
        'paid_by',
        'paid_at',
        'payment_reference',
        'payment_voucher_id',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'recurrence_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'units_consumed' => 'decimal:2',
            'submitted_at' => 'datetime',
            'sla_due_at' => 'datetime',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function liabilityAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'liability_account_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function vendorInvoice(): BelongsTo
    {
        return $this->belongsTo(VendorInvoice::class, 'vendor_invoice_id');
    }

    public function recurringExpense(): BelongsTo
    {
        return $this->belongsTo(AccountingRecurringExpense::class, 'recurring_expense_id');
    }

    public function pettyCashFund(): BelongsTo
    {
        return $this->belongsTo(AccountingPettyCashFund::class, 'petty_cash_fund_id');
    }

    public function approvalLevel(): BelongsTo
    {
        return $this->belongsTo(AccountingApprovalLevel::class, 'approval_level_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_user_id');
    }

    public function approverUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'voucher_id');
    }

    public function paymentVoucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'payment_voucher_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(AccountingExpenseApproval::class, 'expense_id')->orderBy('created_at');
    }

    public function warrantyClaims(): HasMany
    {
        return $this->hasMany(AccountingWarrantyClaim::class, 'expense_id');
    }
}
