<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniDonationCampaignMilestone extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_campaign_milestones';

    public const THRESHOLDS = [25, 50, 75, 100];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'milestone_percent',
        'milestone_title',
        'message',
        'update_id',
        'notified_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'milestone_percent' => 'integer',
            'notified_at' => 'datetime',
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

    public function campaignUpdate(): BelongsTo
    {
        return $this->belongsTo(AlumniDonationCampaignUpdate::class, 'update_id');
    }
}
