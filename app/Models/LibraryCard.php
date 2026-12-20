<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryCard extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_cards';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INVALID = 'invalid';

    public const STATUS_LOST = 'lost';

    public const STATUS_REISSUED = 'reissued';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_INVALID,
        self::STATUS_LOST,
        self::STATUS_REISSUED,
    ];

    protected $fillable = [
        'tenant_id',
        'member_id',
        'template_id',
        'card_number',
        'barcode',
        'qr_code',
        'issue_date',
        'expiry_date',
        'status',
        'reissue_fee',
        'reissued_from_card_id',
        'reissue_reason',
        'invalidated_at',
        'reissued_at',
        'issued_by',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
            'reissue_fee' => 'decimal:2',
            'invalidated_at' => 'datetime',
            'reissued_at' => 'datetime',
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

    public function template(): BelongsTo
    {
        return $this->belongsTo(LibraryCardTemplate::class, 'template_id');
    }

    public function reissuedFrom(): BelongsTo
    {
        return $this->belongsTo(LibraryCard::class, 'reissued_from_card_id');
    }

    public function reissues(): HasMany
    {
        return $this->hasMany(LibraryCard::class, 'reissued_from_card_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function isCurrentlyValid(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ($this->expiry_date === null || ! $this->expiry_date->copy()->endOfDay()->isPast());
    }

    public static function generateCardNumber(string $tenantId, string $memberType): string
    {
        $prefix = 'LIB-'.strtoupper(substr($memberType, 0, 3)).'-';
        $sequence = self::where('tenant_id', $tenantId)->count() + 1;
        $candidate = $prefix.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT);
        while (self::where('tenant_id', $tenantId)->where('card_number', $candidate)->exists()) {
            $sequence++;
            $candidate = $prefix.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    public static function generateQrToken(string $tenantId): string
    {
        do {
            $token = 'LIBCARD-'.strtoupper(substr(str_replace('-', '', $tenantId), 0, 8)).'-'.strtoupper(bin2hex(random_bytes(8)));
        } while (self::where('qr_code', $token)->exists());

        return $token;
    }
}
