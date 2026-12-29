<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniNewsletterEvent extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_newsletter_events';

    public const TYPE_OPEN = 'open';

    public const TYPE_CLICK = 'click';

    public const TYPE_VIEW = 'view';

    public const TYPE_SHARE = 'share';

    public const TYPE_UNSUBSCRIBE = 'unsubscribe';

    public const TYPES = [
        self::TYPE_OPEN => 'Open',
        self::TYPE_CLICK => 'Click',
        self::TYPE_VIEW => 'View',
        self::TYPE_SHARE => 'Share',
        self::TYPE_UNSUBSCRIBE => 'Unsubscribe',
    ];

    protected $fillable = [
        'tenant_id',
        'newsletter_id',
        'article_id',
        'recipient_id',
        'alumni_id',
        'account_id',
        'event_type',
        'target_url',
        'platform',
        'ip_address',
        'user_agent',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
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

    public function article(): BelongsTo
    {
        return $this->belongsTo(AlumniNewsletterArticle::class, 'article_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(AlumniNewsletterRecipient::class, 'recipient_id');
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
