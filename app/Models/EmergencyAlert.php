<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmergencyAlert extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_alerts';

    public const STATUSES = ['active', 'all_clear', 'cancelled'];

    public const TARGET_TYPES = [
        'all' => 'All (Staff, Parents & Students)',
        'staff' => 'Staff Only',
        'building' => 'Specific Building',
        'security_team' => 'Security Team Only',
        'first_responders' => 'First Responders',
        'custom' => 'Custom Users',
    ];

    public const CHANNELS = [
        'app_push' => 'App Critical Push Notification',
        'sms' => 'SMS (Staff & Parents)',
        'pa_system' => 'PA System Announcement',
        'digital_signage' => 'Digital Signage Screen',
        'email' => 'Email (Formal Notification)',
        'whatsapp' => 'WhatsApp Bulk Message',
    ];

    protected $fillable = [
        'tenant_id',
        'alert_code',
        'emergency_type_id',
        'emergency_type_code',
        'emergency_type_name',
        'color_code',
        'alert_sound',
        'escalation_level',
        'protocol_id',
        'title',
        'location',
        'instructions',
        'emergency_contact_numbers',
        'assembly_point',
        'update_link',
        'channels',
        'pa_system_enabled',
        'digital_signage_enabled',
        'digital_signage_message',
        'target_type',
        'target_label',
        'target_building',
        'target_user_ids',
        'target_count',
        'status',
        'issued_by',
        'issued_at',
        'cancelled_by',
        'cancelled_at',
        'cancel_reason',
        'all_clear_by',
        'all_clear_at',
        'all_clear_message',
        'last_update_at',
        'followup_reminder_sent_at',
        'notified_count',
        'notification_result',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'emergency_contact_numbers' => 'array',
            'channels' => 'array',
            'target_user_ids' => 'array',
            'notification_result' => 'array',
            'pa_system_enabled' => 'boolean',
            'digital_signage_enabled' => 'boolean',
            'escalation_level' => 'integer',
            'target_count' => 'integer',
            'notified_count' => 'integer',
            'issued_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'all_clear_at' => 'datetime',
            'last_update_at' => 'datetime',
            'followup_reminder_sent_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function emergencyType(): BelongsTo
    {
        return $this->belongsTo(EmergencyType::class, 'emergency_type_id');
    }

    public function protocol(): BelongsTo
    {
        return $this->belongsTo(EmergencyProtocol::class, 'protocol_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function allClearBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'all_clear_by');
    }

    public function acknowledgements(): HasMany
    {
        return $this->hasMany(EmergencyAlertAcknowledgement::class, 'alert_id');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(EmergencyAlertUpdate::class, 'alert_id');
    }
}
