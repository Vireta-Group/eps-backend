<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniNewsUpdate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_news_updates';

    public const CATEGORIES = [
        'news' => 'News',
        'update' => 'Update',
        'announcement' => 'Announcement',
        'achievement' => 'Achievement',
    ];

    protected $fillable = [
        'tenant_id',
        'title',
        'summary',
        'content',
        'category',
        'cover_image_url',
        'link_url',
        'is_published',
        'is_pinned',
        'published_at',
        'expires_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'is_pinned' => 'boolean',
            'published_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
