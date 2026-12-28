<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniDonationRecurring extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_recurring_donations';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_PAUSED => 'Paused',
        self::STATUS_CANCELLED => 'Cancelled',
        self::STATUS_COMPLETED => 'Completed',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'alumni_id',
        'account_id',
        'initial_donation_id',
        'last_donation_id',
        'donor_name',
        'donor_email',
        'donor_mobile',
        'amount',
        'frequency',
        'start_date',
        'next_due_date',
        'end_date',
        'status',
        'payment_method',
        'total_collected',
        'cancelled_at',
        'cancel_reason',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'start_date' => 'date:Y-m-d',
            'next_due_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'total_collected' => 'decimal:2',
            'cancelled_at' => 'datetime',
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

    public function initialDonation(): BelongsTo
    {
        return $this->belongsTo(AlumniDonation::class, 'initial_donation_id');
    }

    public function lastDonation(): BelongsTo
    {
        return $this->belongsTo(AlumniDonation::class, 'last_donation_id');
    }
}
