<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniBatchCommunication extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_batch_communications';

    public const TYPE_GROUP_MESSAGE = 'group_message';

    public const TYPE_NEWSLETTER = 'newsletter';

    public const TYPE_REUNION = 'reunion';

    public const TYPES = [
        self::TYPE_GROUP_MESSAGE => 'Group Message',
        self::TYPE_NEWSLETTER => 'Batch Newsletter',
        self::TYPE_REUNION => 'Batch Reunion',
    ];

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_LETTER = 'letter';

    public const CHANNEL_PUSH = 'push';

    public const CHANNELS = [
        self::CHANNEL_EMAIL => 'Email',
        self::CHANNEL_SMS => 'SMS',
        self::CHANNEL_LETTER => 'Letter',
        self::CHANNEL_PUSH => 'Push',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_SENT => 'Sent',
        self::STATUS_FAILED => 'Failed',
    ];

    protected $fillable = [
        'tenant_id',
        'batch_id',
        'communication_type',
        'channel',
        'subject',
        'message',
        'recipient_count',
        'sent_count',
        'failed_count',
        'status',
        'sent_at',
        'created_by',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'recipient_count' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'status' => 'string',
            'sent_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AlumniBatch::class, 'batch_id');
    }
}
