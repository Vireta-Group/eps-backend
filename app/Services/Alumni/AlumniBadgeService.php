<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniBadge;
use App\Models\AlumniContact;
use App\Models\AlumniEventInvitee;
use App\Models\AlumniLoginHistory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AlumniBadgeService
{
    use AlumniHelpers;

    public const BADGE_DEFINITIONS = [
        AlumniBadge::TYPE_PROFILE_COMPLETE => [
            'label' => 'Profile Complete',
            'description' => 'Completed the alumni profile with school, professional and contact information.',
            'icon' => 'check_circle',
            'auto' => true,
        ],
        AlumniBadge::TYPE_VERIFIED_CONTACT => [
            'label' => 'Verified Contact',
            'description' => 'Email address or mobile number has been verified.',
            'icon' => 'verified',
            'auto' => true,
        ],
        AlumniBadge::TYPE_EARLY_ADOPTER => [
            'label' => 'Early Adopter',
            'description' => 'One of the first 100 alumni to activate an account in the portal.',
            'icon' => 'rocket_launch',
            'auto' => true,
        ],
        AlumniBadge::TYPE_ACTIVE_MEMBER => [
            'label' => 'Active Member',
            'description' => 'Regularly logs in to the alumni portal (5+ logins in the last 90 days).',
            'icon' => 'bolt',
            'auto' => true,
        ],
        AlumniBadge::TYPE_DONOR => [
            'label' => 'Donor',
            'description' => 'Contributed to an alumni donation campaign.',
            'icon' => 'volunteer_activism',
            'auto' => true,
        ],
        AlumniBadge::TYPE_MENTOR => [
            'label' => 'Mentor',
            'description' => 'Available to mentor current students and fellow alumni.',
            'icon' => 'school',
            'auto' => true,
        ],
        AlumniBadge::TYPE_EVENT_ATTENDEE => [
            'label' => 'Event Attendee',
            'description' => 'Confirmed attendance at an alumni event.',
            'icon' => 'event_available',
            'auto' => true,
        ],
        AlumniBadge::TYPE_CUSTOM => [
            'label' => 'Custom Badge',
            'description' => 'Special recognition awarded by the school administration.',
            'icon' => 'military_tech',
            'auto' => false,
        ],
    ];

    public function meta(string $tenantId): array
    {
        $base = AlumniBadge::where('tenant_id', $tenantId);

        return [
            'feature' => 'Alumni Badge System',
            'types' => $this->keyOptions(AlumniBadge::TYPES),
            'sources' => $this->keyOptions([
                AlumniBadge::SOURCE_AUTO => 'Automatically Earned',
                AlumniBadge::SOURCE_MANUAL => 'Awarded by School',
            ]),
            'statuses' => [
                ['value' => AlumniBadge::STATUS_ACTIVE, 'label' => 'Active'],
                ['value' => AlumniBadge::STATUS_REVOKED, 'label' => 'Revoked'],
            ],
            'badge_definitions' => $this->definitionsPayload(),
            'stats' => [
                'total' => (clone $base)->count(),
                'active' => (clone $base)->where('status', AlumniBadge::STATUS_ACTIVE)->count(),
                'revoked' => (clone $base)->where('status', AlumniBadge::STATUS_REVOKED)->count(),
                'custom' => (clone $base)->where('is_custom', true)->count(),
                'shared' => (clone $base)->where('linkedin_share_count', '>', 0)->count(),
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function definitionsPayload(): array
    {
        $rows = [];
        foreach (self::BADGE_DEFINITIONS as $type => $definition) {
            $rows[] = [
                'badge_type' => $type,
                'badge_name' => $definition['label'],
                'badge_description' => $definition['description'],
                'badge_icon' => $definition['icon'],
                'is_auto' => $definition['auto'],
            ];
        }

        return $rows;
    }

    public function syncBadges(Alumni $alumni): array
    {
        $account = AlumniAccount::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->first();
        $contact = AlumniContact::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->first();
        $professional = $alumni->professionalProfile()->first();

        $earned = [
            AlumniBadge::TYPE_PROFILE_COMPLETE => (bool) $alumni->is_profile_complete || (int) $alumni->profile_completion_percent >= 71,
            AlumniBadge::TYPE_VERIFIED_CONTACT => (bool) (
                ($contact && ($contact->email_verified || $contact->mobile_verified))
                || $alumni->contact_verified_at !== null
            ),
            AlumniBadge::TYPE_EARLY_ADOPTER => $account !== null && $this->isEarlyAdopter($account),
            AlumniBadge::TYPE_ACTIVE_MEMBER => $this->isActiveMember($alumni),
            AlumniBadge::TYPE_DONOR => $this->isDonor($alumni),
            AlumniBadge::TYPE_MENTOR => (bool) ($professional?->mentor_available),
            AlumniBadge::TYPE_EVENT_ATTENDEE => AlumniEventInvitee::where('tenant_id', $alumni->tenant_id)
                ->where('alumni_id', $alumni->id)
                ->where('rsvp_status', AlumniEventInvitee::RSVP_YES)
                ->exists(),
        ];

        $awarded = [];
        foreach ($earned as $type => $condition) {
            $existing = AlumniBadge::where('tenant_id', $alumni->tenant_id)
                ->where('alumni_id', $alumni->id)
                ->where('badge_type', $type)
                ->where('badge_name', self::BADGE_DEFINITIONS[$type]['label'])
                ->first();

            if (! $condition) {
                if ($existing && $existing->source === AlumniBadge::SOURCE_AUTO && $existing->status === AlumniBadge::STATUS_ACTIVE && in_array($type, [AlumniBadge::TYPE_PROFILE_COMPLETE, AlumniBadge::TYPE_VERIFIED_CONTACT, AlumniBadge::TYPE_MENTOR], true)) {
                    $existing->forceFill([
                        'status' => AlumniBadge::STATUS_REVOKED,
                        'revoked_at' => now(),
                        'revoke_reason' => 'Automatic condition no longer met.',
                    ])->save();
                }
                continue;
            }

            if ($existing) {
                if (
                    $existing->source === AlumniBadge::SOURCE_AUTO
                    && $existing->status === AlumniBadge::STATUS_REVOKED
                    && $existing->revoked_by === null
                ) {
                    $existing->forceFill([
                        'status' => AlumniBadge::STATUS_ACTIVE,
                        'revoked_at' => null,
                        'revoked_by' => null,
                        'revoke_reason' => null,
                    ])->save();
                    $awarded[] = $existing->fresh();
                }
                continue;
            }

            $definition = self::BADGE_DEFINITIONS[$type];
            $badge = AlumniBadge::create([
                'tenant_id' => $alumni->tenant_id,
                'alumni_id' => $alumni->id,
                'badge_type' => $type,
                'badge_name' => $definition['label'],
                'badge_description' => $definition['description'],
                'badge_icon' => $definition['icon'],
                'source' => AlumniBadge::SOURCE_AUTO,
                'is_custom' => false,
                'status' => AlumniBadge::STATUS_ACTIVE,
                'awarded_at' => now(),
            ]);
            $awarded[] = $badge;
            $this->announceBadge($alumni, $badge, $account);
        }

        if ($awarded !== []) {
            $this->alumniLogAudit(
                $alumni->tenant_id,
                null,
                'alumni_badge_synced',
                'alumni',
                $alumni->id,
                null,
                ['awarded' => array_map(fn (AlumniBadge $b) => $b->badge_name, $awarded)]
            );
        }

        return [
            'awarded' => array_map(fn (AlumniBadge $badge) => $this->badgePayload($badge), $awarded),
            'total_active' => AlumniBadge::where('tenant_id', $alumni->tenant_id)
                ->where('alumni_id', $alumni->id)
                ->where('status', AlumniBadge::STATUS_ACTIVE)
                ->count(),
        ];
    }

    protected function isEarlyAdopter(AlumniAccount $account): bool
    {
        try {
            $before = AlumniAccount::where('tenant_id', $account->tenant_id)
                ->where(function ($q) use ($account) {
                    $q->where('created_at', '<', $account->created_at)
                        ->orWhere(function ($inner) use ($account) {
                            $inner->where('created_at', $account->created_at)
                                ->where('id', '<=', $account->id);
                        });
                })
                ->count();

            return $before <= 100;
        } catch (\Throwable) {
            return false;
        }
    }

    protected function isActiveMember(Alumni $alumni): bool
    {
        try {
            return AlumniLoginHistory::where('tenant_id', $alumni->tenant_id)
                ->where('alumni_id', $alumni->id)
                ->where('status', AlumniLoginHistory::STATUS_SUCCESS)
                ->where('logged_in_at', '>=', now()->subDays(90))
                ->count() >= 5;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Donor badge is guarded until the donation module table exists (Phase 3+).
     */
    protected function isDonor(Alumni $alumni): bool
    {
        try {
            if (! Schema::hasTable('alumni_donations') || ! Schema::hasColumn('alumni_donations', 'alumni_id')) {
                return false;
            }
            $query = DB::table('alumni_donations')->where('alumni_id', $alumni->id);
            if (Schema::hasColumn('alumni_donations', 'status')) {
                $query->whereIn('status', ['completed', 'confirmed', 'paid', 'success']);
            }

            return $query->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    public function index(AlumniAccount $account): array
    {
        $alumni = $account->alumni()->firstOrFail();
        $this->syncBadges($alumni);

        $badges = AlumniBadge::where('tenant_id', $account->tenant_id)
            ->where('alumni_id', $account->alumni_id)
            ->orderByDesc('awarded_at')
            ->orderBy('badge_name')
            ->get();

        $activeTypes = $badges->where('status', AlumniBadge::STATUS_ACTIVE)->pluck('badge_type')->all();
        $available = [];
        foreach (self::BADGE_DEFINITIONS as $type => $definition) {
            if (! $definition['auto']) {
                continue;
            }
            $available[] = [
                'badge_type' => $type,
                'badge_name' => $definition['label'],
                'badge_description' => $definition['description'],
                'badge_icon' => $definition['icon'],
                'earned' => in_array($type, $activeTypes, true),
            ];
        }

        return [
            'alumni_id' => $alumni->id,
            'badges' => $badges->map(fn (AlumniBadge $badge) => $this->badgePayload($badge))->values()->all(),
            'available_badges' => $available,
            'stats' => [
                'active' => $badges->where('status', AlumniBadge::STATUS_ACTIVE)->count(),
                'revoked' => $badges->where('status', AlumniBadge::STATUS_REVOKED)->count(),
                'total' => $badges->count(),
                'shared_on_linkedin' => $badges->where('linkedin_share_count', '>', 0)->count(),
            ],
        ];
    }

    public function adminIndex(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniBadge::where('tenant_id', $tenantId)
            ->with(['alumni:id,alumni_id,full_name_en,full_name_bn,batch_id,photo_url']);

        if (! empty($filters['badge_type'])) {
            $query->where('badge_type', $filters['badge_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('badge_name', 'ilike', "%{$search}%")
                    ->orWhereHas('alumni', function ($aq) use ($search) {
                        $aq->where('full_name_en', 'ilike', "%{$search}%")
                            ->orWhere('full_name_bn', 'ilike', "%{$search}%")
                            ->orWhere('alumni_id', 'ilike', "%{$search}%");
                    });
            });
        }

        return $query->orderByDesc('awarded_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniBadge $badge) => $this->badgePayload($badge, true));
    }

    public function award(string $tenantId, string $alumniId, array $data, User $actor): array
    {
        $alumni = $this->findAlumni($tenantId, $alumniId);
        $type = (string) ($data['badge_type'] ?? AlumniBadge::TYPE_CUSTOM);
        if (! array_key_exists($type, self::BADGE_DEFINITIONS)) {
            $this->fail('Invalid badge type.', 'badge_type');
        }
        $isCustom = ! empty($data['is_custom']) || $type === AlumniBadge::TYPE_CUSTOM;
        $name = trim((string) ($data['badge_name'] ?? ''));
        if ($isCustom && $name === '') {
            $this->fail('Badge name is required for a custom badge.', 'badge_name');
        }
        if ($name === '') {
            $name = self::BADGE_DEFINITIONS[$type]['label'];
        }
        $description = $data['badge_description'] ?? self::BADGE_DEFINITIONS[$type]['description'];
        $icon = $data['badge_icon'] ?? self::BADGE_DEFINITIONS[$type]['icon'];

        $badge = AlumniBadge::where('tenant_id', $tenantId)
            ->where('alumni_id', $alumni->id)
            ->where('badge_type', $type)
            ->where('badge_name', $name)
            ->first();

        $old = $badge ? $this->badgePayload($badge) : null;
        if (! $badge) {
            $badge = AlumniBadge::create([
                'tenant_id' => $tenantId,
                'alumni_id' => $alumni->id,
                'badge_type' => $type,
                'badge_name' => $name,
                'badge_description' => $description,
                'badge_icon' => $icon,
                'source' => $isCustom ? AlumniBadge::SOURCE_MANUAL : AlumniBadge::SOURCE_AUTO,
                'is_custom' => $isCustom,
                'status' => AlumniBadge::STATUS_ACTIVE,
                'awarded_at' => now(),
                'awarded_by' => $actor->id,
            ]);
        } else {
            $badge->forceFill([
                'badge_description' => $description,
                'badge_icon' => $icon,
                'source' => AlumniBadge::SOURCE_MANUAL,
                'is_custom' => $isCustom || $badge->is_custom,
                'status' => AlumniBadge::STATUS_ACTIVE,
                'awarded_at' => $badge->awarded_at ?? now(),
                'awarded_by' => $actor->id,
                'revoked_at' => null,
                'revoked_by' => null,
                'revoke_reason' => null,
            ])->save();
        }

        $new = $this->badgePayload($badge->fresh());
        $this->alumniLogAudit($tenantId, $actor, 'alumni_badge_awarded', 'alumni_badge', $badge->id, $old, $new);
        $account = AlumniAccount::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
        $this->announceBadge($alumni, $badge, $account);

        return $new;
    }

    public function revoke(string $tenantId, string $badgeId, array $data, User $actor): array
    {
        $badge = $this->findBadge($tenantId, $badgeId);
        if ($badge->status === AlumniBadge::STATUS_REVOKED) {
            $this->fail('This badge is already revoked.', 'status');
        }
        $old = $this->badgePayload($badge);
        $badge->forceFill([
            'status' => AlumniBadge::STATUS_REVOKED,
            'revoked_at' => now(),
            'revoked_by' => $actor->id,
            'revoke_reason' => $data['reason'] ?? $data['revoke_reason'] ?? null,
        ])->save();
        $new = $this->badgePayload($badge->fresh());

        $this->alumniLogAudit($tenantId, $actor, 'alumni_badge_revoked', 'alumni_badge', $badge->id, $old, $new);

        $account = AlumniAccount::where('tenant_id', $tenantId)->where('alumni_id', $badge->alumni_id)->first();
        if ($account) {
            $this->notifyPortal(
                $account,
                'Badge Revoked',
                'The badge "'.$badge->badge_name.'" has been revoked by the school administration.',
                \App\Models\AlumniPortalNotification::TYPE_BADGE,
                null,
                ['badge_id' => $badge->id],
                '/alumni/portal/badges',
                'alumni_badge',
                $badge->id
            );
        }

        return $new;
    }

    public function share(AlumniAccount $account, string $badgeId): array
    {
        $badge = $this->findBadge($account->tenant_id, $badgeId);
        if ($badge->alumni_id !== $account->alumni_id) {
            abort(404);
        }
        if ($badge->status !== AlumniBadge::STATUS_ACTIVE) {
            $this->fail('Only active badges can be shared.', 'status');
        }

        $old = $this->badgePayload($badge);
        $badge->forceFill([
            'linkedin_shared_at' => now(),
            'linkedin_share_count' => (int) $badge->linkedin_share_count + 1,
        ])->save();

        $baseUrl = rtrim((string) config('app.url'), '/');
        $shareUrl = $baseUrl.'/alumni/portal/badges/'.$badge->id;
        $linkedinUrl = 'https://www.linkedin.com/sharing/share-offsite/?url='.rawurlencode($shareUrl);
        $new = $this->badgePayload($badge->fresh());

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_badge_shared', 'alumni_badge', $badge->id, $old, [
            'linkedin_share_count' => (int) $badge->linkedin_share_count,
            'share_url' => $shareUrl,
        ]);

        return [
            'badge' => $new,
            'share_url' => $shareUrl,
            'linkedin_share_url' => $linkedinUrl,
            'share_text' => 'I earned the "'.$badge->badge_name.'" badge on our alumni portal!',
        ];
    }

    protected function announceBadge(Alumni $alumni, AlumniBadge $badge, ?AlumniAccount $account): void
    {
        $this->notifyPortal(
            $account,
            'Badge Earned: '.$badge->badge_name,
            $badge->badge_description,
            \App\Models\AlumniPortalNotification::TYPE_BADGE,
            'alumni.badge_earned',
            ['badge_id' => $badge->id, 'badge_type' => $badge->badge_type],
            '/alumni/portal/badges',
            'alumni_badge',
            $badge->id
        );

        if ($account && filled($account->email)) {
            $tenant = Tenant::find($alumni->tenant_id);
            $baseUrl = rtrim((string) config('app.url'), '/');
            $this->sendAlumniNotification($alumni->tenant_id, 'alumni.badge_earned', 'email', [
                'alumni_name' => $alumni->full_name_en,
                'alumni_id' => $alumni->alumni_id,
                'badge_name' => $badge->badge_name,
                'badge_description' => (string) ($badge->badge_description ?? ''),
                'profile_url' => $baseUrl.'/alumni/portal/badges',
                'message' => 'Congratulations! You have earned the "'.$badge->badge_name.'" badge on the alumni portal.',
                'school_name' => $tenant?->name ?: config('app.name'),
                'date' => now()->toDateString(),
            ], $account->email);
        }
    }

    public function badgePayload(AlumniBadge $badge, bool $withAlumni = false): array
    {
        $payload = [
            'id' => $badge->id,
            'alumni_id' => $badge->alumni_id,
            'badge_type' => $badge->badge_type,
            'badge_type_label' => AlumniBadge::TYPES[$badge->badge_type] ?? $badge->badge_type,
            'badge_name' => $badge->badge_name,
            'badge_description' => $badge->badge_description,
            'badge_icon' => $badge->badge_icon,
            'source' => $badge->source,
            'source_label' => $badge->source === AlumniBadge::SOURCE_AUTO ? 'Automatically Earned' : 'Awarded by School',
            'is_custom' => (bool) $badge->is_custom,
            'status' => $badge->status,
            'status_label' => $badge->status === AlumniBadge::STATUS_ACTIVE ? 'Active' : 'Revoked',
            'awarded_at' => $badge->awarded_at?->toIso8601String(),
            'awarded_by' => $badge->awarded_by,
            'revoked_at' => $badge->revoked_at?->toIso8601String(),
            'revoke_reason' => $badge->revoke_reason,
            'linkedin_shared_at' => $badge->linkedin_shared_at?->toIso8601String(),
            'linkedin_share_count' => (int) $badge->linkedin_share_count,
        ];

        if ($withAlumni) {
            $payload['alumni'] = $badge->alumni ? [
                'id' => $badge->alumni->id,
                'alumni_id' => $badge->alumni->alumni_id,
                'full_name_en' => $badge->alumni->full_name_en,
                'full_name_bn' => $badge->alumni->full_name_bn,
                'photo_url' => $badge->alumni->photo_url,
            ] : null;
        }

        return $payload;
    }

    protected function findBadge(string $tenantId, string $id): AlumniBadge
    {
        if (! \Illuminate\Support\Str::isUuid($id)) {
            abort(404);
        }
        $badge = AlumniBadge::where('tenant_id', $tenantId)->find($id);
        if (! $badge) {
            abort(404);
        }

        return $badge;
    }
}
