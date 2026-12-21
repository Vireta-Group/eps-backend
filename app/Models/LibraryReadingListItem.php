<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryReadingListItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_reading_list_items';

    protected $fillable = [
        'tenant_id',
        'reading_list_id',
        'book_id',
        'notes',
        'added_at',
    ];

    protected function casts(): array
    {
        return [
            'added_at' => 'datetime',
        ];
    }

    public function readingList(): BelongsTo
    {
        return $this->belongsTo(LibraryReadingList::class, 'reading_list_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }
}
