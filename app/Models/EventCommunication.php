<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventCommunication extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_communications';

    public const CHANNELS = ['email', 'sms', 'push', 'all'];

    public const TYPES = ['update', 'reminder', 'cancellation', 'change', 'group'];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'channel',
        'type',
        'subject',
        'body',
        'recipient_count',
        'recipient_ids',
        'filters',
        'status',
        'created_by',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'recipient_count' => 'integer',
            'recipient_ids' => 'array',
            'filters' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
