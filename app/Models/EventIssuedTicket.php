<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventIssuedTicket extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_issued_tickets';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_USED = 'used';

    public const STATUS_REVOKED = 'revoked';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_USED,
        self::STATUS_REVOKED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'order_id',
        'order_item_id',
        'ticket_type_id',
        'ticket_number',
        'qr_code',
        'barcode',
        'holder_name',
        'holder_email',
        'holder_phone',
        'seat_number',
        'status',
        'scan_count',
        'last_scanned_at',
        'transfer_count',
        'transferred_at',
        'reissue_count',
        'last_reissued_at',
        'issued_at',
    ];

    protected function casts(): array
    {
        return [
            'scan_count' => 'integer',
            'transfer_count' => 'integer',
            'reissue_count' => 'integer',
            'last_scanned_at' => 'datetime',
            'transferred_at' => 'datetime',
            'last_reissued_at' => 'datetime',
            'issued_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(EventTicketOrder::class, 'order_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(EventTicketOrderItem::class, 'order_item_id');
    }

    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(EventTicketType::class, 'ticket_type_id');
    }

    public function scans(): HasMany
    {
        return $this->hasMany(EventTicketScan::class, 'ticket_id');
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(EventTicketTransfer::class, 'ticket_id');
    }
}
