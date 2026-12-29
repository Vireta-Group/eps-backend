<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniStoryComment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_story_comments';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_HIDDEN = 'hidden';

    public const STATUSES = [
        self::STATUS_PUBLISHED => 'Published',
        self::STATUS_HIDDEN => 'Hidden',
    ];

    protected $fillable = [
        'tenant_id',
        'story_id',
        'alumni_id',
        'account_id',
        'user_id',
        'author_name',
        'comment',
        'status',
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
