<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniStoryShare extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_story_shares';

    public const PLATFORMS = ['facebook', 'twitter', 'linkedin', 'whatsapp'];

    protected $fillable = [
        'tenant_id',
        'story_id',
        'platform',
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

    public function story(): BelongsTo
    {
        return $this->belongsTo(AlumniSuccessStory::class, 'story_id');
    }
}
