<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniDonationCampaignUpdate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_campaign_updates';

    public const TYPE_STORY = 'story';

    public const TYPE_PROGRESS = 'progress';

    public const TYPE_MILESTONE = 'milestone';

    public const TYPE_REPORT = 'report';

    public const TYPE_GENERAL = 'general';

    public const TYPES = [
        self::TYPE_STORY => 'Story',
        self::TYPE_PROGRESS => 'Progress',
        self::TYPE_MILESTONE => 'Milestone',
        self::TYPE_REPORT => 'Report',
        self::TYPE_GENERAL => 'General',
    ];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'title',
        'content',
        'update_type',
        'image_url',
        'video_url',
        'progress_amount',
        'progress_percent',
        'is_published',
        'published_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'progress_amount' => 'decimal:2',
            'progress_percent' => 'integer',
            'is_published' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AlumniDonationCampaign::class, 'campaign_id');
    }
}
