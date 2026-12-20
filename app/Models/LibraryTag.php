<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class LibraryTag extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_tags';

    protected $fillable = [
        'tenant_id',
        'name',
        'color',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function books(): BelongsToMany
    {
        return $this->belongsToMany(LibraryBook::class, 'library_book_tags', 'tag_id', 'book_id');
    }
}
