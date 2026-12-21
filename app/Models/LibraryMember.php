<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LibraryMember extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_members';

    public const TYPE_STUDENT = 'student';

    public const TYPE_TEACHER = 'teacher';

    public const TYPE_STAFF = 'staff';

    public const TYPE_GUEST = 'guest';

    public const TYPES = [self::TYPE_STUDENT, self::TYPE_TEACHER, self::TYPE_STAFF, self::TYPE_GUEST];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_INACTIVE,
        self::STATUS_SUSPENDED,
        self::STATUS_BLOCKED,
    ];

    protected $fillable = [
        'tenant_id',
        'member_id',
        'member_type',
        'student_id',
        'teacher_id',
        'employee_id',
        'user_id',
        'name_bn',
        'name_en',
        'photo_path',
        'class_id',
        'section_id',
        'roll_number',
        'department',
        'designation',
        'phone',
        'email',
        'membership_start_date',
        'membership_expiry_date',
        'status',
        'status_reason',
        'borrowing_suspended',
        'borrowing_suspended_at',
        'borrowing_suspended_until',
        'borrowing_suspend_reason',
        'borrowing_suspended_by',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'membership_start_date' => 'date:Y-m-d',
            'membership_expiry_date' => 'date:Y-m-d',
            'borrowing_suspended' => 'boolean',
            'borrowing_suspended_at' => 'datetime',
            'borrowing_suspended_until' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class, 'teacher_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(SchoolSection::class, 'section_id');
    }

    public function overrides(): HasMany
    {
        return $this->hasMany(LibraryLimitOverride::class, 'member_id')->orderByDesc('created_at');
    }

    public function activeOverride(): HasOne
    {
        return $this->hasOne(LibraryLimitOverride::class, 'member_id')
            ->where('status', LibraryLimitOverride::STATUS_ACTIVE)
            ->where(function ($q) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->ofMany('created_at', 'max');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(LibraryMemberStatusHistory::class, 'member_id')->orderByDesc('created_at');
    }

    public function cards(): HasMany
    {
        return $this->hasMany(LibraryCard::class, 'member_id')->orderByDesc('created_at');
    }

    public function activeCard(): HasOne
    {
        return $this->hasOne(LibraryCard::class, 'member_id')
            ->where('status', LibraryCard::STATUS_ACTIVE)
            ->ofMany('created_at', 'max');
    }

    public function digitalBorrowings(): HasMany
    {
        return $this->hasMany(LibraryDigitalBorrowing::class, 'member_id')->orderByDesc('borrowed_at');
    }

    public function digitalReservations(): HasMany
    {
        return $this->hasMany(LibraryDigitalReservation::class, 'member_id')->orderByDesc('requested_at');
    }

    public function readingProgress(): HasMany
    {
        return $this->hasMany(LibraryReadingProgress::class, 'member_id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(LibraryIssue::class, 'member_id')->orderByDesc('issued_at');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(LibraryReservation::class, 'member_id')->orderByDesc('reserved_at');
    }

    public function fines(): HasMany
    {
        return $this->hasMany(LibraryFine::class, 'member_id')->orderByDesc('created_at');
    }

    public function lostBooks(): HasMany
    {
        return $this->hasMany(LibraryLostBook::class, 'member_id')->orderByDesc('reported_at');
    }

    public function readingLists(): HasMany
    {
        return $this->hasMany(LibraryReadingList::class, 'member_id')->orderByDesc('created_at');
    }

    public function bookReviews(): HasMany
    {
        return $this->hasMany(LibraryBookReview::class, 'member_id')->orderByDesc('created_at');
    }

    public function searchHistories(): HasMany
    {
        return $this->hasMany(LibrarySearchHistory::class, 'member_id')->orderByDesc('created_at');
    }

    public function displayName(): string
    {
        return $this->name_bn ?: ($this->name_en ?: $this->member_id);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function hasActiveBorrowingSuspension(): bool
    {
        if (! $this->borrowing_suspended) {
            return false;
        }

        return $this->borrowing_suspended_until === null || $this->borrowing_suspended_until->isFuture();
    }
}
