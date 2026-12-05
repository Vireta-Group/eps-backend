<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationTriggerRule extends Model
{
    use HasUuids;

    protected $table = 'notification_trigger_rules';

    public const PRIORITY_LOW = 'low';

    public const PRIORITY_NORMAL = 'normal';

    public const PRIORITY_HIGH = 'high';

    protected $fillable = [
        'tenant_id',
        'rule_name',
        'event_key',
        'channels',
        'audience',
        'priority',
        'cooldown_minutes',
        'quiet_hours',
        'is_active',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'channels' => 'array',
            'audience' => 'array',
            'quiet_hours' => 'array',
            'cooldown_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Audience এর human-readable বর্ণনা (UI list এর জন্য)।
     */
    public function audienceLabel(): string
    {
        $audience = $this->audience ?? [];
        $type = $audience['type'] ?? 'all';

        return match ($type) {
            'all' => 'সব Users',
            'roles' => 'Roles: '.implode(', ', (array) ($audience['role_slugs'] ?? [])),
            'users' => count((array) ($audience['user_ids'] ?? [])).' জন User',
            'students' => 'Students ('.count((array) ($audience['class_ids'] ?? [])).' class / '
                .count((array) ($audience['section_ids'] ?? [])).' section)',
            'parents' => 'Guardians ('.count((array) ($audience['class_ids'] ?? [])).' class / '
                .count((array) ($audience['section_ids'] ?? [])).' section)',
            default => (string) $type,
        };
    }
}
