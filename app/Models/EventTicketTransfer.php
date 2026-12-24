<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventTicketTransfer extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_ticket_transfers';

    protected $fillable = [
        'tenant_id',
        'event_id',
        'ticket_id',
        'from_name',
        'from_email',
        'from_phone',
        'to_name',
        'to_email',
        'to_phone',
        'transferred_by',
        'transferred_at',
    ];

    protected function casts(): array
    {
        return [
            'transferred_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(EventIssuedTicket::class, 'ticket_id');
    }

    public function transferrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'transferred_by');
    }
}
