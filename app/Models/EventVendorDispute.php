<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventVendorDispute extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_vendor_disputes';

    public const STATUS_OPEN = 'open';

    public const STATUS_RESPONDED = 'vendor_responded';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_RESPONDED, self::STATUS_RESOLVED];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'vendor_id',
        'vendor_payment_id',
        'dispute_number',
        'issue_description',
        'issue_documents',
        'vendor_response',
        'responded_at',
        'final_decision',
        'status',
        'blacklist_vendor',
        'rating',
        'resolved_by',
        'resolved_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'issue_documents' => 'array',
            'responded_at' => 'datetime',
            'blacklist_vendor' => 'boolean',
            'rating' => 'integer',
            'resolved_at' => 'datetime',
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

    public function payment(): BelongsTo
    {
        return $this->belongsTo(EventVendorPayment::class, 'vendor_payment_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
