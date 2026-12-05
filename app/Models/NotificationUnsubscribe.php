<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationUnsubscribe extends Model
{
    use HasUuids;

    protected $table = 'notification_unsubscribes';

    /** Global unsubscribe — সব notification বন্ধ। */
    public const EVENT_ALL = '*';

    /** সব channel বন্ধ। */
    public const CHANNEL_ALL = '*';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'event_key',
        'channel',
        'reason',
        'resubscribed_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'resubscribed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
