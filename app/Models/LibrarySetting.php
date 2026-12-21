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
        'due_date_calculation',
        'extend_due_date_for_holidays',
        'fine_calculation_method',
        'fine_cap_type',
        'fine_max_fixed',
        'fine_book_price_cap_percent',
        'reservation_hold_days',
        'reservation_reminder_hours',
        'waive_librarian_max_amount',
        'lost_processing_fee',
        'depreciation_rate_percent',
        'low_stock_threshold',
        'weeding_no_issue_years',
        'opac_public_enabled',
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
            'extend_due_date_for_holidays' => 'boolean',
            'fine_max_fixed' => 'decimal:2',
            'fine_book_price_cap_percent' => 'decimal:2',
            'reservation_hold_days' => 'integer',
            'reservation_reminder_hours' => 'integer',
            'waive_librarian_max_amount' => 'decimal:2',
            'lost_processing_fee' => 'decimal:2',
            'depreciation_rate_percent' => 'decimal:2',
            'low_stock_threshold' => 'integer',
            'weeding_no_issue_years' => 'integer',
            'opac_public_enabled' => 'boolean',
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
        'due_date_calculation' => 'calendar',
        'extend_due_date_for_holidays' => true,
        'fine_calculation_method' => 'calendar',
        'fine_cap_type' => 'fixed',
        'fine_max_fixed' => 500,
        'fine_book_price_cap_percent' => 50,
        'reservation_hold_days' => 3,
        'reservation_reminder_hours' => 24,
        'waive_librarian_max_amount' => null,
        'lost_processing_fee' => 0,
        'depreciation_rate_percent' => 10,
        'low_stock_threshold' => 2,
        'weeding_no_issue_years' => 5,
        'opac_public_enabled' => true,
    ];

    public static function forTenant(string $tenantId): self
    {
        return self::firstOrCreate(
            ['tenant_id' => $tenantId],
            self::DEFAULTS
        );
    }
}
