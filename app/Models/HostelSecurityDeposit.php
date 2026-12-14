<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelSecurityDeposit extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_security_deposits';

    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_PAID = 'paid';

    public const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_ADJUSTED = 'adjusted';

    protected $fillable = [
        'tenant_id',
        'student_id',
        'allocation_id',
        'room_type_id',
        'amount',
        'receipt_number',
        'payment_method',
        'paid_at',
        'status',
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
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(HostelAllocation::class, 'allocation_id');
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(HostelRoomType::class, 'room_type_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(HostelDepositRefund::class, 'deposit_id');
    }
}
