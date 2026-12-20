<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryDigitalResource extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_digital_resources';

    public const FILE_TYPES = ['pdf', 'epub', 'mobi', 'docx', 'ppt', 'mp4', 'link', 'mp3', 'image'];

    public const SOURCES = ['publisher', 'free_resource', 'custom'];

    public const LICENSE_TYPES = ['open_access', 'school_licensed', 'restricted_class_only'];

    public const ACCESS_LEVELS = ['all_members', 'specific_class', 'teachers_only', 'admin_only'];

    public const SCAN_PENDING = 'pending';

    public const SCAN_CLEAN = 'clean';

    public const SCAN_INFECTED = 'infected';

    public const SCAN_SKIPPED = 'skipped';

    public const SCAN_FAILED = 'failed';

    public const SCAN_STATUSES = [
        self::SCAN_PENDING,
        self::SCAN_CLEAN,
        self::SCAN_INFECTED,
        self::SCAN_SKIPPED,
        self::SCAN_FAILED,
    ];

    protected $fillable = [
        'tenant_id',
        'title',
        'title_bn',
        'author',
        'subject',
        'category_id',
        'class_level',
        'file_type',
        'file_name',
        'file_path',
        'external_url',
        'mime_type',
        'file_size_bytes',
        'upload_date',
        'source',
        'license_type',
        'copyright_note',
        'access_level',
        'class_ids',
        'storage_disk',
        'virus_scan_status',
        'virus_scanned_at',
        'virus_scan_details',
        'max_simultaneous_access',
        'total_pages',
        'download_prevented',
        'print_prevented',
        'copy_prevented',
        'screen_recording_detect',
        'watermark_enabled',
        'access_time_limit_minutes',
        'is_active',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'class_ids' => 'array',
            'upload_date' => 'datetime',
            'virus_scanned_at' => 'datetime',
            'file_size_bytes' => 'integer',
            'max_simultaneous_access' => 'integer',
            'total_pages' => 'integer',
            'access_time_limit_minutes' => 'integer',
            'download_prevented' => 'boolean',
            'print_prevented' => 'boolean',
            'copy_prevented' => 'boolean',
            'screen_recording_detect' => 'boolean',
            'watermark_enabled' => 'boolean',
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(LibraryCategory::class, 'category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function borrowings(): HasMany
    {
        return $this->hasMany(LibraryDigitalBorrowing::class, 'resource_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(LibraryDigitalReservation::class, 'resource_id');
    }

    public function readingProgress(): HasMany
    {
        return $this->hasMany(LibraryReadingProgress::class, 'resource_id');
    }

    public function chapterLogs(): HasMany
    {
        return $this->hasMany(LibraryReadingChapterLog::class, 'resource_id');
    }

    public function displayTitle(): string
    {
        return $this->title ?: ($this->title_bn ?? 'Untitled');
    }

    public function isNewAddition(int $days = 30): bool
    {
        return $this->created_at !== null && $this->created_at->gte(now()->subDays($days));
    }

    public function effectiveMaxSimultaneousAccess(?LibrarySetting $settings = null): int
    {
        $value = $this->max_simultaneous_access
            ?? $settings?->digital_default_simultaneous_access
            ?? LibrarySetting::DEFAULTS['digital_default_simultaneous_access'];

        return max(1, (int) $value);
    }

    public function effectiveTimeLimitMinutes(?LibrarySetting $settings = null): ?int
    {
        $value = $this->access_time_limit_minutes
            ?? $settings?->digital_default_time_limit_minutes;

        return $value !== null && (int) $value > 0 ? (int) $value : null;
    }

    public function isExternalLink(): bool
    {
        return $this->file_type === 'link' || ($this->file_path === null && $this->external_url !== null);
    }
}
