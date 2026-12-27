<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateVerificationSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'certificate_verification_settings';

    public const ERROR_CORRECTION_LEVELS = [
        'L' => 'Low (7%)',
        'M' => 'Medium (15%)',
        'Q' => 'Quartile (25%)',
        'H' => 'High (30%)',
    ];

    protected $fillable = [
        'tenant_id',
        'portal_enabled',
        'public_verification_enabled',
        'require_name_match',
        'allow_offline_verification',
        'offline_cache_hours',
        'api_enabled',
        'api_rate_limit_per_min',
        'fake_attempt_threshold',
        'fake_attempt_window_minutes',
        'notify_admin_fake_attempts',
        'notify_holder_new_location',
        'notify_holder_on_revocation',
        'qr_error_correction',
        'qr_size',
        'qr_foreground_color',
        'qr_background_color',
        'qr_quiet_zone',
        'qr_border_width',
        'qr_logo_enabled',
        'qr_logo_url',
        'verification_page_title',
        'verification_page_message',
        'revocation_policy',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'portal_enabled' => 'boolean',
            'public_verification_enabled' => 'boolean',
            'require_name_match' => 'boolean',
            'allow_offline_verification' => 'boolean',
            'offline_cache_hours' => 'integer',
            'api_enabled' => 'boolean',
            'api_rate_limit_per_min' => 'integer',
            'fake_attempt_threshold' => 'integer',
            'fake_attempt_window_minutes' => 'integer',
            'notify_admin_fake_attempts' => 'boolean',
            'notify_holder_new_location' => 'boolean',
            'notify_holder_on_revocation' => 'boolean',
            'qr_size' => 'integer',
            'qr_quiet_zone' => 'integer',
            'qr_border_width' => 'integer',
            'qr_logo_enabled' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
