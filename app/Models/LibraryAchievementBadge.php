<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryAchievementBadge extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_achievement_badges';

    protected $fillable = [
        'tenant_id',
        'name',
        'description',
        'icon',
        'threshold_books',
        'is_builtin',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'threshold_books' => 'integer',
            'is_builtin' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
