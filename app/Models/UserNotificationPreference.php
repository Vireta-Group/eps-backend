<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserNotificationPreference extends Model
{
    use HasUuids;

    protected $table = 'user_notification_preferences';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'event_key',
        'sms',
        'email',
        'push',
        'whatsapp',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'sms' => 'boolean',
            'email' => 'boolean',
            'push' => 'boolean',
            'whatsapp' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
