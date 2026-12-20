<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryReadingChapterLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_reading_chapter_logs';

    protected $fillable = [
        'tenant_id',
        'member_id',
        'resource_id',
        'chapter_name',
        'section_name',
        'read_count',
        'duration_seconds',
        'first_read_at',
        'last_read_at',
    ];

    protected function casts(): array
    {
        return [
            'read_count' => 'integer',
            'duration_seconds' => 'integer',
            'first_read_at' => 'datetime',
            'last_read_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'member_id');
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(LibraryDigitalResource::class, 'resource_id');
    }
}
