<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SystemNotification extends Model
{
    use HasUuids;

    protected $table = 'system_notifications';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'recipient_id',
        'recipient_type',
        'recipient_phone',
        'recipient_email',
        'channel',
        'event_key',
        'subject',
        'body',
        'notif_status',
        'scheduled_at',
        'sent_at',
        'delivered_at',
        'read_at',
        'error_message',
        'retry_count',
        'gateway_ref',
        'metadata',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'retry_count' => 'integer',
            'metadata' => 'array',
            'is_demo' => 'boolean',
        ];
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }
}
