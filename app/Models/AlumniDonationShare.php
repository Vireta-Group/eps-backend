<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniDonationShare extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_shares';

    public const PLATFORMS = ['facebook', 'twitter', 'whatsapp'];

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'platform',
        'share_message',
        'campaign_url',
        'shared_by_alumni_id',
        'shared_by_account_id',
        'shared_by_user_id',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [];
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
