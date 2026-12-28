<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniContact extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_contacts';

    protected $fillable = [
        'tenant_id',
        'alumni_id',
        'mobile_primary',
        'mobile_secondary',
        'email_personal',
        'email_professional',
        'whatsapp_number',
        'facebook_url',
        'linkedin_url',
        'twitter_url',
        'instagram_handle',
        'website_url',
        'emergency_contact_name',
        'emergency_contact_relationship',
        'emergency_contact_mobile',
        'emergency_contact_email',
        'mobile_verified',
        'email_verified',
        'mobile_verified_at',
        'email_verified_at',
        'last_verified_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'mobile_verified' => 'boolean',
            'email_verified' => 'boolean',
            'mobile_verified_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'last_verified_at' => 'datetime',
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
}
