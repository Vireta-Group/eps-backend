<?php

namespace App\Services\Library;

use App\Models\LibraryDigitalBorrowing;
use App\Models\LibraryDigitalReservation;
use App\Models\LibraryDigitalResource;
use App\Models\LibraryLimitOverride;
use App\Models\LibraryMember;
use App\Models\LibraryReadingBookmark;
use App\Models\LibraryReadingChapterLog;
use App\Models\LibraryReadingProgress;
use App\Models\LibraryReadingSession;
use App\Models\LibrarySetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class LibraryDigitalService
{
    private const ADMIN_ROLES = ['super_admin', 'school_admin', 'principal', 'vice_principal', 'admin', 'librarian'];

    public const EVENT_DIGITAL_AVAILABLE = 'library.digital.available';

    public const EVENT_RESERVATION_EXPIRY = 'library.reservation.expiry';

    public function __construct(protected LibraryMemberService $members) {}

    public function settings(string $tenantId): LibrarySetting
    {
        return LibrarySetting::forTenant($tenantId);
    }

    // ── Access Control ──────────────────────────────────────────

    /**
     * Access-level + license + member status check (before borrowing).
     *
     * @return array{allowed: bool, reason: ?string}
     */
    public function canAccessResource(LibraryMember $member, LibraryDigitalResource $resource, ?User $user = null): array
    {
        if (! $member->isActive()) {
            return [
                'allowed' => false,
                'reason' => 'Member status is '.$member->status.'. Only active members can access digital resources.',
            ];
        }

        if ($member->membership_expiry_date && $member->membership_expiry_date->copy()->endOfDay()->isPast()) {
            return ['allowed' => false, 'reason' => 'Membership has expired.'];
        }

        if ($member->hasActiveBorrowingSuspension()) {
            return ['allowed' => false, 'reason' => 'Borrowing privilege is suspended'.($member->borrowing_suspend_reason ? ': '.$member->borrowing_suspend_reason : '').'.'];
        }

        if (! $resource->is_active) {
            return ['allowed' => false, 'reason' => 'This digital resource is inactive.'];
        }

        if ($this->userIsAdmin($user)) {
            return ['allowed' => true, 'reason' => null];
        }

        $classIds = array_values(array_filter((array) ($resource->class_ids ?? [])));

        switch ($resource->access_level) {
            case 'admin_only':
                return ['allowed' => false, 'reason' => 'This resource is restricted to administrators only.'];
            case 'teachers_only':
                if ($member->member_type !== LibraryMember::TYPE_TEACHER) {
                    return ['allowed' => false, 'reason' => 'This resource is restricted to teachers only.'];
                }
                break;
            case 'specific_class':
                if ($classIds === [] || ! $member->class_id || ! in_array($member->class_id, $classIds, true)) {
                    return ['allowed' => false, 'reason' => 'This resource is restricted to specific classes only.'];
                }
                break;
            case 'all_members':
            default:
                break;
        }

        if ($resource->license_type === 'restricted_class_only' && $classIds !== []) {
            if (! $member->class_id || ! in_array($member->class_id, $classIds, true)) {
                return ['allowed' => false, 'reason' => 'This licensed resource is restricted to specific classes only.'];
            }
        }

        return ['allowed' => true, 'reason' => null];
    }

    /**
     * Full reading/streaming access check: policy + active borrowing OR
     * available reservation (queue claim).
     *
     * @return array{allowed: bool, reason: ?string, code: ?string, borrowing: ?LibraryDigitalBorrowing, reservation: ?LibraryDigitalReservation}
     */
    public function checkAccess(LibraryMember $member, LibraryDigitalResource $resource, ?User $user = null): array
    {
        $policy = $this->canAccessResource($member, $resource, $user);
        if (! $policy['allowed']) {
            return [
                'allowed' => false,
                'reason' => $policy['reason'],
                'code' => 'access_denied',
                'borrowing' => null,
                'reservation' => null,
            ];
        }

        $borrowing = LibraryDigitalBorrowing::where('tenant_id', $resource->tenant_id)
            ->where('resource_id', $resource->id)
            ->where('member_id', $member->id)
            ->where('status', LibraryDigitalBorrowing::STATUS_ACTIVE)
            ->orderByDesc('borrowed_at')
            ->first();

        if ($borrowing && $borrowing->isActiveNow()) {
            return [
                'allowed' => true,
                'reason' => null,
                'code' => null,
                'borrowing' => $borrowing,
                'reservation' => null,
            ];
        }

        $expiredBorrowing = $borrowing && ! $borrowing->isActiveNow();

        $reservation = LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
            ->where('resource_id', $resource->id)
            ->where('member_id', $member->id)
            ->where('status', LibraryDigitalReservation::STATUS_AVAILABLE)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->first();

        if ($reservation) {
            return [
                'allowed' => true,
                'reason' => null,
                'code' => null,
                'borrowing' => null,
                'reservation' => $reservation,
            ];
        }

        if ($expiredBorrowing) {
            return [
                'allowed' => false,
                'reason' => 'Your digital borrowing period has expired.',
                'code' => 'borrowing_expired',
                'borrowing' => null,
                'reservation' => null,
            ];
        }

        if ($this->hasAvailableSeat($resource)) {
            return [
                'allowed' => false,
                'reason' => 'Borrow this digital resource to start reading.',
                'code' => 'borrow_required',
                'borrowing' => null,
                'reservation' => null,
            ];
        }

        return [
            'allowed' => false,
            'reason' => 'All simultaneous access seats are in use. Please reserve to join the queue.',
            'code' => 'queue_required',
            'borrowing' => null,
            'reservation' => null,
        ];
    }

    // ── Availability & Seats ────────────────────────────────────

    public function activeSeatCount(LibraryDigitalResource $resource): int
    {
        return LibraryDigitalBorrowing::where('tenant_id', $resource->tenant_id)
            ->where('resource_id', $resource->id)
            ->where('status', LibraryDigitalBorrowing::STATUS_ACTIVE)
            ->where('due_at', '>', now())
            ->count();
    }

    public function reservedSeatCount(LibraryDigitalResource $resource): int
    {
        return LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
            ->where('resource_id', $resource->id)
            ->where('status', LibraryDigitalReservation::STATUS_AVAILABLE)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->count();
    }

    public function hasAvailableSeat(LibraryDigitalResource $resource, ?LibrarySetting $settings = null): bool
    {
        $settings ??= $this->settings($resource->tenant_id);

        return ($this->activeSeatCount($resource) + $this->reservedSeatCount($resource))
            < $resource->effectiveMaxSimultaneousAccess($settings);
    }

    // ── Digital Borrowing ───────────────────────────────────────

    public function borrow(LibraryMember $member, LibraryDigitalResource $resource, ?User $user = null): LibraryDigitalBorrowing
    {
        $policyCheck = $this->canAccessResource($member, $resource, $user);
        if (! $policyCheck['allowed']) {
            throw new InvalidArgumentException($policyCheck['reason']);
        }

        $settings = $this->settings($resource->tenant_id);
        $limits = $this->members->resolvePolicy($member, $settings);

        $activeCount = LibraryDigitalBorrowing::where('tenant_id', $resource->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', LibraryDigitalBorrowing::STATUS_ACTIVE)
            ->where('due_at', '>', now())
            ->count();

        if ($activeCount >= $limits['max_digital_borrowings']) {
            throw new InvalidArgumentException('Digital borrowing limit reached ('.$limits['max_digital_borrowings'].'). Return a borrowed resource before borrowing another.');
        }

        $existing = LibraryDigitalBorrowing::where('tenant_id', $resource->tenant_id)
            ->where('member_id', $member->id)
            ->where('resource_id', $resource->id)
            ->where('status', LibraryDigitalBorrowing::STATUS_ACTIVE)
            ->where('due_at', '>', now())
            ->exists();

        if ($existing) {
            throw new InvalidArgumentException('You already have an active borrowing of this resource.');
        }

        $reservation = LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
            ->where('resource_id', $resource->id)
            ->where('member_id', $member->id)
            ->whereIn('status', [LibraryDigitalReservation::STATUS_WAITING, LibraryDigitalReservation::STATUS_AVAILABLE])
            ->orderByRaw("CASE WHEN status = 'available' THEN 0 ELSE 1 END")
            ->orderBy('requested_at')
            ->first();

        if ($reservation && $reservation->status === LibraryDigitalReservation::STATUS_AVAILABLE
            && $reservation->expires_at && $reservation->expires_at->isPast()) {
            $reservation->update(['status' => LibraryDigitalReservation::STATUS_EXPIRED]);
            $this->promoteQueue($resource, $settings);
            $reservation = null;
        }

        // A waiting reservation cannot skip the queue.
        if ($reservation && $reservation->status === LibraryDigitalReservation::STATUS_WAITING && $this->hasAvailableSeat($resource, $settings)) {
            // Should not happen because reserve/promote keeps queue promoted, but guard anyway.
            $this->promoteQueue($resource, $settings);
            $reservation->refresh();
        }

        if (! $reservation && ! $this->hasAvailableSeat($resource, $settings)) {
            throw new InvalidArgumentException('All simultaneous access seats are in use. Please reserve and join the queue.');
        }

        if ($reservation && $reservation->status === LibraryDigitalReservation::STATUS_WAITING && ! $this->hasAvailableSeat($resource, $settings)) {
            throw new InvalidArgumentException('All simultaneous access seats are in use. You are in the reservation queue.');
        }

        $periodDays = max(1, (int) $settings->digital_borrowing_period_days);

        return DB::transaction(function () use ($member, $resource, $reservation, $periodDays) {
            if ($reservation) {
                $reservation->update(['status' => LibraryDigitalReservation::STATUS_FULFILLED]);
            }

            $borrowing = LibraryDigitalBorrowing::create([
                'tenant_id' => $resource->tenant_id,
                'resource_id' => $resource->id,
                'member_id' => $member->id,
                'borrowed_at' => now(),
                'due_at' => now()->addDays($periodDays),
                'status' => LibraryDigitalBorrowing::STATUS_ACTIVE,
                'renewed_count' => 0,
            ]);

            if ($reservation && $reservation->status === LibraryDigitalReservation::STATUS_FULFILLED) {
                $this->recalcQueuePositions($resource);
            }

            return $borrowing;
        });
    }

    public function renew(LibraryDigitalBorrowing $borrowing, int $extraDays = 0): LibraryDigitalBorrowing
    {
        if ($borrowing->status !== LibraryDigitalBorrowing::STATUS_ACTIVE || ! $borrowing->isActiveNow()) {
            throw new InvalidArgumentException('Only active digital borrowings can be renewed.');
        }

        $settings = $this->settings($borrowing->tenant_id);
        $maxRenewals = (int) $settings->digital_max_renewals;

        if ($borrowing->renewed_count >= $maxRenewals) {
            throw new InvalidArgumentException('Maximum renewal limit reached ('.$maxRenewals.').');
        }

        $periodDays = max(1, $extraDays ?: (int) $settings->digital_borrowing_period_days);

        $borrowing->update([
            'due_at' => $borrowing->due_at->copy()->addDays($periodDays),
            'renewed_count' => $borrowing->renewed_count + 1,
        ]);

        return $borrowing->fresh();
    }

    public function returnBorrowing(LibraryDigitalBorrowing $borrowing): LibraryDigitalBorrowing
    {
        if ($borrowing->status !== LibraryDigitalBorrowing::STATUS_ACTIVE) {
            throw new InvalidArgumentException('This borrowing is already closed.');
        }

        DB::transaction(function () use ($borrowing) {
            $borrowing->update([
                'status' => LibraryDigitalBorrowing::STATUS_RETURNED,
                'returned_at' => now(),
            ]);

            $sessions = LibraryReadingSession::where('borrowing_id', $borrowing->id)
                ->whereNull('ended_at')
                ->get();
            foreach ($sessions as $session) {
                $this->finalizeSession($session, now());
            }

            $resource = LibraryDigitalResource::find($borrowing->resource_id);
            if ($resource) {
                $this->promoteQueue($resource);
            }
        });

        return $borrowing->fresh();
    }

    // ── Reservation / Queue ─────────────────────────────────────

    public function reserve(LibraryMember $member, LibraryDigitalResource $resource, ?User $user = null): LibraryDigitalReservation
    {
        $policyCheck = $this->canAccessResource($member, $resource, $user);
        if (! $policyCheck['allowed']) {
            throw new InvalidArgumentException($policyCheck['reason']);
        }

        $settings = $this->settings($resource->tenant_id);

        $hasActiveBorrowing = LibraryDigitalBorrowing::where('tenant_id', $resource->tenant_id)
            ->where('member_id', $member->id)
            ->where('resource_id', $resource->id)
            ->where('status', LibraryDigitalBorrowing::STATUS_ACTIVE)
            ->where('due_at', '>', now())
            ->exists();

        if ($hasActiveBorrowing) {
            throw new InvalidArgumentException('You already have access to this resource.');
        }

        $existingReservation = LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
            ->where('resource_id', $resource->id)
            ->where('member_id', $member->id)
            ->whereIn('status', [LibraryDigitalReservation::STATUS_WAITING, LibraryDigitalReservation::STATUS_AVAILABLE])
            ->exists();

        if ($existingReservation) {
            throw new InvalidArgumentException('You already have an active reservation for this resource.');
        }

        $limits = $this->members->resolvePolicy($member, $settings);
        $activeReservations = LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
            ->where('member_id', $member->id)
            ->whereIn('status', [LibraryDigitalReservation::STATUS_WAITING, LibraryDigitalReservation::STATUS_AVAILABLE])
            ->count();

        if ($activeReservations >= $limits['max_reservations']) {
            throw new InvalidArgumentException('Reservation limit reached ('.$limits['max_reservations'].').');
        }

        $reservation = DB::transaction(function () use ($member, $resource) {
            $nextPosition = (int) LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
                ->where('resource_id', $resource->id)
                ->where('status', LibraryDigitalReservation::STATUS_WAITING)
                ->max('queue_position') + 1;

            return LibraryDigitalReservation::create([
                'tenant_id' => $resource->tenant_id,
                'resource_id' => $resource->id,
                'member_id' => $member->id,
                'queue_position' => $nextPosition,
                'status' => LibraryDigitalReservation::STATUS_WAITING,
                'requested_at' => now(),
            ]);
        });

        $this->promoteQueue($resource, $settings);

        return $reservation->fresh();
    }

    public function cancelReservation(LibraryDigitalReservation $reservation): LibraryDigitalReservation
    {
        if (! in_array($reservation->status, [
            LibraryDigitalReservation::STATUS_WAITING,
            LibraryDigitalReservation::STATUS_AVAILABLE,
        ], true)) {
            throw new InvalidArgumentException('Only waiting or available reservations can be cancelled.');
        }

        $wasAvailable = $reservation->status === LibraryDigitalReservation::STATUS_AVAILABLE;
        $reservation->update(['status' => LibraryDigitalReservation::STATUS_CANCELLED]);

        $resource = LibraryDigitalResource::find($reservation->resource_id);
        if ($resource) {
            if ($wasAvailable) {
                $this->promoteQueue($resource);
            } else {
                $this->recalcQueuePositions($resource);
            }
        }

        return $reservation->fresh();
    }

    /**
     * Promote waiting queue members into available seats and notify them.
     *
     * @return array<int, LibraryDigitalReservation>
     */
    public function promoteQueue(LibraryDigitalResource $resource, ?LibrarySetting $settings = null): array
    {
        $settings ??= $this->settings($resource->tenant_id);
        $promoted = [];

        // Expire any available reservations that already timed out.
        LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
            ->where('resource_id', $resource->id)
            ->where('status', LibraryDigitalReservation::STATUS_AVAILABLE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => LibraryDigitalReservation::STATUS_EXPIRED]);

        $expiryDays = max(1, (int) $settings->digital_reservation_expiry_days);

        while ($this->hasAvailableSeat($resource, $settings)) {
            $next = LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
                ->where('resource_id', $resource->id)
                ->where('status', LibraryDigitalReservation::STATUS_WAITING)
                ->orderBy('requested_at')
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            if (! $next) {
                break;
            }

            $next->update([
                'status' => LibraryDigitalReservation::STATUS_AVAILABLE,
                'available_at' => now(),
                'expires_at' => now()->addDays($expiryDays),
                'notified_at' => now(),
                'expiry_reminded_at' => null,
            ]);

            $next->loadMissing('member');
            if ($next->member) {
                $this->members->notifyMember($next->member, self::EVENT_DIGITAL_AVAILABLE, [
                    'resource_title' => $resource->displayTitle(),
                    'expires_at' => $next->expires_at?->format('d-m-Y h:i A'),
                    'queue_position' => 0,
                ]);
            }

            $promoted[] = $next->fresh();
        }

        $this->recalcQueuePositions($resource);

        return $promoted;
    }

    public function recalcQueuePositions(LibraryDigitalResource $resource): void
    {
        $waiting = LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
            ->where('resource_id', $resource->id)
            ->where('status', LibraryDigitalReservation::STATUS_WAITING)
            ->orderBy('requested_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($waiting as $index => $reservation) {
            $position = $index + 1;
            if ((int) $reservation->queue_position !== $position) {
                $reservation->update(['queue_position' => $position]);
            }
        }
    }

    // ── Online Reading Session / Progress ───────────────────────

    /**
     * Start a time-limited reading session. If access comes from an
     * available reservation, it is claimed into an active borrowing.
     *
     * @return array{session: LibraryReadingSession, borrowing: LibraryDigitalBorrowing, progress: LibraryReadingProgress}
     */
    public function startSession(
        LibraryMember $member,
        LibraryDigitalResource $resource,
        ?User $user = null,
        ?string $ip = null,
        ?string $userAgent = null
    ): array {
        $access = $this->checkAccess($member, $resource, $user);
        if (! $access['allowed']) {
            throw new InvalidArgumentException($access['reason']);
        }

        $borrowing = $access['borrowing'];
        if (! $borrowing && $access['reservation']) {
            $borrowing = $this->borrow($member, $resource, $user);
        }
        if (! $borrowing) {
            throw new InvalidArgumentException('Active digital borrowing is required to start reading.');
        }

        $settings = $this->settings($resource->tenant_id);
        $timeLimit = $resource->effectiveTimeLimitMinutes($settings);
        $expiresAt = $timeLimit ? now()->addMinutes($timeLimit) : $borrowing->due_at->copy();
        if ($expiresAt->gt($borrowing->due_at)) {
            $expiresAt = $borrowing->due_at->copy();
        }

        $session = LibraryReadingSession::create([
            'tenant_id' => $resource->tenant_id,
            'member_id' => $member->id,
            'resource_id' => $resource->id,
            'borrowing_id' => $borrowing->id,
            'token' => Str::random(64),
            'started_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => $expiresAt,
            'duration_seconds' => 0,
            'ip_address' => $ip,
            'user_agent' => $userAgent ? Str::limit($userAgent, 500, '') : null,
        ]);

        $progress = LibraryReadingProgress::firstOrCreate(
            ['member_id' => $member->id, 'resource_id' => $resource->id],
            [
                'tenant_id' => $resource->tenant_id,
                'total_pages' => $resource->total_pages,
                'started_at' => now(),
                'last_read_at' => now(),
            ]
        );

        if (! $progress->started_at) {
            $progress->update(['started_at' => now()]);
        }

        return [
            'session' => $session,
            'borrowing' => $borrowing,
            'progress' => $progress->fresh(),
        ];
    }

    /**
     * @return array{session: LibraryReadingSession, progress: ?LibraryReadingProgress}
     */
    public function heartbeatSession(LibraryReadingSession $session, array $data = []): array
    {
        if (! $session->isActiveNow()) {
            throw new InvalidArgumentException('Reading session has expired. Start a new reading session.');
        }

        $delta = $this->sessionDelta($session, $data);

        $session->update([
            'last_activity_at' => now(),
            'duration_seconds' => $session->duration_seconds + $delta,
        ]);

        $session->loadMissing('member', 'resource');
        $progress = null;

        if ($session->member && $session->resource) {
            $progress = $this->saveProgress($session->member, $session->resource, $data + [
                'duration_seconds' => $delta,
            ]);
        }

        return [
            'session' => $session->fresh(),
            'progress' => $progress,
        ];
    }

    public function endSession(LibraryReadingSession $session, array $data = []): LibraryReadingSession
    {
        if ($session->ended_at !== null) {
            return $session;
        }

        $delta = $this->sessionDelta($session, $data);

        $session->update([
            'last_activity_at' => now(),
            'ended_at' => now(),
            'duration_seconds' => $session->duration_seconds + $delta,
        ]);

        $session->loadMissing('member', 'resource');
        if ($session->member && $session->resource) {
            $this->saveProgress($session->member, $session->resource, $data + [
                'duration_seconds' => $delta,
            ]);
        }

        return $session->fresh();
    }

    private function sessionDelta(LibraryReadingSession $session, array $data): int
    {
        if (isset($data['duration_seconds'])) {
            return max(0, min(3600, (int) $data['duration_seconds']));
        }

        $last = $session->last_activity_at ?? $session->started_at;
        if (! $last) {
            return 0;
        }

        // Cap idle gap to 5 minutes per heartbeat.
        return max(0, min(300, (int) $last->diffInSeconds(now())));
    }

    public function finalizeSession(LibraryReadingSession $session, ?Carbon $at = null): void
    {
        if ($session->ended_at !== null) {
            return;
        }

        $at = $at ?? now();
        $last = $session->last_activity_at ?? $session->started_at;
        $delta = $last ? max(0, min(300, (int) $last->diffInSeconds($at))) : 0;

        $session->update([
            'last_activity_at' => $at,
            'ended_at' => $at,
            'duration_seconds' => $session->duration_seconds + $delta,
        ]);

        if ($delta > 0 && $session->member_id && $session->resource_id) {
            $progress = LibraryReadingProgress::where('member_id', $session->member_id)
                ->where('resource_id', $session->resource_id)
                ->first();
            if ($progress) {
                $progress->increment('total_reading_seconds', $delta);
            }
        }
    }

    public function saveProgress(LibraryMember $member, LibraryDigitalResource $resource, array $data): LibraryReadingProgress
    {
        $progress = LibraryReadingProgress::firstOrNew([
            'member_id' => $member->id,
            'resource_id' => $resource->id,
        ]);

        if (! $progress->exists) {
            $progress->tenant_id = $resource->tenant_id;
            $progress->started_at = now();
        }

        $previousChapter = $progress->current_chapter;

        $fields = [
            'last_page', 'total_pages', 'last_position', 'current_chapter',
            'current_section', 'font_size', 'background_color', 'reading_mode',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $progress->{$field} = $data[$field];
            }
        }

        if (! $progress->total_pages && $resource->total_pages) {
            $progress->total_pages = $resource->total_pages;
        }
        if (! $progress->total_pages && ! empty($data['total_pages'])) {
            $progress->total_pages = (int) $data['total_pages'];
        }

        if (array_key_exists('progress_percent', $data) && $data['progress_percent'] !== null) {
            $percent = (float) $data['progress_percent'];
        } elseif ($progress->last_page && $progress->total_pages && $progress->total_pages > 0) {
            $percent = ($progress->last_page / $progress->total_pages) * 100;
        } else {
            $percent = (float) ($progress->progress_percent ?? 0);
        }
        $percent = max(0, min(100, round($percent, 2)));
        $progress->progress_percent = $percent;

        if (isset($data['duration_seconds'])) {
            $progress->total_reading_seconds = (int) ($progress->total_reading_seconds ?? 0) + max(0, (int) $data['duration_seconds']);
        }

        $progress->last_read_at = now();
        $progress->started_at = $progress->started_at ?? now();
        if ($percent >= 100 && ! $progress->completed_at) {
            $progress->completed_at = now();
        }

        $progress->save();

        if (! empty($data['current_chapter'])) {
            $this->logChapter(
                $member,
                $resource,
                (string) $data['current_chapter'],
                $data['current_section'] ?? null,
                $previousChapter !== $data['current_chapter'],
                max(0, (int) ($data['duration_seconds'] ?? 0))
            );
        }

        return $progress->fresh();
    }

    private function logChapter(
        LibraryMember $member,
        LibraryDigitalResource $resource,
        string $chapterName,
        ?string $sectionName,
        bool $chapterChanged,
        int $durationSeconds
    ): void {
        $log = LibraryReadingChapterLog::firstOrNew([
            'member_id' => $member->id,
            'resource_id' => $resource->id,
            'chapter_name' => $chapterName,
        ]);

        if (! $log->exists) {
            $log->tenant_id = $resource->tenant_id;
            $log->read_count = 1;
            $log->duration_seconds = 0;
            $log->first_read_at = now();
        } elseif ($chapterChanged) {
            $log->read_count = (int) $log->read_count + 1;
        }

        if ($sectionName !== null && $sectionName !== '') {
            $log->section_name = $sectionName;
        }
        $log->duration_seconds = (int) $log->duration_seconds + max(0, $durationSeconds);
        $log->last_read_at = now();
        $log->save();
    }

    // ── Bookmarks ───────────────────────────────────────────────

    public function addBookmark(LibraryMember $member, LibraryDigitalResource $resource, array $data): LibraryReadingBookmark
    {
        return LibraryReadingBookmark::create([
            'tenant_id' => $resource->tenant_id,
            'member_id' => $member->id,
            'resource_id' => $resource->id,
            'page_number' => $data['page_number'] ?? null,
            'position' => $data['position'] ?? null,
            'chapter' => $data['chapter'] ?? null,
            'label' => $data['label'] ?? null,
            'note' => $data['note'] ?? null,
        ]);
    }

    // ── Analytics ───────────────────────────────────────────────

    public function resourceAnalytics(LibraryDigitalResource $resource): array
    {
        $tenantId = $resource->tenant_id;

        $startedCount = LibraryReadingProgress::where('tenant_id', $tenantId)
            ->where('resource_id', $resource->id)
            ->count();

        $completedCount = LibraryReadingProgress::where('tenant_id', $tenantId)
            ->where('resource_id', $resource->id)
            ->where(function ($q) {
                $q->whereNotNull('completed_at')->orWhere('progress_percent', '>=', 100);
            })
            ->count();

        $uniqueReaders = LibraryReadingProgress::where('tenant_id', $tenantId)
            ->where('resource_id', $resource->id)
            ->distinct('member_id')
            ->count('member_id');

        $sessionSeconds = (int) LibraryReadingSession::where('tenant_id', $tenantId)
            ->where('resource_id', $resource->id)
            ->sum('duration_seconds');

        $sessionsCount = LibraryReadingSession::where('tenant_id', $tenantId)
            ->where('resource_id', $resource->id)
            ->count();

        $mostActiveReaders = LibraryReadingProgress::where('tenant_id', $tenantId)
            ->where('resource_id', $resource->id)
            ->with('member:id,member_id,name_bn,name_en,member_type')
            ->orderByDesc('total_reading_seconds')
            ->limit(5)
            ->get()
            ->map(fn ($p) => [
                'member_id' => $p->member?->member_id,
                'name' => $p->member?->displayName(),
                'member_type' => $p->member?->member_type,
                'reading_seconds' => (int) $p->total_reading_seconds,
                'progress_percent' => (float) $p->progress_percent,
                'last_read_at' => $p->last_read_at?->toIso8601String(),
            ])
            ->values();

        $popularChapters = LibraryReadingChapterLog::where('tenant_id', $tenantId)
            ->where('resource_id', $resource->id)
            ->selectRaw('chapter_name, section_name, SUM(read_count) as reads, SUM(duration_seconds) as reading_seconds')
            ->groupBy('chapter_name', 'section_name')
            ->orderByDesc('reads')
            ->orderByDesc('reading_seconds')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'chapter_name' => $row->chapter_name,
                'section_name' => $row->section_name,
                'reads' => (int) $row->reads,
                'reading_seconds' => (int) $row->reading_seconds,
            ])
            ->values();

        $totalBorrowings = LibraryDigitalBorrowing::where('tenant_id', $tenantId)
            ->where('resource_id', $resource->id)
            ->count();

        $activeBorrowings = $this->activeSeatCount($resource);
        $settings = $this->settings($tenantId);

        return [
            'resource' => [
                'id' => $resource->id,
                'title' => $resource->title,
                'title_bn' => $resource->title_bn,
                'file_type' => $resource->file_type,
            ],
            'readers' => [
                'unique_readers' => $uniqueReaders,
                'started_count' => $startedCount,
                'completed_count' => $completedCount,
                'completion_rate' => $startedCount > 0 ? round(($completedCount / $startedCount) * 100, 2) : 0.0,
                'total_reading_seconds' => $sessionSeconds,
                'average_reading_seconds_per_reader' => $uniqueReaders > 0 ? (int) round($sessionSeconds / $uniqueReaders) : 0,
                'sessions_count' => $sessionsCount,
            ],
            'borrowings' => [
                'total' => $totalBorrowings,
                'active' => $activeBorrowings,
                'waiting_reservations' => LibraryDigitalReservation::where('tenant_id', $tenantId)
                    ->where('resource_id', $resource->id)
                    ->where('status', LibraryDigitalReservation::STATUS_WAITING)
                    ->count(),
                'available_reservations' => $this->reservedSeatCount($resource),
                'max_simultaneous_access' => $resource->effectiveMaxSimultaneousAccess($settings),
                'available_seats' => max(0, $resource->effectiveMaxSimultaneousAccess($settings) - $activeBorrowings - $this->reservedSeatCount($resource)),
            ],
            'popular_chapters' => $popularChapters,
            'most_active_readers' => $mostActiveReaders,
        ];
    }

    public function overviewAnalytics(string $tenantId): array
    {
        $resourcesTotal = LibraryDigitalResource::where('tenant_id', $tenantId)->count();
        $resourcesActive = LibraryDigitalResource::where('tenant_id', $tenantId)->where('is_active', true)->count();

        $totalSeconds = (int) LibraryReadingSession::where('tenant_id', $tenantId)->sum('duration_seconds');
        $uniqueReaders = LibraryReadingSession::where('tenant_id', $tenantId)
            ->distinct('member_id')
            ->count('member_id');
        $sessionsCount = LibraryReadingSession::where('tenant_id', $tenantId)->count();

        $startedCount = LibraryReadingProgress::where('tenant_id', $tenantId)->count();
        $completedCount = LibraryReadingProgress::where('tenant_id', $tenantId)
            ->where(function ($q) {
                $q->whereNotNull('completed_at')->orWhere('progress_percent', '>=', 100);
            })
            ->count();

        $mostRead = LibraryReadingProgress::where('tenant_id', $tenantId)
            ->selectRaw('resource_id, SUM(total_reading_seconds) as reading_seconds, COUNT(DISTINCT member_id) as readers, COUNT(*) as started_count')
            ->groupBy('resource_id')
            ->orderByDesc('reading_seconds')
            ->limit(10)
            ->get();

        $resourceMap = LibraryDigitalResource::where('tenant_id', $tenantId)
            ->whereIn('id', $mostRead->pluck('resource_id'))
            ->get()
            ->keyBy('id');

        $mostReadResources = $mostRead->map(function ($row) use ($resourceMap, $tenantId) {
            $resource = $resourceMap->get($row->resource_id);
            $completed = LibraryReadingProgress::where('tenant_id', $tenantId)
                ->where('resource_id', $row->resource_id)
                ->where(function ($q) {
                    $q->whereNotNull('completed_at')->orWhere('progress_percent', '>=', 100);
                })
                ->count();

            return [
                'resource_id' => $row->resource_id,
                'title' => $resource?->title,
                'title_bn' => $resource?->title_bn,
                'file_type' => $resource?->file_type,
                'reading_seconds' => (int) $row->reading_seconds,
                'readers' => (int) $row->readers,
                'started_count' => (int) $row->started_count,
                'completion_rate' => $row->started_count > 0 ? round(($completed / $row->started_count) * 100, 2) : 0.0,
            ];
        })->values();

        $popularChapters = LibraryReadingChapterLog::where('tenant_id', $tenantId)
            ->selectRaw('resource_id, chapter_name, section_name, SUM(read_count) as reads, SUM(duration_seconds) as reading_seconds')
            ->groupBy('resource_id', 'chapter_name', 'section_name')
            ->orderByDesc('reads')
            ->orderByDesc('reading_seconds')
            ->limit(10)
            ->get()
            ->map(function ($row) use ($resourceMap) {
                $resource = $resourceMap->get($row->resource_id) ?? LibraryDigitalResource::find($row->resource_id);

                return [
                    'resource_id' => $row->resource_id,
                    'resource_title' => $resource?->title,
                    'chapter_name' => $row->chapter_name,
                    'section_name' => $row->section_name,
                    'reads' => (int) $row->reads,
                    'reading_seconds' => (int) $row->reading_seconds,
                ];
            })->values();

        return [
            'resources' => [
                'total' => $resourcesTotal,
                'active' => $resourcesActive,
            ],
            'reading' => [
                'total_reading_seconds' => $totalSeconds,
                'unique_readers' => $uniqueReaders,
                'sessions_count' => $sessionsCount,
                'average_reading_seconds_per_reader' => $uniqueReaders > 0 ? (int) round($totalSeconds / $uniqueReaders) : 0,
                'started_count' => $startedCount,
                'completed_count' => $completedCount,
                'completion_rate' => $startedCount > 0 ? round(($completedCount / $startedCount) * 100, 2) : 0.0,
            ],
            'borrowings' => [
                'total' => LibraryDigitalBorrowing::where('tenant_id', $tenantId)->count(),
                'active' => LibraryDigitalBorrowing::where('tenant_id', $tenantId)
                    ->where('status', LibraryDigitalBorrowing::STATUS_ACTIVE)
                    ->where('due_at', '>', now())
                    ->count(),
                'waiting_reservations' => LibraryDigitalReservation::where('tenant_id', $tenantId)
                    ->where('status', LibraryDigitalReservation::STATUS_WAITING)
                    ->count(),
                'available_reservations' => LibraryDigitalReservation::where('tenant_id', $tenantId)
                    ->where('status', LibraryDigitalReservation::STATUS_AVAILABLE)
                    ->where(function ($q) {
                        $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                    })
                    ->count(),
            ],
            'most_read_resources' => $mostReadResources,
            'popular_chapters' => $popularChapters,
        ];
    }

    public function memberReadingStats(LibraryMember $member): array
    {
        $progressQuery = LibraryReadingProgress::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id);

        $totalSeconds = (int) (clone $progressQuery)->sum('total_reading_seconds');
        $resourcesStarted = (clone $progressQuery)->count();
        $completed = (clone $progressQuery)
            ->where(function ($q) {
                $q->whereNotNull('completed_at')->orWhere('progress_percent', '>=', 100);
            })
            ->count();
        $lastReadAt = (clone $progressQuery)->max('last_read_at');

        $recent = LibraryReadingProgress::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->with('resource:id,title,title_bn,file_type,author')
            ->orderByDesc('last_read_at')
            ->limit(5)
            ->get()
            ->map(fn ($p) => [
                'resource_id' => $p->resource_id,
                'title' => $p->resource?->title,
                'title_bn' => $p->resource?->title_bn,
                'file_type' => $p->resource?->file_type,
                'progress_percent' => (float) $p->progress_percent,
                'last_page' => $p->last_page,
                'total_reading_seconds' => (int) $p->total_reading_seconds,
                'last_read_at' => $p->last_read_at?->toIso8601String(),
                'completed' => $p->completed_at !== null || (float) $p->progress_percent >= 100,
            ])
            ->values();

        return [
            'total_reading_seconds' => $totalSeconds,
            'resources_started' => $resourcesStarted,
            'resources_completed' => $completed,
            'completion_rate' => $resourcesStarted > 0 ? round(($completed / $resourcesStarted) * 100, 2) : 0.0,
            'sessions_count' => LibraryReadingSession::where('tenant_id', $member->tenant_id)
                ->where('member_id', $member->id)
                ->count(),
            'last_read_at' => $lastReadAt,
            'recent_reading' => $recent,
        ];
    }

    // ── Scheduled Processing ────────────────────────────────────

    /**
     * Expire overdue digital borrowings, expire timed-out reservations,
     * promote queues, send reservation expiry reminders, close expired
     * reading sessions and expire outdated limit overrides.
     */
    public function processTenant(string $tenantId): array
    {
        $summary = [
            'expired_borrowings' => 0,
            'expired_reservations' => 0,
            'expiry_reminders' => 0,
            'promoted_reservations' => 0,
            'ended_sessions' => 0,
            'expired_overrides' => 0,
        ];

        // 1) Overdue digital borrowings
        $overdue = LibraryDigitalBorrowing::where('tenant_id', $tenantId)
            ->where('status', LibraryDigitalBorrowing::STATUS_ACTIVE)
            ->where('due_at', '<=', now())
            ->get();

        $affectedResourceIds = [];
        foreach ($overdue as $borrowing) {
            $borrowing->update(['status' => LibraryDigitalBorrowing::STATUS_EXPIRED]);
            $summary['expired_borrowings']++;
            $affectedResourceIds[$borrowing->resource_id] = true;

            $sessions = LibraryReadingSession::where('tenant_id', $tenantId)
                ->where('borrowing_id', $borrowing->id)
                ->whereNull('ended_at')
                ->get();
            foreach ($sessions as $session) {
                $this->finalizeSession($session, now());
                $summary['ended_sessions']++;
            }
        }

        // 2) Expire available reservations whose claim window passed
        $expiredAvailable = LibraryDigitalReservation::where('tenant_id', $tenantId)
            ->where('status', LibraryDigitalReservation::STATUS_AVAILABLE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($expiredAvailable as $reservation) {
            $reservation->update(['status' => LibraryDigitalReservation::STATUS_EXPIRED]);
            $summary['expired_reservations']++;
            $affectedResourceIds[$reservation->resource_id] = true;
        }

        // 3) Promote queues for all affected resources
        foreach (array_keys($affectedResourceIds) as $resourceId) {
            $resource = LibraryDigitalResource::find($resourceId);
            if ($resource) {
                $promoted = $this->promoteQueue($resource);
                $summary['promoted_reservations'] += count($promoted);
            }
        }

        // 4) Reservation expiry imminent (within 24 hours) reminder
        $imminent = LibraryDigitalReservation::where('tenant_id', $tenantId)
            ->where('status', LibraryDigitalReservation::STATUS_AVAILABLE)
            ->whereNull('expiry_reminded_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addDay())
            ->with('resource:id,title,title_bn', 'member')
            ->get();

        foreach ($imminent as $reservation) {
            if ($reservation->member && $reservation->resource) {
                $this->members->notifyMember($reservation->member, self::EVENT_RESERVATION_EXPIRY, [
                    'resource_title' => $reservation->resource->displayTitle(),
                    'expires_at' => $reservation->expires_at?->format('d-m-Y h:i A'),
                ]);
            }
            $reservation->update(['expiry_reminded_at' => now()]);
            $summary['expiry_reminders']++;
        }

        // 5) Close any remaining expired reading sessions
        $expiredSessions = LibraryReadingSession::where('tenant_id', $tenantId)
            ->whereNull('ended_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($expiredSessions as $session) {
            $this->finalizeSession($session, now());
            $summary['ended_sessions']++;
        }

        // 6) Expire limit overrides
        $summary['expired_overrides'] = LibraryLimitOverride::where('tenant_id', $tenantId)
            ->where('status', LibraryLimitOverride::STATUS_ACTIVE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => LibraryLimitOverride::STATUS_EXPIRED]);

        return $summary;
    }

    private function userIsAdmin(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        try {
            return $user->roles()->whereIn('slug', self::ADMIN_ROLES)->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
