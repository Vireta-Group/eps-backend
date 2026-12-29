<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniNewsletterRecipient extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_newsletter_recipients';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_UNSUBSCRIBED = 'unsubscribed';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_SENT => 'Sent',
        self::STATUS_FAILED => 'Failed',
        self::STATUS_UNSUBSCRIBED => 'Unsubscribed',
        self::STATUS_SKIPPED => 'Skipped',
    ];

    protected $fillable = [
        'tenant_id',
        'newsletter_id',
        'alumni_id',
        'account_id',
        'name',
        'email',
        'status',
        'email_sent_at',
        'app_notified_at',
        'opened_at',
        'open_count',
        'click_count',
        'unsubscribed_at',
        'tracking_token',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'email_sent_at' => 'datetime',
            'app_notified_at' => 'datetime',
            'opened_at' => 'datetime',
            'open_count' => 'integer',
            'click_count' => 'integer',
            'unsubscribed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function newsletter(): BelongsTo
    {
        return $this->belongsTo(AlumniNewsletter::class, 'newsletter_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'account_id');
    }
}
