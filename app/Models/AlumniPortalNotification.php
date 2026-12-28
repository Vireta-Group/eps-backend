<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniPortalNotification extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_portal_notifications';

    public const TYPE_SYSTEM = 'system';

    public const TYPE_ACCOUNT = 'account';

    public const TYPE_MESSAGE = 'message';

    public const TYPE_CONNECTION = 'connection';

    public const TYPE_EVENT = 'event';

    public const TYPE_BADGE = 'badge';

    public const TYPE_NEWS = 'news';

    protected $fillable = [
        'tenant_id',
        'account_id',
        'alumni_id',
        'event_key',
        'title',
        'body',
        'notification_type',
        'related_type',
        'related_id',
        'action_url',
        'data',
        'is_read',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'is_read' => 'boolean',
            'read_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'account_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }
}
