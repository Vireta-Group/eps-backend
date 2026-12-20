<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryShelf extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_shelves';

    protected $fillable = [
        'tenant_id',
        'section_name',
        'row_name',
        'shelf_name',
        'position',
        'location_code',
        'capacity',
        'dewey_from',
        'dewey_to',
        'notes',
        'is_active',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function copies(): HasMany
    {
        return $this->hasMany(LibraryBookCopy::class, 'shelf_id');
    }

    public function originalCopies(): HasMany
    {
        return $this->hasMany(LibraryBookCopy::class, 'original_shelf_id');
    }

    public function locationLabel(): string
    {
        $parts = array_filter([
            $this->section_name,
            $this->row_name,
            $this->shelf_name,
            $this->position,
        ], fn ($p) => $p !== null && $p !== '');

        return implode(' → ', $parts);
    }

    public function matchesDewey(?string $deweyNumber): bool
    {
        if (! $deweyNumber) {
            return false;
        }

        $from = $this->dewey_from;
        $to = $this->dewey_to;

        if ($from === null || $from === '') {
            return false;
        }

        if ($to === null || $to === '') {
            return str_starts_with($deweyNumber, $from);
        }

        $n = (float) $deweyNumber;
        $lower = (float) $from;
        $upper = (float) $to;

        if ($lower > $upper) {
            [$lower, $upper] = [$upper, $lower];
        }

        return $n >= $lower && $n <= $upper;
    }
}
