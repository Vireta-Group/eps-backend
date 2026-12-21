<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryReservation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_reservations';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_HELD = 'held';

    public const STATUS_FULFILLED = 'fulfilled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_WAITING,
        self::STATUS_HELD,
        self::STATUS_FULFILLED,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
    ];

    public const ACTIVE_STATUSES = [self::STATUS_WAITING, self::STATUS_HELD];

    protected $fillable = [
        'tenant_id',
        'book_id',
        'member_id',
        'copy_id',
        'queue_position',
        'priority',
        'status',
        'reserved_at',
        'ready_at',
        'expires_at',
        'notified_at',
        'reminder_sent_at',
        'fulfilled_at',
        'cancelled_at',
        'cancel_reason',
        'fulfilled_issue_id',
    ];

    protected function casts(): array
    {
        return [
            'queue_position' => 'integer',
            'priority' => 'integer',
            'reserved_at' => 'datetime',
            'ready_at' => 'datetime',
            'expires_at' => 'datetime',
            'notified_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'member_id');
    }

    public function copy(): BelongsTo
    {
        return $this->belongsTo(LibraryBookCopy::class, 'copy_id');
    }

    public function fulfilledIssue(): BelongsTo
    {
        return $this->belongsTo(LibraryIssue::class, 'fulfilled_issue_id');
    }
}
