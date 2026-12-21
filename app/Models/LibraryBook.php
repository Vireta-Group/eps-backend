<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryBook extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_books';

    public const LANGUAGES = ['bn', 'en', 'ar', 'other'];

    public const BOOK_SIZES = ['A4', 'A5', 'Custom'];

    public const COVER_TYPES = ['hard', 'soft', 'spiral'];

    public const AGE_GROUPS = ['children', 'young_adult', 'general'];

    public const AUTHOR_ROLES = ['author', 'editor', 'translator'];

    public const DEWEY_CLASSES = [
        '000' => 'Computer Science, Information',
        '100' => 'Philosophy & Psychology',
        '200' => 'Religion',
        '300' => 'Social Sciences',
        '400' => 'Language',
        '500' => 'Science',
        '600' => 'Technology',
        '700' => 'Arts & Recreation',
        '800' => 'Literature',
        '900' => 'History & Geography',
    ];

    protected $fillable = [
        'tenant_id',
        'import_batch_id',
        'title_bn',
        'title_en',
        'subtitle',
        'publisher_name',
        'publication_place',
        'publication_year',
        'edition',
        'isbn10',
        'isbn13',
        'issn',
        'language',
        'total_pages',
        'book_size',
        'cover_type',
        'cover_image_path',
        'table_of_contents_path',
        'summary',
        'subject',
        'keywords',
        'dewey_number',
        'class_level',
        'age_group',
        'series_name',
        'volume_number',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'publication_year' => 'integer',
            'total_pages' => 'integer',
            'keywords' => 'array',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(LibraryImportBatch::class, 'import_batch_id');
    }

    public function authors(): HasMany
    {
        return $this->hasMany(LibraryBookAuthor::class, 'book_id')->orderBy('display_order');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(LibraryCategory::class, 'library_book_categories', 'book_id', 'category_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(LibraryTag::class, 'library_book_tags', 'book_id', 'tag_id');
    }

    public function copies(): HasMany
    {
        return $this->hasMany(LibraryBookCopy::class, 'book_id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(LibraryIssue::class, 'book_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(LibraryReservation::class, 'book_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(LibraryBookReview::class, 'book_id')->orderByDesc('created_at');
    }

    public function weedingRecommendations(): HasMany
    {
        return $this->hasMany(LibraryWeedingRecommendation::class, 'book_id');
    }

    public function purchaseRecommendations(): HasMany
    {
        return $this->hasMany(LibraryPurchaseRecommendation::class, 'book_id');
    }

    public function readingListItems(): HasMany
    {
        return $this->hasMany(LibraryReadingListItem::class, 'book_id');
    }

    public function displayTitle(): string
    {
        return $this->title_en ?: ($this->title_bn ?: 'Untitled');
    }

    /**
     * Copy status summary (total / available / borrowed / reserved / lost-damaged).
     */
    public function copySummary(): array
    {
        $copies = $this->relationLoaded('copies') ? $this->copies : $this->copies()->get();

        $summary = ['total' => $copies->count()];
        foreach (LibraryBookCopy::STATUSES as $status) {
            $summary[$status] = $copies->where('status', $status)->count();
        }
        $summary['lost_damaged'] = $summary[LibraryBookCopy::STATUS_LOST] + $summary[LibraryBookCopy::STATUS_DAMAGED];
        $summary['misplaced'] = $copies->filter(fn (LibraryBookCopy $copy) => $copy->isMisplaced())->count();

        return $summary;
    }

    public function shortTitle(int $length = 40): string
    {
        $title = $this->displayTitle();

        return mb_strlen($title) > $length ? mb_substr($title, 0, $length - 1).'…' : $title;
    }

    public function authorsByRole(string $role): array
    {
        return $this->authors
            ->where('role', $role)
            ->pluck('name')
            ->values()
            ->all();
    }

    public function deweyClassLabel(): ?string
    {
        if (! $this->dewey_number) {
            return null;
        }

        $prefix = substr($this->dewey_number, 0, 1).'00';

        return self::DEWEY_CLASSES[$prefix] ?? null;
    }

    public static function isValidDewey(?string $number): bool
    {
        if ($number === null || $number === '') {
            return true;
        }

        return (bool) preg_match('/^\d{3}(\.\d{1,4})?$/', $number);
    }

    public static function normalizeIsbn(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = strtoupper(preg_replace('/[^0-9Xx]/', '', $value));

        return $clean === '' ? null : $clean;
    }

    public static function isValidIsbn10(?string $isbn): bool
    {
        if (! $isbn || ! preg_match('/^\d{9}[\dX]$/', $isbn)) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $digit = $isbn[$i] === 'X' ? 10 : (int) $isbn[$i];
            $sum += $digit * (10 - $i);
        }

        return $sum % 11 === 0;
    }

    public static function isValidIsbn13(?string $isbn): bool
    {
        if (! $isbn || ! preg_match('/^\d{13}$/', $isbn)) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 13; $i++) {
            $sum += (int) $isbn[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        return $sum % 10 === 0;
    }

    public static function isbn10To13(string $isbn10): string
    {
        $core = '978'.substr($isbn10, 0, 9);
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $core[$i] * ($i % 2 === 0 ? 1 : 3);
        }
        $check = (10 - ($sum % 10)) % 10;

        return $core.$check;
    }

    public static function isbn13To10(string $isbn13): ?string
    {
        if (! str_starts_with($isbn13, '978')) {
            return null;
        }

        $core = substr($isbn13, 3, 9);
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $core[$i] * (10 - $i);
        }
        $rem = $sum % 11;
        $check = $rem === 0 ? '0' : ($rem === 1 ? 'X' : (string) (11 - $rem));

        return $core.$check;
    }
}
