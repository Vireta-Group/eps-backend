<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmergencyType extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_types';

    public const DEFAULT_TYPES = [
        'fire' => [
            'name' => 'Fire Emergency',
            'name_bn' => 'অগ্নিকাণ্ড',
            'icon' => '🔥',
            'color_code' => '#DC2626',
            'alert_sound' => 'fire_alarm',
            'escalation_level' => 5,
            'sort_order' => 1,
            'notification_template' => 'Fire emergency at {location}. {instructions}',
        ],
        'medical' => [
            'name' => 'Medical Emergency',
            'name_bn' => 'চিকিৎসা জরুরি অবস্থা',
            'icon' => '🏥',
            'color_code' => '#16A34A',
            'alert_sound' => 'medical_alert',
            'escalation_level' => 4,
            'sort_order' => 2,
            'notification_template' => 'Medical emergency at {location}. {instructions}',
        ],
        'security_threat' => [
            'name' => 'Security Threat',
            'name_bn' => 'নিরাপত্তা হুমকি',
            'icon' => '🚨',
            'color_code' => '#EA580C',
            'alert_sound' => 'security_siren',
            'escalation_level' => 5,
            'sort_order' => 3,
            'notification_template' => 'Security threat at {location}. {instructions}',
        ],
        'natural_disaster' => [
            'name' => 'Natural Disaster',
            'name_bn' => 'প্রাকৃতিক দুর্যোগ',
            'icon' => '🌊',
            'color_code' => '#2563EB',
            'alert_sound' => 'disaster_alarm',
            'escalation_level' => 5,
            'sort_order' => 4,
            'notification_template' => 'Natural disaster ({location}). {instructions}',
        ],
        'power_failure' => [
            'name' => 'Power Failure',
            'name_bn' => 'বিদ্যুৎ বিভ্রাট',
            'icon' => '⚡',
            'color_code' => '#CA8A04',
            'alert_sound' => 'power_alert',
            'escalation_level' => 2,
            'sort_order' => 5,
            'notification_template' => 'Power failure at {location}. {instructions}',
        ],
        'gas_leak' => [
            'name' => 'Gas Leak',
            'name_bn' => 'গ্যাস লিক',
            'icon' => '☠️',
            'color_code' => '#65A30D',
            'alert_sound' => 'gas_alarm',
            'escalation_level' => 5,
            'sort_order' => 6,
            'notification_template' => 'Gas leak at {location}. {instructions}',
        ],
        'intruder_alert' => [
            'name' => 'Intruder Alert',
            'name_bn' => 'অনুপ্রবেশকারী সতর্কতা',
            'icon' => '🔒',
            'color_code' => '#7C3AED',
            'alert_sound' => 'lockdown_alarm',
            'escalation_level' => 5,
            'sort_order' => 7,
            'notification_template' => 'Intruder alert at {location}. {instructions}',
        ],
        'chemical_hazard' => [
            'name' => 'Chemical Hazard',
            'name_bn' => 'রাসায়নিক বিপদ',
            'icon' => '🧪',
            'color_code' => '#9333EA',
            'alert_sound' => 'hazard_alarm',
            'escalation_level' => 5,
            'sort_order' => 8,
            'notification_template' => 'Chemical hazard at {location}. {instructions}',
        ],
        'custom' => [
            'name' => 'Custom Emergency',
            'name_bn' => 'কাস্টম জরুরি অবস্থা',
            'icon' => '⚠️',
            'color_code' => '#475569',
            'alert_sound' => 'general_alarm',
            'escalation_level' => 3,
            'sort_order' => 99,
            'notification_template' => 'Emergency at {location}. {instructions}',
        ],
    ];

    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'name_bn',
        'icon',
        'color_code',
        'alert_sound',
        'default_protocol_id',
        'notification_template',
        'escalation_level',
        'is_system',
        'is_active',
        'sort_order',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'escalation_level' => 'integer',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function defaultProtocol(): BelongsTo
    {
        return $this->belongsTo(EmergencyProtocol::class, 'default_protocol_id');
    }

    public function protocols(): HasMany
    {
        return $this->hasMany(EmergencyProtocol::class, 'emergency_type_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
