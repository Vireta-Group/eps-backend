<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventTicketOrderItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_ticket_order_items';

    protected $fillable = [
        'tenant_id',
        'order_id',
        'ticket_type_id',
        'ticket_type_name',
        'quantity',
        'base_price',
        'unit_price',
        'discount_amount',
        'total_amount',
        'early_bird_applied',
        'pricing_breakdown',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'base_price' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'early_bird_applied' => 'boolean',
            'pricing_breakdown' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(EventTicketOrder::class, 'order_id');
    }

    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(EventTicketType::class, 'ticket_type_id');
    }

    public function issuedTickets(): HasMany
    {
        return $this->hasMany(EventIssuedTicket::class, 'order_item_id');
    }
}
