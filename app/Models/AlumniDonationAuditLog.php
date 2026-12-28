<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniDonationAuditLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_audit_logs';

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'donation_id',
        'actor_id',
        'actor_type',
        'action',
        'entity_type',
        'entity_id',
        'old_values',
        'new_values',
        'metadata',
        'ip_address',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'metadata' => 'array',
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

    public function donation(): BelongsTo
    {
        return $this->belongsTo(AlumniDonation::class, 'donation_id');
    }
}
