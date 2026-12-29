<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniStoryView extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_story_views';

    protected $fillable = [
        'tenant_id',
        'story_id',
        'alumni_id',
        'account_id',
        'visitor_token',
        'ip_address',
        'user_agent',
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

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'account_id');
    }
}
