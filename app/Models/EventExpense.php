<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventExpense extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_expenses';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REJECTED];

    public const PAYMENT_METHODS = [
        'cash' => 'Cash',
        'bank_transfer' => 'Bank Transfer',
        'bkash_nagad' => 'bKash/Nagad',
        'cheque' => 'Cheque',
        'credit_card' => 'Credit Card',
    ];

    public const PAYEE_TYPES = ['vendor', 'person', 'other'];

    public const PHASES = [
        'pre_event' => 'Pre-event Expenses',
        'event_day' => 'Event Day Expenses',
        'post_event' => 'Post-event Expenses',
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'budget_item_id',
        'vendor_id',
        'petty_cash_id',
        'expense_number',
        'expense_date',
        'category',
        'sub_category',
        'description',
        'amount',
        'payment_method',
        'paid_to',
        'payee_type',
        'invoice_receipt_path',
        'invoice_number',
        'approval_status',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'paid_by',
        'is_petty_cash',
        'expense_phase',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date',
            'amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'is_petty_cash' => 'boolean',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function budgetItem(): BelongsTo
    {
        return $this->belongsTo(EventBudgetItem::class, 'budget_item_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(EventVendor::class, 'vendor_id');
    }

    public function pettyCash(): BelongsTo
    {
        return $this->belongsTo(EventPettyCash::class, 'petty_cash_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
