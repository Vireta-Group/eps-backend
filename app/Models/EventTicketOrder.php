<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventTicketOrder extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_ticket_orders';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';

    public const PAYMENT_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PAID,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
        self::STATUS_REFUNDED,
        self::STATUS_PARTIALLY_REFUNDED,
    ];

    public const CHANNEL_ONLINE = 'online';

    public const CHANNEL_COUNTER = 'counter';

    public const CHANNELS = [self::CHANNEL_ONLINE, self::CHANNEL_COUNTER];

    public const BUYER_TYPES = ['public', 'student', 'staff'];

    public const METHOD_BKASH = 'bkash';

    public const METHOD_NAGAD = 'nagad';

    public const METHOD_CARD = 'card';

    public const METHOD_BANK_TRANSFER = 'bank_transfer';

    public const METHOD_CASH = 'cash';

    public const PAYMENT_METHODS = [
        self::METHOD_BKASH,
        self::METHOD_NAGAD,
        self::METHOD_CARD,
        self::METHOD_BANK_TRANSFER,
        self::METHOD_CASH,
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'order_number',
        'public_token',
        'buyer_user_id',
        'buyer_type',
        'buyer_name',
        'buyer_email',
        'buyer_phone',
        'channel',
        'subtotal',
        'discount_amount',
        'total_amount',
        'promo_code_id',
        'promo_code',
        'payment_status',
        'payment_method',
        'transaction_id',
        'gateway_reference',
        'paid_at',
        'expires_at',
        'ordered_at',
        'cancelled_at',
        'cancel_reason',
        'cancelled_by',
        'refunded_amount',
        'download_count',
        'last_downloaded_at',
        'emailed_at',
        'sms_sent_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'download_count' => 'integer',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'ordered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'last_downloaded_at' => 'datetime',
            'emailed_at' => 'datetime',
            'sms_sent_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_user_id');
    }

    public function promoCodeRelation(): BelongsTo
    {
        return $this->belongsTo(EventPromoCode::class, 'promo_code_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(EventTicketOrderItem::class, 'order_id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(EventIssuedTicket::class, 'order_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(EventTicketRefund::class, 'order_id');
    }

    public function paymentAttempts(): HasMany
    {
        return $this->hasMany(EventTicketPaymentAttempt::class, 'order_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
