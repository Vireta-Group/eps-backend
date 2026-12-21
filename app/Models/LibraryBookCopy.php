<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryBookCopy extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_book_copies';

    public const SOURCES = ['purchased', 'donated', 'government_supply', 'custom'];

    public const CONDITIONS = ['new', 'good', 'fair', 'poor', 'damaged'];

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_BORROWED = 'borrowed';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_LOST = 'lost';

    public const STATUS_DAMAGED = 'damaged';

    public const STATUS_UNDER_REPAIR = 'under_repair';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUSES = [
        self::STATUS_AVAILABLE,
        self::STATUS_BORROWED,
        self::STATUS_RESERVED,
        self::STATUS_LOST,
        self::STATUS_DAMAGED,
        self::STATUS_UNDER_REPAIR,
        self::STATUS_WITHDRAWN,
    ];

    public const BARCODE_FORMATS = ['CODE128', 'EAN13', 'CODE39'];

    public const LABEL_SIZES = [
        '40x20' => ['width_mm' => 40, 'height_mm' => 20],
        '50x25' => ['width_mm' => 50, 'height_mm' => 25],
    ];

    protected $fillable = [
        'tenant_id',
        'book_id',
        'accession_number',
        'accession_date',
        'copy_number',
        'purchase_price',
        'market_value',
        'purchase_date',
        'vendor_name',
        'source',
        'condition',
        'status',
        'current_borrower_id',
        'expected_return_date',
        'shelf_id',
        'original_shelf_id',
        'notes',
        'barcode',
        'barcode_format',
        'qr_code',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'accession_date' => 'date',
            'copy_number' => 'integer',
            'purchase_price' => 'decimal:2',
            'market_value' => 'decimal:2',
            'purchase_date' => 'date',
            'expected_return_date' => 'date',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }

    public function shelf(): BelongsTo
    {
        return $this->belongsTo(LibraryShelf::class, 'shelf_id');
    }

    public function originalShelf(): BelongsTo
    {
        return $this->belongsTo(LibraryShelf::class, 'original_shelf_id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(LibraryCopyHistory::class, 'copy_id')->orderByDesc('created_at');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(LibraryIssue::class, 'copy_id')->orderByDesc('issued_at');
    }

    public function isMisplaced(): bool
    {
        return $this->shelf_id !== null
            && $this->original_shelf_id !== null
            && $this->shelf_id !== $this->original_shelf_id;
    }

    public function qrPayload(): array
    {
        $this->loadMissing(['book.authors', 'shelf']);

        return [
            'type' => 'library_copy',
            'qr_code' => $this->qr_code,
            'copy_id' => $this->id,
            'book_id' => $this->book_id,
            'book_title' => $this->book?->displayTitle(),
            'book_title_bn' => $this->book?->title_bn,
            'book_title_en' => $this->book?->title_en,
            'authors' => $this->book ? $this->book->authorsByRole('author') : [],
            'accession_number' => $this->accession_number,
            'current_status' => $this->status,
            'shelf_location' => $this->shelf?->locationLabel(),
        ];
    }

    /**
     * Generate a tenant-unique barcode value for the requested format.
     */
    public static function generateBarcodeValue(string $tenantId, string $format, ?string $accessionNumber = null): string
    {
        if ($format === 'EAN13') {
            $base = '200'.str_pad((string) (self::where('tenant_id', $tenantId)->count() + 1), 9, '0', STR_PAD_LEFT);
            $base = substr($base, 0, 12);
            $sum = 0;
            for ($i = 0; $i < 12; $i++) {
                $sum += (int) $base[$i] * ($i % 2 === 0 ? 1 : 3);
            }
            $candidate = $base.((10 - ($sum % 10)) % 10);
            while (self::where('tenant_id', $tenantId)->where('barcode', $candidate)->exists()) {
                $num = ((int) substr($base, 3, 9)) + 1;
                $base = '200'.str_pad((string) $num, 9, '0', STR_PAD_LEFT);
                $base = substr($base, 0, 12);
                $sum = 0;
                for ($i = 0; $i < 12; $i++) {
                    $sum += (int) $base[$i] * ($i % 2 === 0 ? 1 : 3);
                }
                $candidate = $base.((10 - ($sum % 10)) % 10);
            }

            return $candidate;
        }

        $seed = $accessionNumber ?: 'LIB'.strtoupper(substr(str_replace('-', '', $tenantId), 0, 6));
        $candidate = $format === 'CODE39'
            ? strtoupper(preg_replace('/[^A-Z0-9\-\. \$\/+%]/', '-', $seed))
            : $seed;

        if ($candidate === '') {
            $candidate = 'LIB'.strtoupper(substr(str_replace('-', '', $tenantId), 0, 6));
        }

        $original = $candidate;
        $suffix = 1;
        while (self::where('tenant_id', $tenantId)->where('barcode', $candidate)->exists()) {
            $candidate = $original.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    public static function isValidBarcodeForFormat(string $barcode, string $format): bool
    {
        return match ($format) {
            'EAN13' => (bool) preg_match('/^\d{13}$/', $barcode) && self::isValidEan13($barcode),
            'CODE39' => (bool) preg_match('/^[A-Z0-9\-\. \$\/+%]{1,48}$/', $barcode),
            default => strlen($barcode) <= 60 && (bool) preg_match('/^[\x20-\x7E]+$/', $barcode),
        };
    }

    public static function isValidEan13(string $value): bool
    {
        if (! preg_match('/^\d{13}$/', $value)) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $value[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        return ((10 - ($sum % 10)) % 10) === (int) $value[12];
    }

    public static function generateQrToken(string $tenantId): string
    {
        do {
            $token = 'LIBQ-'.strtoupper(substr(str_replace('-', '', $tenantId), 0, 8)).'-'.strtoupper(bin2hex(random_bytes(8)));
        } while (self::where('qr_code', $token)->exists());

        return $token;
    }
}
