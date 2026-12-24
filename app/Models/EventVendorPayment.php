<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventVendorPayment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_vendor_payments';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_PAID = 'paid';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REJECTED, self::STATUS_PAID];

    public const PAYMENT_TYPES = ['advance', 'final'];

    public const PAYMENT_METHODS = ['cash', 'bank_transfer', 'bkash_nagad', 'cheque', 'credit_card'];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'vendor_id',
        'expense_id',
        'payment_number',
        'service_description',
        'invoice_number',
        'invoice_amount',
        'invoice_path',
        'payment_type',
        'payment_method',
        'budget_category',
        'approval_status',
        'requested_by',
        'requested_at',
        'approved_by',
        'approved_at',
        'approval_notes',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'paid_by',
        'paid_at',
        'transaction_id',
        'receipt_number',
        'receipt_html',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'invoice_amount' => 'decimal:2',
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(EventVendor::class, 'vendor_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(EventExpense::class, 'expense_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function disputes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(EventVendorDispute::class, 'vendor_payment_id');
    }
}
