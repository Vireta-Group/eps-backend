<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniDonationDuplicateReceiptRequest extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_duplicate_receipt_requests';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
        self::STATUS_COMPLETED => 'Completed',
    ];

    protected $fillable = [
        'tenant_id',
        'donation_id',
        'receipt_id',
        'requester_name',
        'requester_email',
        'requester_mobile',
        'reason',
        'status',
        'processed_by',
        'processed_at',
        'new_receipt_id',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'processed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function donation(): BelongsTo
    {
        return $this->belongsTo(AlumniDonation::class, 'donation_id');
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(AlumniDonationReceipt::class, 'receipt_id');
    }

    public function newReceipt(): BelongsTo
    {
        return $this->belongsTo(AlumniDonationReceipt::class, 'new_receipt_id');
    }
}
