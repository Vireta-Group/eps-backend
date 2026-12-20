<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryCategory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_categories';

    protected $fillable = [
        'tenant_id',
        'parent_id',
        'name_bn',
        'name_en',
        'description',
        'display_order',
        'is_active',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'display_order' => 'integer',
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(LibraryCategory::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(LibraryCategory::class, 'parent_id')->orderBy('display_order');
    }

    public function books(): BelongsToMany
    {
        return $this->belongsToMany(LibraryBook::class, 'library_book_categories', 'category_id', 'book_id');
    }

    public function descendantsAndSelfIds(): array
    {
        $ids = [$this->id];
        $queue = [$this->id];

        while ($queue !== []) {
            $childIds = LibraryCategory::where('tenant_id', $this->tenant_id)
                ->whereIn('parent_id', $queue)
                ->pluck('id')
                ->all();

            foreach ($childIds as $childId) {
                if (! in_array($childId, $ids, true)) {
                    $ids[] = $childId;
                }
            }

            $queue = $childIds;
        }

        return $ids;
    }
}
