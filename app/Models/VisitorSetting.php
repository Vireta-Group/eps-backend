<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitorSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'visitor_settings';

    public const DEFAULTS = [
        'visit_duration_limit_minutes' => 120,
        'overstay_reminder_minutes' => 30,
        'host_response_timeout_minutes' => 5,
        'badge_printer_type' => 'thermal',
        'badge_size' => 'id_card',
        'id_retention_days' => 90,
    ];

    public const PRINTER_TYPES = ['thermal', 'inkjet', 'sticker', 'lanyard'];

    public const BADGE_SIZES = ['id_card', 'sticker', 'lanyard'];

    protected $fillable = [
        'tenant_id',
        'visit_duration_limit_minutes',
        'overstay_reminder_minutes',
        'host_response_timeout_minutes',
        'alternate_host_user_id',
        'waiting_area',
        'badge_template',
        'badge_printer_type',
        'badge_size',
        'id_retention_days',
        'contact_phone',
        'blacklist_instructions',
        'notes',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'visit_duration_limit_minutes' => 'integer',
            'overstay_reminder_minutes' => 'integer',
            'host_response_timeout_minutes' => 'integer',
            'badge_template' => 'array',
            'id_retention_days' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
