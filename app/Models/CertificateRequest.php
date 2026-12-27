<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CertificateRequest extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'submitted' => 'Submitted',
        'under_review' => 'Under Review',
        'processing' => 'Processing',
        'approved' => 'Approved',
        'ready' => 'Ready',
        'delivered' => 'Delivered',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
    ];

    public const REQUESTER_TYPES = [
        'student' => 'Student',
        'parent' => 'Parent',
    ];

    public const PAYMENT_STATUSES = [
        'not_required' => 'Not Required',
        'pending' => 'Pending',
        'paid' => 'Paid',
        'failed' => 'Failed',
        'refunded' => 'Refunded',
    ];

    public const DELIVERY_DAYS = [
        'urgent' => 2,
        'normal' => 5,
    ];

    protected $fillable = [
        'tenant_id',
        'request_number',
        'certificate_type_id',
        'requester_user_id',
        'requester_type',
        'student_id',
        'student_name',
        'student_code',
        'class_name',
        'section_name',
        'roll_number',
        'purpose',
        'is_urgent',
        'additional_info',
        'field_values',
        'estimated_delivery_date',
        'estimated_delivery_note',
        'fee_required',
        'fee_amount',
        'payment_status',
        'paid_at',
        'status',
        'review_notes',
        'rejection_reason',
        'reviewed_by',
        'reviewed_at',
        'approved_by',
        'approved_at',
        'processed_by',
        'processed_at',
        'ready_at',
        'delivered_by',
        'delivered_at',
        'delivery_method',
        'delivery_notes',
        'certificate_issuance_id',
        'cancellation_reason',
        'cancelled_by',
        'cancelled_at',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_urgent' => 'boolean',
            'field_values' => 'array',
            'estimated_delivery_date' => 'date:Y-m-d',
            'fee_required' => 'boolean',
            'fee_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
            'processed_at' => 'datetime',
            'ready_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function certificateType(): BelongsTo
    {
        return $this->belongsTo(CertificateType::class, 'certificate_type_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_user_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function deliverer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivered_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function certificateIssuance(): BelongsTo
    {
        return $this->belongsTo(CertificateIssuance::class, 'certificate_issuance_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CertificateRequestPayment::class, 'request_id');
    }

    public function issuances(): HasMany
    {
        return $this->hasMany(CertificateIssuance::class, 'request_id');
    }
}
