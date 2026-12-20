<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibrarySetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_settings';

    protected $fillable = [
        'tenant_id',
        'digital_max_file_size_mb',
        'virus_scan_enabled',
        'digital_max_borrowings',
        'digital_borrowing_period_days',
        'digital_max_renewals',
        'digital_reservation_expiry_days',
        'digital_default_simultaneous_access',
        'digital_default_time_limit_minutes',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'virus_scan_enabled' => 'boolean',
            'digital_max_file_size_mb' => 'integer',
            'digital_max_borrowings' => 'integer',
            'digital_borrowing_period_days' => 'integer',
            'digital_max_renewals' => 'integer',
            'digital_reservation_expiry_days' => 'integer',
            'digital_default_simultaneous_access' => 'integer',
            'digital_default_time_limit_minutes' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Built-in defaults required by Doc 11.
     */
    public const DEFAULTS = [
        'digital_max_file_size_mb' => 50,
        'virus_scan_enabled' => true,
        'digital_max_borrowings' => 3,
        'digital_borrowing_period_days' => 14,
        'digital_max_renewals' => 2,
        'digital_reservation_expiry_days' => 3,
        'digital_default_simultaneous_access' => 1,
        'digital_default_time_limit_minutes' => null,
    ];

    public static function forTenant(string $tenantId): self
    {
        return self::firstOrCreate(
            ['tenant_id' => $tenantId],
            self::DEFAULTS
        );
    }
}
