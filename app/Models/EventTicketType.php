<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventTicketType extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_ticket_types';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SOLD_OUT = 'sold_out';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_SOLD_OUT,
        self::STATUS_EXPIRED,
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'name',
        'description',
        'price',
        'online_price',
        'total_quantity',
        'sold_quantity',
        'reserved_quantity',
        'sale_start_at',
        'sale_end_at',
        'early_bird_deadline',
        'early_bird_price',
        'group_min_quantity',
        'group_discount_percent',
        'student_discount_percent',
        'staff_discount_percent',
        'benefits',
        'is_refundable',
        'is_transferable',
        'min_age',
        'max_age',
        'allowed_gate_ids',
        'is_fast_lane',
        'status',
        'is_active',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'online_price' => 'decimal:2',
            'early_bird_price' => 'decimal:2',
            'group_discount_percent' => 'decimal:2',
            'student_discount_percent' => 'decimal:2',
            'staff_discount_percent' => 'decimal:2',
            'total_quantity' => 'integer',
            'sold_quantity' => 'integer',
            'reserved_quantity' => 'integer',
            'group_min_quantity' => 'integer',
            'min_age' => 'integer',
            'max_age' => 'integer',
            'sort_order' => 'integer',
            'benefits' => 'array',
            'allowed_gate_ids' => 'array',
            'is_refundable' => 'boolean',
            'is_transferable' => 'boolean',
            'is_fast_lane' => 'boolean',
            'is_active' => 'boolean',
            'sale_start_at' => 'datetime',
            'sale_end_at' => 'datetime',
            'early_bird_deadline' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(EventTicketOrderItem::class, 'ticket_type_id');
    }

    public function issuedTickets(): HasMany
    {
        return $this->hasMany(EventIssuedTicket::class, 'ticket_type_id');
    }

    public function promoCodes(): HasMany
    {
        return $this->hasMany(EventPromoCode::class, 'ticket_type_id');
    }
}
