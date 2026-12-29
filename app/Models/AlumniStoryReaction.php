<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniStoryReaction extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_story_reactions';

    public const TYPE_LIKE = 'like';

    public const TYPE_LOVE = 'love';

    public const TYPE_CELEBRATE = 'celebrate';

    public const TYPE_SUPPORT = 'support';

    public const TYPES = [
        self::TYPE_LIKE => 'Like',
        self::TYPE_LOVE => 'Love',
        self::TYPE_CELEBRATE => 'Celebrate',
        self::TYPE_SUPPORT => 'Support',
    ];

    protected $fillable = [
        'tenant_id',
        'story_id',
        'alumni_id',
        'account_id',
        'user_id',
        'visitor_token',
        'reaction_type',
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
