<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryPolicy extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_policies';

    public const TYPES = LibraryMember::TYPES;

    protected $fillable = [
        'tenant_id',
        'name',
        'member_type',
        'class_id',
        'max_books',
        'max_days',
        'max_renewals',
        'fine_per_day',
        'max_reservations',
        'max_digital_borrowings',
        'is_active',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'max_books' => 'integer',
            'max_days' => 'integer',
            'max_renewals' => 'integer',
            'fine_per_day' => 'decimal:2',
            'max_reservations' => 'integer',
            'max_digital_borrowings' => 'integer',
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * Doc 11 default policies per member type.
     */
    public const DEFAULTS = [
        LibraryMember::TYPE_STUDENT => [
            'max_books' => 3,
            'max_days' => 14,
            'max_renewals' => 2,
            'fine_per_day' => 2,
            'max_reservations' => 2,
        ],
        LibraryMember::TYPE_TEACHER => [
            'max_books' => 10,
            'max_days' => 30,
            'max_renewals' => 5,
            'fine_per_day' => 5,
            'max_reservations' => 5,
        ],
        LibraryMember::TYPE_STAFF => [
            'max_books' => 5,
            'max_days' => 21,
            'max_renewals' => 3,
            'fine_per_day' => 3,
            'max_reservations' => 3,
        ],
        LibraryMember::TYPE_GUEST => [
            'max_books' => 2,
            'max_days' => 7,
            'max_renewals' => 1,
            'fine_per_day' => 2,
            'max_reservations' => 1,
        ],
    ];

    /**
     * Doc 11 class-based student limits:
     * Class 1-5: 2 books / 7 days; Class 6-10: 3 books / 14 days.
     */
    public static function defaultsFor(string $memberType, ?int $classOrder = null): array
    {
        $defaults = self::DEFAULTS[$memberType] ?? self::DEFAULTS[LibraryMember::TYPE_GUEST];

        if ($memberType === LibraryMember::TYPE_STUDENT && $classOrder !== null) {
            if ($classOrder >= 1 && $classOrder <= 5) {
                $defaults['max_books'] = 2;
                $defaults['max_days'] = 7;
            } elseif ($classOrder >= 6 && $classOrder <= 10) {
                $defaults['max_books'] = 3;
                $defaults['max_days'] = 14;
            }
        }

        return $defaults;
    }
}
