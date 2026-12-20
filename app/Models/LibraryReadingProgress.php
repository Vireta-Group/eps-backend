<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryReadingProgress extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_reading_progress';

    protected $fillable = [
        'tenant_id',
        'member_id',
        'resource_id',
        'last_page',
        'total_pages',
        'progress_percent',
        'last_position',
        'current_chapter',
        'current_section',
        'font_size',
        'background_color',
        'reading_mode',
        'total_reading_seconds',
        'started_at',
        'last_read_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'last_page' => 'integer',
            'total_pages' => 'integer',
            'progress_percent' => 'decimal:2',
            'font_size' => 'integer',
            'total_reading_seconds' => 'integer',
            'started_at' => 'datetime',
            'last_read_at' => 'datetime',
            'completed_at' => 'datetime',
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
