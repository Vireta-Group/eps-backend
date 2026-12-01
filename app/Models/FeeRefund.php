<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeeRefund extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'fee_refunds';

    public const TYPE_TC = 'tc';

    public const TYPE_OVERPAYMENT = 'overpayment';

    public const TYPE_SECURITY_DEPOSIT = 'security_deposit';

    public const STATUS_REQUESTED = 'requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'tenant_id',
        'refund_number',
        'student_id',
        'refund_type',
        'gross_amount',
        'deductions',
        'net_amount',
        'reason',
        'status',
        'requested_by',
        'calculated_by',
        'approved_by',
        'approved_at',
        'rejected_reason',
        'payment_method',
        'payment_reference',
        'paid_at',
        'paid_by',
        'receipt_number',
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
            'gross_amount' => 'decimal:2',
            'deductions' => 'array',
            'net_amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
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
}
