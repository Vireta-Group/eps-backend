<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelDepositRefund extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_deposit_refunds';

    public const STATUS_REQUESTED = 'requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_PAID = 'paid';

    protected $fillable = [
        'tenant_id',
        'deposit_id',
        'student_id',
        'gross_amount',
        'deductions',
        'total_deduction',
        'net_amount',
        'inspection_id',
        'reason',
        'status',
        'approved_by',
        'approved_at',
        'rejected_reason',
        'payment_method',
        'receipt_number',
        'paid_at',
        'paid_by',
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
            'deductions' => 'array',
            'gross_amount' => 'decimal:2',
            'total_deduction' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function deposit(): BelongsTo
    {
        return $this->belongsTo(HostelSecurityDeposit::class, 'deposit_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }
}
