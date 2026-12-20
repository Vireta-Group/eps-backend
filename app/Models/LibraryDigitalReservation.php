<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryDigitalReservation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_digital_reservations';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_FULFILLED = 'fulfilled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_WAITING,
        self::STATUS_AVAILABLE,
        self::STATUS_FULFILLED,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'tenant_id',
        'resource_id',
        'member_id',
        'queue_position',
        'status',
        'requested_at',
        'available_at',
        'expires_at',
        'notified_at',
        'expiry_reminded_at',
    ];

    protected function casts(): array
    {
        return [
            'queue_position' => 'integer',
            'requested_at' => 'datetime',
            'available_at' => 'datetime',
            'expires_at' => 'datetime',
            'notified_at' => 'datetime',
            'expiry_reminded_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(LibraryDigitalResource::class, 'resource_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'member_id');
    }
}
