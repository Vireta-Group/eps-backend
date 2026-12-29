<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniSuccessStory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_success_stories';

    public const PRIVACY_FULL_STORY_PUBLIC = 'full_story_public';

    public const PRIVACY_NAME_ONLY_PUBLIC = 'name_only_public';

    public const PRIVACY_ALUMNI_NETWORK_ONLY = 'alumni_network_only';

    public const PRIVACY_SETTINGS = [
        self::PRIVACY_FULL_STORY_PUBLIC => 'Full Story Public',
        self::PRIVACY_NAME_ONLY_PUBLIC => 'Name Only Public',
        self::PRIVACY_ALUMNI_NETWORK_ONLY => 'Alumni Network Only',
    ];

    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REVISION_REQUESTED = 'revision_requested';

    public const STATUSES = [
        self::STATUS_PENDING_REVIEW => 'Pending Review',
        self::STATUS_PUBLISHED => 'Published',
        self::STATUS_REJECTED => 'Rejected',
        self::STATUS_REVISION_REQUESTED => 'Revision Requested',
    ];

    public const ACHIEVEMENT_TYPES = [
        'career_excellence' => 'Career Excellence',
        'entrepreneurship' => 'Entrepreneurship',
        'academic_excellence' => 'Academic Excellence',
        'research_innovation' => 'Research & Innovation',
        'social_impact' => 'Social Impact',
        'arts_culture' => 'Arts & Culture',
        'sports' => 'Sports Achievement',
        'public_service' => 'Public Service',
        'international_recognition' => 'International Recognition',
        'other' => 'Other',
    ];

    public const INDUSTRIES = [
        'government_service' => 'Government Service',
        'private_sector' => 'Private Sector',
        'ngo_development' => 'NGO/Development',
        'military_defense' => 'Military/Defense',
        'education' => 'Education',
        'healthcare' => 'Healthcare',
        'engineering_technology' => 'Engineering/Technology',
        'business_entrepreneurship' => 'Business/Entrepreneurship',
        'media_journalism' => 'Media/Journalism',
        'law_legal' => 'Law/Legal',
        'arts_culture' => 'Arts/Culture',
        'agriculture' => 'Agriculture',
        'custom' => 'Custom',
    ];

    protected $fillable = [
        'tenant_id',
        'alumni_id',
        'submitted_by_user_id',
        'submitted_by_account_id',
        'submitter_type',
        'alumni_name',
        'alumni_photo_url',
        'batch_year',
        'last_class',
        'current_position',
        'current_organization',
        'title',
        'slug',
        'story_journey',
        'key_achievements',
        'contribution_to_school',
        'advice_for_students',
        'memorable_moments',
        'video_interview_url',
        'photo_gallery',
        'quote',
        'industry',
        'achievement_type',
        'country',
        'location_city',
        'privacy_setting',
        'status',
        'review_note',
        'rejection_reason',
        'revision_request_note',
        'reviewed_by',
        'reviewed_at',
        'published_at',
        'is_featured',
        'view_count',
        'like_count',
        'comment_count',
        'share_count',
    ];

    protected function casts(): array
    {
        return [
            'batch_year' => 'integer',
            'photo_gallery' => 'array',
            'reviewed_at' => 'datetime',
            'published_at' => 'datetime',
            'is_featured' => 'boolean',
            'view_count' => 'integer',
            'like_count' => 'integer',
            'comment_count' => 'integer',
            'share_count' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function submittedByAccount(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'submitted_by_account_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(AlumniStoryReaction::class, 'story_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(AlumniStoryComment::class, 'story_id');
    }

    public function shares(): HasMany
    {
        return $this->hasMany(AlumniStoryShare::class, 'story_id');
    }

    public function views(): HasMany
    {
        return $this->hasMany(AlumniStoryView::class, 'story_id');
    }
}
