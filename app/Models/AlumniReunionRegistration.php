<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniReunionRegistration extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_reunion_registrations';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_WAITLISTED = 'waitlisted';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_CONFIRMED => 'Confirmed',
        self::STATUS_WAITLISTED => 'Waitlisted',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    public const FEE_STATUS_PENDING = 'pending';

    public const FEE_STATUS_PAID = 'paid';

    public const FEE_STATUS_WAIVED = 'waived';

    public const FEE_STATUSES = [
        self::FEE_STATUS_PENDING => 'Pending',
        self::FEE_STATUS_PAID => 'Paid',
        self::FEE_STATUS_WAIVED => 'Waived',
    ];

    protected $fillable = [
        'tenant_id',
        'reunion_id',
        'alumni_id',
        'account_id',
        'registration_number',
        'status',
        'guest_count',
        'guest_names',
        'meal_preference',
        'tshirt_size',
        'special_accommodation_need',
        'fee_amount',
        'fee_status',
        'payment_method',
        'transaction_id',
        'paid_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'guest_count' => 'integer',
            'guest_names' => 'array',
            'fee_amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function reunion(): BelongsTo
    {
        return $this->belongsTo(AlumniReunion::class, 'reunion_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'account_id');
    }
}
