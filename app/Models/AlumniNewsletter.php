<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniNewsletter extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_newsletters';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_QUARTERLY = 'quarterly';

    public const FREQUENCY_SPECIAL_OCCASION = 'special_occasion';

    public const FREQUENCIES = [
        self::FREQUENCY_MONTHLY => 'Monthly',
        self::FREQUENCY_QUARTERLY => 'Quarterly',
        self::FREQUENCY_SPECIAL_OCCASION => 'Special Occasion',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_SCHEDULED => 'Scheduled',
        self::STATUS_PUBLISHED => 'Published',
        self::STATUS_ARCHIVED => 'Archived',
    ];

    public const SECTION_SCHOOL_NEWS = 'school_news';

    public const SECTION_SUCCESS_STORIES = 'success_stories';

    public const SECTION_UPCOMING_EVENTS = 'upcoming_events';

    public const SECTION_NEW_INITIATIVES = 'new_initiatives';

    public const SECTION_DONATION_UPDATES = 'donation_updates';

    public const SECTION_JOB_OPPORTUNITIES = 'job_opportunities';

    public const SECTION_FEATURED_ALUMNI = 'featured_alumni';

    public const SECTION_BATCH_SPOTLIGHT = 'batch_spotlight';

    public const SECTION_NOSTALGIA = 'nostalgia_section';

    public const SECTIONS = [
        self::SECTION_SCHOOL_NEWS => 'School News',
        self::SECTION_SUCCESS_STORIES => 'Alumni Success Stories',
        self::SECTION_UPCOMING_EVENTS => 'Upcoming Events',
        self::SECTION_NEW_INITIATIVES => 'New Initiatives',
        self::SECTION_DONATION_UPDATES => 'Donation Campaign Updates',
        self::SECTION_JOB_OPPORTUNITIES => 'Job Opportunities',
        self::SECTION_FEATURED_ALUMNI => 'Featured Alumni',
        self::SECTION_BATCH_SPOTLIGHT => 'Batch Spotlight',
        self::SECTION_NOSTALGIA => 'Nostalgia Section',
    ];

    protected $fillable = [
        'tenant_id',
        'title',
        'slug',
        'edition_label',
        'issue_number',
        'frequency',
        'school_news',
        'success_stories',
        'upcoming_events',
        'new_initiatives',
        'donation_updates',
        'job_opportunities',
        'featured_alumni',
        'batch_spotlight',
        'nostalgia_section',
        'subject',
        'summary',
        'status',
        'scheduled_at',
        'published_at',
        'sent_at',
        'created_by',
        'updated_by',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'issue_number' => 'integer',
            'scheduled_at' => 'datetime',
            'published_at' => 'datetime',
            'sent_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function articles(): HasMany
    {
        return $this->hasMany(AlumniNewsletterArticle::class, 'newsletter_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(AlumniNewsletterRecipient::class, 'newsletter_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AlumniNewsletterEvent::class, 'newsletter_id');
    }

    public function shares(): HasMany
    {
        return $this->hasMany(AlumniNewsletterShare::class, 'newsletter_id');
    }
}
