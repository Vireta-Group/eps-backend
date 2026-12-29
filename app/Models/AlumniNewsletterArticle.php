<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniNewsletterArticle extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_newsletter_articles';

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
        'newsletter_id',
        'title',
        'slug',
        'section',
        'excerpt',
        'body',
        'image_url',
        'link_url',
        'position',
        'is_featured',
        'view_count',
        'click_count',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_featured' => 'boolean',
            'view_count' => 'integer',
            'click_count' => 'integer',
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

    public function events(): HasMany
    {
        return $this->hasMany(AlumniNewsletterEvent::class, 'article_id');
    }
}
