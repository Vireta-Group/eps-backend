<?php

namespace App\Services\Security;

use App\Models\SecurityGate;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorBadgeLog;
use App\Models\VisitorBlacklist;
use App\Models\VisitorIncident;
use App\Models\VisitorMeetingRoom;
use App\Models\VisitorOverstayLog;
use App\Models\VisitorSetting;
use App\Models\VisitorVerification;
use App\Models\VisitorVisit;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\VisitorHelpers;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class VisitorVisitService
{
    use VisitorHelpers;

    public function __construct(
        protected NotificationDispatchService $dispatcher,
        protected NotificationEngine $engine,
        protected VisitorService $visitors,
        protected VisitorBlacklistService $blacklists
    ) {
    }

    // ===== Meeting Rooms =====

    public function listMeetingRooms(string $tenantId, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $query = VisitorMeetingRoom::where('tenant_id', $tenantId);
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('name', 'ilike', $like)
                    ->orWhere('location', 'ilike', $like)
                    ->orWhere('notes', 'ilike', $like);
            });
        }
        if (array_key_exists('is_available', $filters) && $filters['is_available'] !== null && $filters['is_available'] !== '') {
            $query->where('is_available', filter_var($filters['is_available'], FILTER_VALIDATE_BOOLEAN));
        }

        return $query->orderBy('name')->paginate($perPage);
    }

    public function createMeetingRoom(string $tenantId, array $data, User $actor): array
    {
        $room = VisitorMeetingRoom::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'location' => $data['location'] ?? null,
            'capacity' => $data['capacity'] ?? null,
            'is_available' => (bool) ($data['is_available'] ?? true),
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        return $room->fresh()->toArray();
    }

    public function updateMeetingRoom(string $tenantId, string $id, array $data): array
    {
        $room = $this->findMeetingRoom($tenantId, $id);
        $allowed = ['name', 'location', 'capacity', 'is_available', 'notes'];
        $payload = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        $room->update($payload);

        return $room->fresh()->toArray();
    }

    public function deleteMeetingRoom(string $tenantId, string $id): void
    {
        $room = $this->findMeetingRoom($tenantId, $id);
        $activeBookings = VisitorVisit::where('tenant_id', $tenantId)
            ->where('meeting_room_id', $room->id)
            ->whereIn('status', ['pre_registered', 'awaiting_host', 'waiting', 'approved', 'active', 'overstay'])
            ->exists();
        if ($activeBookings) {
            $this->fail('meeting_room', 'Cannot delete a meeting room with active or upcoming bookings.');
        }
        $room->delete();
    }

    public function findMeetingRoom(string $tenantId, string $id): VisitorMeetingRoom
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $room = VisitorMeetingRoom::where('tenant_id', $tenantId)->find($id);
        if (! $room) {
            abort(404);
        }

        return $room;
    }

    public function roomAvailability(string $tenantId, string $from, string $to, ?string $excludeVisitId = null): array
    {
        $fromAt = Carbon::parse($from);
        $toAt = Carbon::parse($to);
        if ($toAt->lessThanOrEqualTo($fromAt)) {
            $this->fail('to', 'End time must be after start time.');
        }
        $rooms = VisitorMeetingRoom::where('tenant_id', $tenantId)->orderBy('name')->get();
        $busyQuery = VisitorVisit::where('tenant_id', $tenantId)
            ->whereNotNull('meeting_room_id')
            ->whereNotNull('meeting_room_from')
            ->whereNotNull('meeting_room_to')
            ->whereNotIn('status', ['completed', 'denied', 'cancelled'])
            ->where('meeting_room_from', '<', $toAt)
            ->where('meeting_room_to', '>', $fromAt);
        if ($excludeVisitId) {
            $busyQuery->where('id', '!=', $excludeVisitId);
        }
        $busy = $busyQuery->get()->groupBy('meeting_room_id');
        $available = [];
        $unavailable = [];
        foreach ($rooms as $room) {
            $bookings = $busy->get($room->id) ?? collect();
            $conflicts = $bookings->map(fn (VisitorVisit $v) => [
                'visit_id' => $v->id,
                'token_number' => $v->token_number,
                'visitor_name' => $v->visitor_name,
                'from' => $v->meeting_room_from?->toIso8601String(),
                'to' => $v->meeting_room_to?->toIso8601String(),
            ])->values()->all();
            $row = $room->toArray();
            $row['is_free'] = $room->is_available && count($conflicts) === 0;
            $row['conflicts'] = $conflicts;
            if ($row['is_free']) {
                $available[] = $row;
            } else {
                $unavailable[] = $row;
            }
        }

        return [
            'from' => $fromAt->toIso8601String(),
            'to' => $toAt->toIso8601String(),
            'available' => $available,
            'unavailable' => $unavailable,
        ];
    }

    public function bookRoom(string $tenantId, string $visitId, array $data): array
    {
        $visit = $this->findVisit($tenantId, $visitId);
        if (in_array($visit->status, ['completed', 'denied', 'cancelled'], true)) {
            $this->fail('status', 'Cannot book a meeting room for a closed visit.');
        }
        $setting = $this->visitorSettingsRow($tenantId);
        if (empty($data['meeting_room_id'])) {
            $visit->update(['meeting_room_id' => null, 'meeting_room_from' => null, 'meeting_room_to' => null]);
            return $this->visitPayload($visit->fresh());
        }
        if (! Str::isUuid($data['meeting_room_id'])) {
            $this->fail('meeting_room_id', 'Meeting room not found.');
        }
        $room = VisitorMeetingRoom::where('tenant_id', $tenantId)->find($data['meeting_room_id']);
        if (! $room) {
            $this->fail('meeting_room_id', 'Meeting room not found.');
        }
        if (! $room->is_available) {
            $this->fail('meeting_room_id', 'Meeting room is currently not available.');
        }
        $base = $data['meeting_room_from'] ?? $visit->expected_visit_at ?? now();
        $from = Carbon::parse($base);
        $to = ! empty($data['meeting_room_to'])
            ? Carbon::parse($data['meeting_room_to'])
            : $from->copy()->addMinutes((int) $setting->visit_duration_limit_minutes);
        if ($to->lessThanOrEqualTo($from)) {
            $this->fail('meeting_room_to', 'Booking end time must be after start time.');
        }
        $this->assertRoomFree($tenantId, $room->id, $from, $to, $visit->id);
        $visit->update([
            'meeting_room_id' => $room->id,
            'meeting_room_from' => $from,
            'meeting_room_to' => $to,
        ]);

        return $this->visitPayload($visit->fresh());
    }

    protected function assertRoomFree(string $tenantId, string $roomId, Carbon $from, Carbon $to, ?string $excludeVisitId = null): void
    {
        $conflict = VisitorVisit::where('tenant_id', $tenantId)
            ->where('meeting_room_id', $roomId)
            ->whereNotIn('status', ['completed', 'denied', 'cancelled'])
            ->whereNotNull('meeting_room_from')
            ->whereNotNull('meeting_room_to')
            ->where('meeting_room_from', '<', $to)
            ->where('meeting_room_to', '>', $from)
            ->when($excludeVisitId, fn ($q) => $q->where('id', '!=', $excludeVisitId))
            ->exists();
        if ($conflict) {
            $this->fail('meeting_room_id', 'Meeting room is already booked for the selected time.');
        }
    }

    protected function resolveBooking(string $tenantId, array $data, VisitorSetting $setting, ?Carbon $defaultFrom = null): array
    {
        if (empty($data['meeting_room_id'])) {
            return [null, null, null];
        }
        if (! Str::isUuid($data['meeting_room_id'])) {
            $this->fail('meeting_room_id', 'Meeting room not found.');
        }
        $room = VisitorMeetingRoom::where('tenant_id', $tenantId)->find($data['meeting_room_id']);
        if (! $room) {
            $this->fail('meeting_room_id', 'Meeting room not found.');
        }
        if (! $room->is_available) {
            $this->fail('meeting_room_id', 'Meeting room is currently not available.');
        }
        $base = $data['meeting_room_from'] ?? $defaultFrom ?? now();
        $from = Carbon::parse($base);
        $to = ! empty($data['meeting_room_to'])
            ? Carbon::parse($data['meeting_room_to'])
            : $from->copy()->addMinutes((int) $setting->visit_duration_limit_minutes);
        if ($to->lessThanOrEqualTo($from)) {
            $this->fail('meeting_room_to', 'Booking end time must be after start time.');
        }

        return [$room->id, $from, $to];
    }

    // ===== Visits =====

    public function listPreRegistrations(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = VisitorVisit::with(['meetingRoom', 'gate'])->where('tenant_id', $tenantId)->where('is_preregistered', true);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        foreach (['host_user_id', 'host_type', 'visitor_id', 'purpose'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date'])) {
            $query->whereDate('expected_visit_at', $filters['date']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('expected_visit_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('expected_visit_at', '<=', $filters['to']);
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('visitor_name', 'ilike', $like)
                    ->orWhere('visitor_name_bn', 'ilike', $like)
                    ->orWhere('visitor_mobile', 'ilike', $like)
                    ->orWhere('host_name', 'ilike', $like)
                    ->orWhere('token_number', 'ilike', $like);
            });
        }

        return $query->orderBy('expected_visit_at')->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (VisitorVisit $visit) => $this->visitPayload($visit));
    }

    public function createPreRegistration(string $tenantId, array $data, User $actor): array
    {
        $visitor = $this->resolveVisitorForVisit($tenantId, $data, $actor);
        $host = $this->resolveHost($tenantId, $data);
        $setting = $this->visitorSettingsRow($tenantId);
        $expectedAt = Carbon::parse($data['expected_visit_at']);
        $gate = $this->resolveEntryGate($tenantId, $data['entry_gate_id'] ?? null);
        $alternate = $this->resolveAlternateHost($tenantId, $data, $setting);
        [$roomId, $roomFrom, $roomTo] = $this->resolveBooking($tenantId, $data, $setting, $expectedAt);
        if ($roomId) {
            $this->assertRoomFree($tenantId, $roomId, $roomFrom, $roomTo);
        }

        $blacklist = $this->blacklists->findActiveMatch(
            $tenantId,
            $data['id_number'] ?? $visitor->id_number,
            $data['mobile'] ?? $visitor->mobile,
            $data['name_en'] ?? $visitor->name_en
        );
        $payload = [
            'tenant_id' => $tenantId,
            'token_number' => $this->nextNumber(VisitorVisit::class, $tenantId, 'token_number', 'VST-'),
            'visitor_id' => $visitor->id,
            'visitor_name' => $visitor->name_en,
            'visitor_name_bn' => $visitor->name_bn,
            'visitor_mobile' => $visitor->mobile,
            'visitor_photo_url' => $visitor->photo_url,
            'visitor_id_type' => $visitor->id_type,
            'visitor_id_number' => $visitor->id_number,
            'organization' => $visitor->organization,
            'is_preregistered' => true,
            'expected_visit_at' => $expectedAt,
            'host_type' => $host['host_type'],
            'host_id' => $host['host_id'],
            'host_user_id' => $host['host_user_id'],
            'host_name' => $host['host_name'],
            'host_details' => $host['host_details'],
            'alternate_host_user_id' => $alternate,
            'relation' => $data['relation'],
            'purpose' => $data['purpose'],
            'custom_purpose' => $data['custom_purpose'] ?? null,
            'vehicle_number' => $data['vehicle_number'] ?? null,
            'items_brought' => $data['items_brought'] ?? null,
            'entry_gate_id' => $gate?->id,
            'meeting_room_id' => $roomId,
            'meeting_room_from' => $roomFrom,
            'meeting_room_to' => $roomTo,
            'waiting_area' => $data['waiting_area'] ?? $setting->waiting_area,
            'badge_color' => $this->badgeColorFor($data['purpose'], $data['relation']),
            'security_notes' => $data['security_notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ];
        $visit = VisitorVisit::create($payload + ['status' => 'pre_registered']);

        if ($blacklist) {
            $handled = $this->blacklists->handleBlacklistArrival(
                $tenantId,
                $blacklist,
                $visitor,
                $visit,
                $visit->entry_gate_id,
                $actor,
                'pre_registration'
            );

            return [
                'visit' => $this->visitPayload($visit->fresh()),
                'blacklisted' => true,
                'entry_denied' => true,
                'blacklist' => $handled['blacklist'],
                'incident' => $handled['incident'],
                'alerted' => $handled['alerted'],
                'message' => 'Visitor is blacklisted. Pre-registration saved and entry denied; security alerted.',
            ];
        }

        return [
            'visit' => $this->visitPayload($visit->fresh()),
            'blacklisted' => false,
            'entry_denied' => false,
            'message' => 'Visitor pre-registered.',
        ];
    }

    public function quickFind(string $tenantId, array $filters): array
    {
        $search = trim((string) ($filters['query'] ?? $filters['search'] ?? ''));
        if ($search === '' && ! empty($filters['mobile'])) {
            $search = trim((string) $filters['mobile']);
        }
        $date = $filters['date'] ?? now()->toDateString();
        $includeAllDates = ! empty($filters['all_dates']);

        $preQuery = VisitorVisit::with(['meetingRoom', 'gate'])
            ->where('tenant_id', $tenantId)
            ->where('is_preregistered', true)
            ->whereIn('status', ['pre_registered', 'awaiting_host', 'waiting', 'approved']);
        if (! $includeAllDates) {
            $preQuery->whereDate('expected_visit_at', $date);
        }
        if ($search !== '') {
            $like = '%'.$search.'%';
            $preQuery->where(function ($where) use ($like) {
                $where->where('visitor_name', 'ilike', $like)
                    ->orWhere('visitor_name_bn', 'ilike', $like)
                    ->orWhere('visitor_mobile', 'ilike', $like)
                    ->orWhere('token_number', 'ilike', $like)
                    ->orWhere('host_name', 'ilike', $like);
            });
        }
        $preRegistrations = $preQuery->orderBy('expected_visit_at')
            ->limit(25)
            ->get()
            ->map(fn (VisitorVisit $visit) => array_merge($this->visitPayload($visit), [
                'blacklist_check' => $this->blacklists->findActiveMatch(
                    $tenantId,
                    $visit->visitor_id_number,
                    $visit->visitor_mobile,
                    $visit->visitor_name
                ) !== null,
            ]))->all();

        $visitors = [];
        if ($search !== '' || ! empty($filters['mobile'])) {
            $lookup = $this->visitors->lookup($tenantId, array_filter([
                'query' => $search,
                'mobile' => $filters['mobile'] ?? null,
                'id_number' => $filters['id_number'] ?? null,
            ]));
            $visitors = $lookup['visitors'];
        }

        return [
            'query' => $search,
            'date' => $includeAllDates ? null : $date,
            'pre_registrations' => $preRegistrations,
            'pre_registrations_count' => count($preRegistrations),
            'visitors' => $visitors,
            'visitors_count' => count($visitors),
        ];
    }

    public function confirmPreRegistration(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findVisit($tenantId, $visitId);
        if (! $visit->is_preregistered) {
            $this->fail('visit', 'This visit is not a pre-registration.');
        }
        if (! in_array($visit->status, ['pre_registered'], true)) {
            $this->fail('status', 'Only a pre-registered visit can be confirmed at the gate.');
        }
        $visitor = $visit->visitor_id ? Visitor::where('tenant_id', $tenantId)->find($visit->visitor_id) : null;
        $setting = $this->visitorSettingsRow($tenantId);
        $gate = $this->resolveEntryGate($tenantId, $data['entry_gate_id'] ?? $visit->entry_gate_id);

        $blacklist = $this->blacklists->findActiveMatch(
            $tenantId,
            $data['id_number'] ?? $visit->visitor_id_number ?? $visitor?->id_number,
            $data['mobile'] ?? $visit->visitor_mobile ?? $visitor?->mobile,
            $data['name_en'] ?? $visit->visitor_name
        );
        if ($blacklist) {
            $visit->update(['entry_gate_id' => $gate?->id]);
            $handled = $this->blacklists->handleBlacklistArrival(
                $tenantId,
                $blacklist,
                $visitor,
                $visit,
                $gate?->id,
                $actor,
                'pre_registration_confirm'
            );

            return [
                'visit' => $this->visitPayload($visit->fresh()),
                'blacklisted' => true,
                'entry_denied' => true,
                'blacklist' => $handled['blacklist'],
                'incident' => $handled['incident'],
                'alerted' => $handled['alerted'],
            ];
        }

        $allowed = (bool) ($data['allowed_list_match'] ?? false) || (bool) ($visitor?->is_allowed ?? false);
        $verificationResult = $data['verification_result']
            ?? ($allowed ? 'allowed' : 'unknown');
        if (! in_array($verificationResult, VisitorVerification::RESULTS, true)) {
            $verificationResult = 'unknown';
        }
        if ($verificationResult === 'blacklisted') {
            $verificationResult = 'unknown';
        }

        $timeoutAt = now()->addMinutes((int) $setting->host_response_timeout_minutes);
        $visit->update([
            'entry_gate_id' => $gate?->id,
            'verification_result' => $verificationResult,
            'items_brought' => $data['items_brought'] ?? $visit->items_brought,
            'vehicle_number' => $data['vehicle_number'] ?? $visit->vehicle_number,
            'waiting_area' => $data['waiting_area'] ?? $visit->waiting_area ?? $setting->waiting_area,
            'badge_number' => $visit->badge_number ?: $visit->token_number,
            'badge_color' => $visit->badge_color ?: $this->badgeColorFor($visit->purpose, $visit->relation),
            'status' => 'awaiting_host',
            'timeout_at' => $timeoutAt,
            'updated_by' => $actor->id,
        ]);
        if (! empty($data['security_notes'])) {
            $visit->update(['security_notes' => $data['security_notes']]);
        }

        $queued = $this->notifyHostArrival($visit->fresh(), $actor);

        return [
            'visit' => $this->visitPayload($visit->fresh()),
            'blacklisted' => false,
            'entry_denied' => false,
            'host_notification_queued' => $queued,
            'badge_issued' => true,
            'badge_number' => $visit->fresh()->badge_number,
            'message' => 'Pre-registration confirmed. Host notified and badge issued.',
        ];
    }

    public function registerWalkIn(string $tenantId, array $data, User $actor): array
    {
        $visitor = $this->resolveVisitorForVisit($tenantId, $data, $actor);
        $host = $this->resolveHost($tenantId, $data);
        $setting = $this->visitorSettingsRow($tenantId);
        $gate = $this->resolveEntryGate($tenantId, $data['entry_gate_id'] ?? null);
        $alternate = $this->resolveAlternateHost($tenantId, $data, $setting);
        [$roomId, $roomFrom, $roomTo] = $this->resolveBooking($tenantId, $data, $setting, now());
        if ($roomId) {
            $this->assertRoomFree($tenantId, $roomId, $roomFrom, $roomTo);
        }

        $blacklist = $this->blacklists->findActiveMatch(
            $tenantId,
            $data['id_number'] ?? $visitor->id_number,
            $data['mobile'] ?? $visitor->mobile,
            $data['name_en'] ?? $visitor->name_en
        );
        $token = $this->nextNumber(VisitorVisit::class, $tenantId, 'token_number', 'VST-');
        $payload = [
            'tenant_id' => $tenantId,
            'token_number' => $token,
            'visitor_id' => $visitor->id,
            'visitor_name' => $visitor->name_en,
            'visitor_name_bn' => $visitor->name_bn,
            'visitor_mobile' => $visitor->mobile,
            'visitor_photo_url' => $visitor->photo_url,
            'visitor_id_type' => $visitor->id_type,
            'visitor_id_number' => $visitor->id_number,
            'organization' => $visitor->organization,
            'is_preregistered' => false,
            'host_type' => $host['host_type'],
            'host_id' => $host['host_id'],
            'host_user_id' => $host['host_user_id'],
            'host_name' => $host['host_name'],
            'host_details' => $host['host_details'],
            'alternate_host_user_id' => $alternate,
            'relation' => $data['relation'],
            'purpose' => $data['purpose'],
            'custom_purpose' => $data['custom_purpose'] ?? null,
            'vehicle_number' => $data['vehicle_number'] ?? null,
            'items_brought' => $data['items_brought'] ?? null,
            'entry_gate_id' => $gate?->id,
            'meeting_room_id' => $roomId,
            'meeting_room_from' => $roomFrom,
            'meeting_room_to' => $roomTo,
            'waiting_area' => $data['waiting_area'] ?? $setting->waiting_area,
            'badge_number' => $token,
            'badge_color' => $this->badgeColorFor($data['purpose'], $data['relation']),
            'security_notes' => $data['security_notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ];

        if ($blacklist) {
            $visit = VisitorVisit::create($payload + [
                'status' => 'denied',
                'verification_result' => 'blacklisted',
                'security_decision' => 'denied',
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_notes' => 'Entry automatically denied: blacklisted visitor.',
            ]);
            $handled = $this->blacklists->handleBlacklistArrival(
                $tenantId,
                $blacklist,
                $visitor,
                $visit,
                $gate?->id,
                $actor,
                'walk_in_registration'
            );

            return [
                'visit' => $this->visitPayload($visit->fresh()),
                'visitor' => $this->visitorPayloadSimple($visitor),
                'blacklisted' => true,
                'entry_denied' => true,
                'blacklist' => $handled['blacklist'],
                'incident' => $handled['incident'],
                'alerted' => $handled['alerted'],
                'host_notification_queued' => 0,
                'message' => 'Blacklisted visitor detected. Entry denied, security alerted and incident logged.',
            ];
        }

        $verificationResult = $data['verification_result'] ?? null;
        if (! $verificationResult || ! in_array($verificationResult, VisitorVerification::RESULTS, true) || $verificationResult === 'blacklisted') {
            if (! empty($data['is_suspicious'])) {
                $verificationResult = 'suspicious';
            } elseif ((bool) $visitor->is_allowed || ! empty($data['id_valid']) || ! empty($data['allowed_list_match'])) {
                $verificationResult = 'allowed';
            } else {
                $verificationResult = 'unknown';
            }
        }
        $timeoutAt = now()->addMinutes((int) $setting->host_response_timeout_minutes);
        $visit = VisitorVisit::create($payload + [
            'status' => 'awaiting_host',
            'verification_result' => $verificationResult,
            'timeout_at' => $timeoutAt,
        ]);

        $queued = $this->notifyHostArrival($visit->fresh(), $actor);
        $extra = [];
        if ($verificationResult === 'suspicious') {
            $incident = VisitorIncident::create([
                'tenant_id' => $tenantId,
                'visitor_id' => $visitor->id,
                'visit_id' => $visit->id,
                'incident_type' => 'suspicious_id',
                'title' => 'Suspicious visitor verification: '.$visitor->name_en,
                'description' => 'Walk-in visitor ID flagged as suspicious; security staff review required.',
                'occurred_at' => now(),
                'gate_id' => $gate?->id,
                'status' => 'open',
                'created_by' => $actor->id,
            ]);
            $extra['incident'] = $this->blacklists->incidentPayload($incident->fresh(['visitor', 'visit', 'blacklist']));
        }

        return array_merge([
            'visit' => $this->visitPayload($visit->fresh()),
            'visitor' => $this->visitorPayloadSimple($visitor),
            'blacklisted' => false,
            'entry_denied' => false,
            'host_notification_queued' => $queued,
            'badge_issued' => true,
            'badge_number' => $visit->badge_number,
            'message' => 'Visitor registered. Host notified and badge issued.',
        ], $extra);
    }

    protected function resolveVisitorForVisit(string $tenantId, array $data, User $actor): Visitor
    {
        if (! empty($data['visitor_id'])) {
            $visitor = $this->visitors->findVisitor($tenantId, $data['visitor_id']);
            $update = [];
            foreach (['name_en', 'name_bn', 'mobile', 'id_type', 'id_number', 'photo_url', 'id_photo_url', 'organization'] as $field) {
                if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '') {
                    $update[$field] = $data[$field];
                }
            }
            if ($update) {
                $update['updated_by'] = $actor->id;
                $visitor->update($update);
            }

            return $visitor->fresh();
        }

        return $this->visitors->findOrCreateVisitor($tenantId, $data, $actor);
    }

    protected function visitorPayloadSimple(Visitor $visitor): array
    {
        $data = $visitor->toArray();
        $data['id_type_label'] = $visitor->id_type ? (Visitor::ID_TYPES[$visitor->id_type] ?? $visitor->id_type) : null;

        return $data;
    }

    protected function resolveAlternateHost(string $tenantId, array $data, VisitorSetting $setting): ?string
    {
        $candidate = $data['alternate_host_user_id'] ?? $setting->alternate_host_user_id;
        if (! $candidate) {
            return null;
        }
        if (! Str::isUuid($candidate)) {
            $this->fail('alternate_host_user_id', 'Alternate host user not found.');
        }
        $user = User::where('tenant_id', $tenantId)->find($candidate);
        if (! $user) {
            $this->fail('alternate_host_user_id', 'Alternate host user not found.');
        }

        return $user->id;
    }

    protected function resolveEntryGate(string $tenantId, ?string $gateId): ?SecurityGate
    {
        if ($gateId) {
            if (! Str::isUuid($gateId)) {
                $this->fail('entry_gate_id', 'Gate not found.');
            }
            $gate = SecurityGate::where('tenant_id', $tenantId)->find($gateId);
            if (! $gate) {
                $this->fail('entry_gate_id', 'Gate not found.');
            }

            return $gate;
        }
        $default = SecurityGate::where('tenant_id', $tenantId)->where('is_default', true)->first();
        if ($default) {
            return $default;
        }

        return SecurityGate::where('tenant_id', $tenantId)->where('status', 'active')->first();
    }

    public function notifyHostArrival(VisitorVisit $visit, ?User $actor = null): int
    {
        $recipients = $this->hostRecipientUserIds($visit);
        $queued = 0;
        if ($recipients) {
            $variables = $this->visitorVariables($visit);
            $result = $this->engine->trigger($visit->tenant_id, 'security.visitor.arrival', $variables, ['user_ids' => $recipients]);
            $queued = (int) ($result['queued'] ?? 0);
        }
        $visit->update(['host_notified_at' => now()]);

        return $queued;
    }

    public function findVisit(string $tenantId, string $id): VisitorVisit
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $visit = VisitorVisit::with(['meetingRoom', 'gate'])->where('tenant_id', $tenantId)->find($id);
        if (! $visit) {
            abort(404);
        }

        return $visit;
    }

    public function visitShow(string $tenantId, string $id): array
    {
        $visit = $this->findVisit($tenantId, $id);
        $visit->load(['badgeLogs', 'overstayLogs']);
        $data = $this->visitPayload($visit);
        $data['badge_logs'] = $visit->badgeLogs->sortByDesc('printed_at')->values()->all();
        $data['overstay_logs'] = $visit->overstayLogs->sortByDesc('created_at')->values()->all();
        $data['host_recipients'] = $this->hostRecipientUserIds($visit);

        return $data;
    }

    public function hostResponse(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findVisit($tenantId, $visitId);
        if (! in_array($visit->status, ['awaiting_host', 'waiting', 'approved'], true)) {
            $this->fail('status', 'Host response is not allowed for the current visit status ('.$visit->status.').');
        }
        $response = $data['response'];
        $setting = $this->visitorSettingsRow($tenantId);
        $payload = [
            'host_response' => $response,
            'host_responded_at' => now(),
            'host_response_note' => $data['notes'] ?? null,
            'updated_by' => $actor->id,
        ];
        if ($response === 'approved') {
            $payload['status'] = 'approved';
            $payload['badge_number'] = $visit->badge_number ?: $visit->token_number;
            $payload['badge_color'] = $visit->badge_color ?: $this->badgeColorFor($visit->purpose, $visit->relation);
        } elseif ($response === 'denied') {
            $payload['status'] = 'denied';
            $payload['security_decision'] = 'denied';
            $payload['decided_by'] = $actor->id;
            $payload['decided_at'] = now();
            $payload['decision_notes'] = trim('Host denied entry. '.($data['notes'] ?? ''));
        } else {
            $payload['status'] = 'waiting';
            $payload['waiting_area'] = $data['waiting_area'] ?? $visit->waiting_area ?? $setting->waiting_area;
        }
        $visit->update($payload);

        if ($response === 'denied') {
            VisitorIncident::create([
                'tenant_id' => $tenantId,
                'visitor_id' => $visit->visitor_id,
                'visit_id' => $visit->id,
                'incident_type' => 'host_denied',
                'title' => 'Host denied entry: '.$visit->visitor_name,
                'description' => 'Host '.$visit->host_name.' denied entry for visitor '.$visit->visitor_name.' ('.$visit->token_number.').'.(! empty($data['notes']) ? ' Notes: '.$data['notes'] : ''),
                'occurred_at' => now(),
                'gate_id' => $visit->entry_gate_id,
                'status' => 'open',
                'created_by' => $actor->id,
            ]);
        }

        return [
            'visit' => $this->visitPayload($visit->fresh()),
            'message' => 'Host response recorded: '.$response.'.',
        ];
    }

    public function securityDecision(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findVisit($tenantId, $visitId);
        if (in_array($visit->status, ['completed', 'denied', 'cancelled'], true)) {
            $this->fail('status', 'Visit is already closed.');
        }
        $decision = $data['decision'];
        $payload = [
            'security_decision' => $decision === 'wait' ? null : $decision,
            'decided_by' => $actor->id,
            'decided_at' => now(),
            'decision_notes' => $data['notes'] ?? null,
            'updated_by' => $actor->id,
        ];
        if ($decision === 'approved') {
            $payload['status'] = 'approved';
            $payload['badge_number'] = $visit->badge_number ?: $visit->token_number;
            $payload['badge_color'] = $visit->badge_color ?: $this->badgeColorFor($visit->purpose, $visit->relation);
        } elseif ($decision === 'denied') {
            $payload['status'] = 'denied';
        } else {
            $payload['status'] = 'waiting';
            $payload['waiting_area'] = $data['waiting_area'] ?? $visit->waiting_area ?? $this->visitorSettingsRow($tenantId)->waiting_area;
        }
        $visit->update($payload);

        return [
            'visit' => $this->visitPayload($visit->fresh()),
            'message' => 'Security decision recorded: '.$decision.'.',
        ];
    }

    public function markEntry(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findVisit($tenantId, $visitId);
        if (in_array($visit->status, ['active', 'overstay'], true)) {
            $this->fail('status', 'Visitor is already inside the campus.');
        }
        if (in_array($visit->status, ['pre_registered', 'awaiting_host'], true)) {
            $this->fail('status', 'Entry is not allowed until the host or security approves the visit.');
        }
        if (! in_array($visit->status, ['approved', 'waiting'], true)) {
            $this->fail('status', 'Entry is not allowed for visit status '.$visit->status.'.');
        }
        if ($visit->verification_result === 'blacklisted') {
            $this->fail('status', 'Blacklisted visitors cannot enter.');
        }

        $visitor = $visit->visitor_id ? Visitor::where('tenant_id', $tenantId)->find($visit->visitor_id) : null;
        $blacklist = $this->blacklists->findActiveMatch(
            $tenantId,
            $visit->visitor_id_number,
            $visit->visitor_mobile,
            $visit->visitor_name
        );
        if ($blacklist) {
            $handled = $this->blacklists->handleBlacklistArrival(
                $tenantId,
                $blacklist,
                $visitor,
                $visit,
                $visit->entry_gate_id,
                $actor,
                'gate_entry'
            );
            return [
                'visit' => $this->visitPayload($visit->fresh()),
                'entry_denied' => true,
                'blacklist' => $handled['blacklist'],
                'incident' => $handled['incident'],
                'alerted' => $handled['alerted'],
                'message' => 'Entry denied: visitor is blacklisted.',
            ];
        }

        $setting = $this->visitorSettingsRow($tenantId);
        $gate = $this->resolveEntryGate($tenantId, $data['entry_gate_id'] ?? $visit->entry_gate_id);
        $entryAt = ! empty($data['entry_time']) ? Carbon::parse($data['entry_time']) : now();
        $limit = isset($data['visit_duration_limit_minutes'])
            ? (int) $data['visit_duration_limit_minutes']
            : ((int) $visit->visit_duration_limit_minutes ?: (int) $setting->visit_duration_limit_minutes);
        if ($limit < 1) {
            $limit = (int) $setting->visit_duration_limit_minutes;
        }
        $securityNotes = $data['security_notes'] ?? null;
        $visit->update([
            'status' => 'active',
            'entry_time' => $entryAt,
            'entry_gate_id' => $gate?->id,
            'visit_duration_limit_minutes' => $limit,
            'badge_number' => $visit->badge_number ?: $visit->token_number,
            'badge_color' => $visit->badge_color ?: $this->badgeColorFor($visit->purpose, $visit->relation),
            'security_notes' => $securityNotes !== null ? $securityNotes : $visit->security_notes,
            'updated_by' => $actor->id,
        ]);

        return [
            'visit' => $this->visitPayload($visit->fresh()),
            'entry_denied' => false,
            'message' => 'Visitor entry recorded.',
        ];
    }

    public function markExit(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findVisit($tenantId, $visitId);
        if (! in_array($visit->status, ['active', 'overstay'], true)) {
            $this->fail('status', 'Only an active or overstay visitor can exit.');
        }
        if (! $visit->entry_time) {
            $this->fail('entry_time', 'Visit has no entry time.');
        }
        $exitAt = ! empty($data['exit_time']) ? Carbon::parse($data['exit_time']) : now();
        if ($exitAt->lessThan($visit->entry_time)) {
            $this->fail('exit_time', 'Exit time cannot be before entry time.');
        }
        $duration = (int) $visit->entry_time->diffInMinutes($exitAt);
        $payload = [
            'status' => 'completed',
            'exit_time' => $exitAt,
            'duration_minutes' => $duration,
            'security_notes' => $data['security_notes'] ?? $visit->security_notes,
            'updated_by' => $actor->id,
        ];
        if (! empty($data['badge_returned'])) {
            $payload['badge_returned'] = true;
            $payload['badge_returned_at'] = now();
        }
        $visit->update($payload);

        return [
            'visit' => $this->visitPayload($visit->fresh()),
            'message' => 'Visitor exit recorded. Duration: '.$duration.' minutes.',
        ];
    }

    // ===== Badge =====

    public function printBadge(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findVisit($tenantId, $visitId);
        if (in_array($visit->status, ['denied', 'cancelled'], true)) {
            $this->fail('status', 'Badge cannot be printed for a denied or cancelled visit.');
        }
        $setting = $this->visitorSettingsRow($tenantId);
        if (! $visit->badge_number) {
            $visit->badge_number = $visit->token_number;
        }
        if (! $visit->badge_color) {
            $visit->badge_color = $this->badgeColorFor($visit->purpose, $visit->relation);
        }
        $isReprint = (int) $visit->badge_print_count > 0;
        $printerType = $data['printer_type'] ?? $setting->badge_printer_type;
        $badgeSize = $data['badge_size'] ?? $setting->badge_size;
        $visit->badge_printed = true;
        $visit->badge_print_count = (int) $visit->badge_print_count + 1;
        $visit->badge_printed_at = now();
        $visit->updated_by = $actor->id;
        $visit->save();

        $log = VisitorBadgeLog::create([
            'tenant_id' => $tenantId,
            'visit_id' => $visit->id,
            'visitor_id' => $visit->visitor_id,
            'badge_number' => $visit->badge_number,
            'print_type' => $isReprint ? 'reprint' : 'first',
            'printer_type' => $printerType,
            'badge_size' => $badgeSize,
            'badge_color' => $visit->badge_color,
            'printed_by' => $actor->id,
            'printed_at' => now(),
            'notes' => $data['notes'] ?? null,
        ]);
        $template = array_merge($this->visitors->defaultBadgeTemplate(), $setting->badge_template ?? [], $data['template'] ?? []);
        $html = $this->badgeHtml($visit->fresh(), $setting, $template, $printerType, $badgeSize);

        return [
            'print' => [
                'supported' => true,
                'format' => 'pdf_ready_html',
                'badge_number' => $visit->badge_number,
                'badge_color' => $visit->badge_color,
                'badge_color_label' => $this->badgeColorLabel($visit->badge_color),
                'badge_size' => $badgeSize,
                'printer_type' => $printerType,
                'is_reprint' => $isReprint,
                'print_count' => $visit->badge_print_count,
                'printed_at' => now()->toIso8601String(),
            ],
            'print_html' => $html,
            'badge_log' => $log->fresh()->toArray(),
            'visit' => $this->visitPayload($visit->fresh()),
        ];
    }

    public function returnBadge(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findVisit($tenantId, $visitId);
        if ($visit->badge_returned) {
            $this->fail('badge_returned', 'Badge has already been returned.');
        }
        if (! $visit->badge_printed && ! $visit->badge_number) {
            $this->fail('badge', 'No badge has been issued for this visit.');
        }
        $visit->update([
            'badge_returned' => true,
            'badge_returned_at' => now(),
            'security_notes' => $data['notes'] ?? $visit->security_notes,
            'updated_by' => $actor->id,
        ]);
        $this->addOverstayLog($visit, 'badge_returned', $data['notes'] ?? 'Badge returned at gate.', $actor->id);

        return [
            'visit' => $this->visitPayload($visit->fresh()),
            'message' => 'Badge return recorded.',
        ];
    }

    protected function badgeHtml(VisitorVisit $visit, VisitorSetting $setting, array $template, string $printerType, string $badgeSize): string
    {
        $tenant = Tenant::find($visit->tenant_id);
        $schoolName = $tenant?->name_en ?: ($tenant?->name_bn ?: 'School');
        $logoUrl = $tenant?->logo_url;
        $colors = [
            'red' => ['#dc2626', '#ffffff'],
            'blue' => ['#2563eb', '#ffffff'],
            'green' => ['#16a34a', '#ffffff'],
            'yellow' => ['#eab308', '#111827'],
        ];
        $colorKey = in_array($visit->badge_color, ['red', 'blue', 'green', 'yellow'], true) ? $visit->badge_color : 'yellow';
        [$bg, $fg] = $colors[$colorKey];
        $deadline = $this->visitDeadline($visit, $setting);
        if (! $deadline) {
            $deadline = now()->addMinutes((int) $setting->visit_duration_limit_minutes);
        }
        $width = match ($badgeSize) {
            'sticker' => '4in',
            'lanyard' => '3.5in',
            default => '3.5in',
        };
        $height = match ($badgeSize) {
            'sticker' => '3in',
            'lanyard' => '4.5in',
            default => '2.25in',
        };
        $visitorPhoto = $visit->visitor_photo_url
            ? '<img src="'.e($visit->visitor_photo_url).'" alt="Visitor Photo" style="width:70px;height:84px;object-fit:cover;border:1px solid #cbd5e1;border-radius:4px;">'
            : '<div style="width:70px;height:84px;border:1px dashed #94a3b8;border-radius:4px;display:flex;align-items:center;justify-content:center;font-size:10px;color:#64748b;">PHOTO</div>';
        $logo = ($template['show_logo'] ?? true) && $logoUrl
            ? '<img src="'.e($logoUrl).'" alt="Logo" style="height:28px;max-width:80px;object-fit:contain;">'
            : '';
        $qr = ($template['show_qr'] ?? true)
            ? '<div style="text-align:center;margin-top:6px;"><div style="width:58px;height:58px;margin:0 auto;border:2px solid #0f172a;display:flex;align-items:center;justify-content:center;font-size:8px;font-family:monospace;word-break:break-all;overflow:hidden;" data-qr-code="'.e($visit->token_number.'|'.$visit->badge_number).'">QR</div><div style="font-size:7px;font-family:monospace;margin-top:2px;">'.e($visit->badge_number).'</div></div>'
            : '';
        $title = $template['title'] ?? 'VISITOR';
        $hostLine = ($template['show_host'] ?? true)
            ? '<div style="font-size:9px;"><strong>Host:</strong> '.e($visit->host_name).'</div>'
            : '';
        $purposeLine = ($template['show_purpose'] ?? true)
            ? '<div style="font-size:9px;"><strong>Purpose:</strong> '.e(VisitorVisit::PURPOSES[$visit->purpose] ?? $visit->purpose).'</div>'
            : '';
        $expiryLine = ($template['show_expiry'] ?? true)
            ? '<div style="font-size:9px;"><strong>Valid Until:</strong> '.e($deadline->format('d M Y, h:i A')).'</div>'
            : '';
        $dateLine = ($template['show_date_time'] ?? true)
            ? '<div style="font-size:9px;"><strong>Issued:</strong> '.e(now()->format('d M Y, h:i A')).'</div>'
            : '';
        $footer = $template['footer_text'] ?? '';
        $nameLine = $visit->visitor_name_bn
            ? e($visit->visitor_name).' / '.e($visit->visitor_name_bn)
            : e($visit->visitor_name);

        $body = '<div style="width:'.$width.';min-height:'.$height.';border:3px solid '.$bg.';border-radius:8px;overflow:hidden;font-family:Arial,sans-serif;color:#0f172a;background:#ffffff;margin:0 auto;">'
            .'<div style="background:'.$bg.';color:'.$fg.';padding:6px 8px;display:flex;justify-content:space-between;align-items:center;">'
            .'<div style="display:flex;align-items:center;gap:6px;">'.$logo.'<div style="font-size:11px;font-weight:bold;">'.e($schoolName).'</div></div>'
            .'<div style="font-size:15px;font-weight:900;letter-spacing:1px;">'.e(strtoupper((string) $title)).'</div>'
            .'</div>'
            .'<div style="display:flex;gap:8px;padding:8px;">'
            .($template['show_photo'] ?? true ? $visitorPhoto : '')
            .'<div style="flex:1;">'
            .'<div style="font-size:13px;font-weight:bold;line-height:1.2;">'.$nameLine.'</div>'
            .'<div style="font-size:9px;margin-top:2px;"><strong>Badge No:</strong> '.e($visit->badge_number ?: $visit->token_number).'</div>'
            .$hostLine.$purposeLine.$dateLine.$expiryLine
            .'<div style="font-size:8px;color:#64748b;margin-top:3px;">'.e($this->badgeColorLabel($visit->badge_color) ?? '').'</div>'
            .'</div>'
            .$qr
            .'</div>'
            .($footer !== '' ? '<div style="padding:3px 8px;font-size:7px;color:#475569;border-top:1px solid #e2e8f0;text-align:center;">'.e($footer).'</div>' : '')
            .'</div>';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Visitor Badge - '.e($visit->badge_number ?: $visit->token_number).'</title></head>'
            .'<body style="margin:0;padding:12px;background:#f8fafc;">'.$body.'</body></html>';
    }

    // ===== Overstay & Extension =====

    public function requestExtension(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findVisit($tenantId, $visitId);
        if (! in_array($visit->status, ['active', 'overstay'], true)) {
            $this->fail('status', 'Extension can be requested only for an active or overstay visit.');
        }
        if ($visit->extension_status === 'pending') {
            $this->fail('extension_status', 'An extension request is already pending for this visit.');
        }
        $visit->update([
            'extension_minutes' => (int) $data['minutes'],
            'extension_reason' => $data['reason'] ?? null,
            'extension_status' => 'pending',
            'extension_requested_at' => now(),
            'extension_decided_by' => null,
            'extension_decided_at' => null,
            'extension_note' => null,
            'updated_by' => $actor->id,
        ]);
        $this->addOverstayLog($visit, 'extension_requested', 'Extension requested: '.(int) $data['minutes'].' minutes. '.($data['reason'] ?? ''), $actor->id);

        return [
            'visit' => $this->visitPayload($visit->fresh()),
            'message' => 'Extension request submitted for host approval.',
        ];
    }

    public function decideExtension(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findVisit($tenantId, $visitId);
        if ($visit->extension_status !== 'pending') {
            $this->fail('extension_status', 'No pending extension request for this visit.');
        }
        $decision = $data['decision'];
        $setting = $this->visitorSettingsRow($tenantId);
        $payload = [
            'extension_status' => $decision,
            'extension_decided_by' => $actor->id,
            'extension_decided_at' => now(),
            'extension_note' => $data['note'] ?? $data['notes'] ?? null,
            'updated_by' => $actor->id,
        ];
        if ($decision === 'approved') {
            $currentLimit = (int) ($visit->visit_duration_limit_minutes ?: $setting->visit_duration_limit_minutes);
            $newLimit = $currentLimit + (int) $visit->extension_minutes;
            $payload['visit_duration_limit_minutes'] = $newLimit;
            $newDeadline = $visit->entry_time ? $visit->entry_time->copy()->addMinutes($newLimit) : null;
            if ($newDeadline && $newDeadline->greaterThan(now())) {
                $payload['status'] = 'active';
                $payload['overstay_reminder_sent_at'] = null;
                $payload['overstay_alert_sent_at'] = null;
                $payload['overstay_exceeded_at'] = null;
            }
        }
        $visit->update($payload);
        $this->addOverstayLog(
            $visit,
            $decision === 'approved' ? 'extension_approved' : 'extension_rejected',
            'Extension '.(int) $visit->extension_minutes.' minutes '.$decision.'. '.($data['note'] ?? $data['notes'] ?? ''),
            $actor->id
        );

        return [
            'visit' => $this->visitPayload($visit->fresh()),
            'message' => 'Extension '.$decision.'.',
        ];
    }

    // ===== Dashboard & Reports =====

    public function currentDashboard(string $tenantId): array
    {
        $setting = $this->visitorSettingsRow($tenantId);
        $inside = VisitorVisit::with(['meetingRoom', 'gate'])
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['active', 'overstay'])
            ->whereNotNull('entry_time')
            ->whereNull('exit_time')
            ->orderBy('entry_time')
            ->get();
        $insidePayload = $inside->map(fn (VisitorVisit $visit) => $this->visitPayload($visit))->all();
        $overstayList = array_values(array_filter($insidePayload, fn ($row) => $row['is_overstay']));
        $waiting = VisitorVisit::with(['meetingRoom', 'gate'])
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['waiting', 'approved'])
            ->whereNull('entry_time')
            ->orderBy('created_at')
            ->get()
            ->map(fn (VisitorVisit $visit) => $this->visitPayload($visit))
            ->all();
        $expectedToday = VisitorVisit::where('tenant_id', $tenantId)
            ->where('is_preregistered', true)
            ->whereIn('status', ['pre_registered', 'awaiting_host', 'waiting', 'approved'])
            ->whereDate('expected_visit_at', now()->toDateString())
            ->count();
        $totalToday = VisitorVisit::where('tenant_id', $tenantId)
            ->whereDate('entry_time', now()->toDateString())
            ->count();
        $completedToday = VisitorVisit::where('tenant_id', $tenantId)
            ->whereDate('entry_time', now()->toDateString())
            ->where('status', 'completed')
            ->count();
        $unreturnedBadges = VisitorVisit::where('tenant_id', $tenantId)
            ->where('badge_printed', true)
            ->where('badge_returned', false)
            ->whereIn('status', ['active', 'overstay', 'completed'])
            ->count();

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'inside_count' => count($insidePayload),
                'overstay_count' => count($overstayList),
                'waiting_count' => count($waiting),
                'expected_today' => $expectedToday,
                'entries_today' => $totalToday,
                'completed_today' => $completedToday,
                'unreturned_badges' => $unreturnedBadges,
                'visit_duration_limit_minutes' => (int) $setting->visit_duration_limit_minutes,
            ],
            'current_visitors' => $insidePayload,
            'overstay_visitors' => $overstayList,
            'waiting_visitors' => $waiting,
        ];
    }

    public function listVisits(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = $this->filteredVisitsQuery($tenantId, $filters);

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (VisitorVisit $visit) => $this->visitPayload($visit));
    }

    protected function filteredVisitsQuery(string $tenantId, array $filters)
    {
        $query = VisitorVisit::with(['meetingRoom', 'gate'])->where('tenant_id', $tenantId);
        foreach (['status', 'visitor_id', 'host_user_id', 'host_type', 'host_id', 'purpose', 'relation', 'entry_gate_id', 'meeting_room_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (array_key_exists('badge_returned', $filters) && $filters['badge_returned'] !== null && $filters['badge_returned'] !== '') {
            $query->where('badge_returned', filter_var($filters['badge_returned'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('is_preregistered', $filters) && $filters['is_preregistered'] !== null && $filters['is_preregistered'] !== '') {
            $query->where('is_preregistered', filter_var($filters['is_preregistered'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('is_overstay', $filters) && $filters['is_overstay'] !== null && $filters['is_overstay'] !== '') {
            if (filter_var($filters['is_overstay'], FILTER_VALIDATE_BOOLEAN)) {
                $query->where(function ($where) {
                    $where->where('status', 'overstay')->orWhere('overstay_exceeded_at', '!=', null);
                });
            } else {
                $query->where('status', '!=', 'overstay')->whereNull('overstay_exceeded_at');
            }
        }
        if (! empty($filters['date'])) {
            $query->whereRaw('DATE(COALESCE(entry_time, expected_visit_at, created_at)) = ?', [$filters['date']]);
        }
        if (! empty($filters['from'])) {
            $query->whereRaw('DATE(COALESCE(entry_time, expected_visit_at, created_at)) >= ?', [$filters['from']]);
        }
        if (! empty($filters['to'])) {
            $query->whereRaw('DATE(COALESCE(entry_time, expected_visit_at, created_at)) <= ?', [$filters['to']]);
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('visitor_name', 'ilike', $like)
                    ->orWhere('visitor_name_bn', 'ilike', $like)
                    ->orWhere('visitor_mobile', 'ilike', $like)
                    ->orWhere('visitor_id_number', 'ilike', $like)
                    ->orWhere('host_name', 'ilike', $like)
                    ->orWhere('token_number', 'ilike', $like)
                    ->orWhere('badge_number', 'ilike', $like);
            });
        }

        return $query;
    }

    public function analytics(string $tenantId, array $filters = []): array
    {
        $visits = $this->filteredVisitsQuery($tenantId, $filters)->orderBy('created_at')->get();
        $total = $visits->count();
        $completed = $visits->where('status', 'completed');
        $overstayCount = $visits->filter(fn (VisitorVisit $v) => $v->status === 'overstay' || $v->overstay_exceeded_at !== null)->count();
        $durations = $completed->pluck('duration_minutes')->filter(fn ($d) => $d !== null);
        $byDate = $visits->groupBy(function (VisitorVisit $v) {
            return ($v->entry_time ?? $v->expected_visit_at ?? $v->created_at)?->format('Y-m-d') ?? 'unknown';
        })->map->count()->sortKeys()->all();
        $byPurpose = $visits->groupBy('purpose')->map->count()->all();
        $byRelation = $visits->groupBy('relation')->map->count()->all();
        $byStatus = $visits->groupBy('status')->map->count()->all();
        $byHost = $visits->groupBy(fn (VisitorVisit $v) => ($v->host_user_id ?: $v->host_id ?: 'unknown').'|'.$v->host_name)
            ->map(function ($group) {
                $first = $group->first();

                return [
                    'host_type' => $first->host_type,
                    'host_id' => $first->host_user_id ?: $first->host_id,
                    'host_name' => $first->host_name,
                    'visit_count' => $group->count(),
                ];
            })->sortByDesc('visit_count')->values()->all();
        $byVisitor = $visits->groupBy(fn (VisitorVisit $v) => $v->visitor_id ?: ('name:'.$v->visitor_name))
            ->map(function ($group) {
                $first = $group->first();

                return [
                    'visitor_id' => $first->visitor_id,
                    'visitor_name' => $first->visitor_name,
                    'visitor_mobile' => $first->visitor_mobile,
                    'visit_count' => $group->count(),
                    'last_visit_at' => ($first->entry_time ?? $first->expected_visit_at ?? $first->created_at)?->toIso8601String(),
                ];
            })->sortByDesc('visit_count')->values()->all();
        $peakTimes = $visits->filter(fn (VisitorVisit $v) => $v->entry_time !== null)
            ->groupBy(fn (VisitorVisit $v) => $v->entry_time->format('H:00'))
            ->map->count()
            ->sortKeys()
            ->all();
        $peakHours = collect($peakTimes)->sortDesc()->take(5)->map(fn ($count, $hour) => ['hour' => $hour, 'count' => $count])->values()->all();

        return [
            'summary' => [
                'total_visits' => $total,
                'completed_visits' => $completed->count(),
                'active_visits' => $visits->whereIn('status', ['active', 'overstay'])->count(),
                'overstay_count' => $overstayCount,
                'average_duration_minutes' => $durations->count() ? round((float) $durations->avg(), 2) : 0,
                'badge_unreturned_count' => $visits->filter(fn (VisitorVisit $v) => $v->badge_printed && ! $v->badge_returned && $v->status === 'completed')->count(),
                'unique_visitors' => $visits->pluck('visitor_id')->filter()->unique()->count(),
                'unique_hosts' => $visits->pluck('host_name')->filter()->unique()->count(),
            ],
            'by_date' => $byDate,
            'by_purpose' => collect($byPurpose)->map(fn ($count, $key) => ['purpose' => $key, 'label' => VisitorVisit::PURPOSES[$key] ?? $key, 'count' => $count])->values()->all(),
            'by_relation' => collect($byRelation)->map(fn ($count, $key) => ['relation' => $key, 'label' => VisitorVisit::RELATIONS[$key] ?? $key, 'count' => $count])->values()->all(),
            'by_status' => $byStatus,
            'by_host' => $byHost,
            'by_visitor' => $byVisitor,
            'peak_hours' => collect($peakTimes)->map(fn ($count, $hour) => ['hour' => $hour, 'count' => $count])->values()->all(),
            'top_peak_hours' => $peakHours,
        ];
    }

    public function exportVisits(string $tenantId, array $filters = []): array
    {
        $visits = $this->filteredVisitsQuery($tenantId, $filters)->orderBy('created_at')->get();
        $headers = [
            'Token Number', 'Visitor Name', 'Visitor Name (BN)', 'Mobile', 'Organization', 'ID Type', 'ID Number',
            'Pre-registered', 'Host Type', 'Host Name', 'Relation', 'Purpose', 'Custom Purpose',
            'Entry Gate', 'Meeting Room', 'Entry Time', 'Exit Time', 'Duration (Minutes)',
            'Badge Number', 'Badge Printed', 'Badge Print Count', 'Badge Returned', 'Badge Returned At',
            'Status', 'Verification Result', 'Vehicle Number', 'Security Notes',
        ];
        $rows = $visits->map(function (VisitorVisit $v) {
            return [
                $v->token_number,
                $v->visitor_name,
                $v->visitor_name_bn,
                $v->visitor_mobile,
                $v->organization,
                $v->visitor_id_type ? (Visitor::ID_TYPES[$v->visitor_id_type] ?? $v->visitor_id_type) : null,
                $v->visitor_id_number,
                $v->is_preregistered ? 'Yes' : 'No',
                VisitorVisit::HOST_TYPES[$v->host_type] ?? $v->host_type,
                $v->host_name,
                VisitorVisit::RELATIONS[$v->relation] ?? $v->relation,
                VisitorVisit::PURPOSES[$v->purpose] ?? $v->purpose,
                $v->custom_purpose,
                $v->gate?->name,
                $v->meetingRoom?->name,
                $v->entry_time?->format('Y-m-d H:i'),
                $v->exit_time?->format('Y-m-d H:i'),
                $v->duration_minutes,
                $v->badge_number,
                $v->badge_printed ? 'Yes' : 'No',
                $v->badge_print_count,
                $v->badge_returned ? 'Yes' : 'No',
                $v->badge_returned_at?->format('Y-m-d H:i'),
                $v->status,
                $v->verification_result,
                $v->vehicle_number,
                $v->security_notes,
            ];
        })->all();
        $tenant = Tenant::find($tenantId);
        $head = '';
        foreach ($headers as $header) {
            $head .= '<th>'.e($header).'</th>';
        }
        $body = '';
        foreach ($rows as $row) {
            $body .= '<tr>';
            foreach ($row as $value) {
                $body .= '<td>'.e((string) ($value ?? '-')).'</td>';
            }
            $body .= '</tr>';
        }
        $printHtml = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Visitor Visit History</title>'
            .'<style>body{font-family:Arial,sans-serif;font-size:11px;color:#111827;}table{width:100%;border-collapse:collapse;}th,td{border:1px solid #cbd5e1;padding:5px;text-align:left;}th{background:#f1f5f9;}</style>'
            .'</head><body><h1>'.e($tenant?->name_en ?? 'School').'</h1><h2>Visitor Visit History</h2>'
            .'<p>Generated: '.e(now()->format('d M Y, h:i A')).' | Total: '.count($rows).'</p>'
            .'<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table></body></html>';

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($value) => $value ?? '', $row));
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return [
            'headers' => $headers,
            'rows' => $rows,
            'total' => count($rows),
            'csv' => $csv,
            'print_html' => $printHtml,
            'filename' => 'visitor-visit-history-'.now()->format('Ymd-His'),
        ];
    }

    // ===== Scheduled Alerts Processing =====

    public function processAlerts(?string $tenantId = null): array
    {
        $counts = [
            'tenants_processed' => 0,
            'blacklists_expired' => 0,
            'host_timeouts' => 0,
            'overstay_reminders' => 0,
            'overstay_alerts' => 0,
            'overstay_exceeded' => 0,
            'badge_unreturned_alerts' => 0,
            'id_copies_purged' => 0,
        ];

        if ($tenantId) {
            if (! Tenant::where('id', $tenantId)->exists()) {
                return $counts;
            }
            $tenantIds = [$tenantId];
        } else {
            $tenantIds = Tenant::pluck('id')->all();
        }
        $counts['tenants_processed'] = count($tenantIds);
        $counts['blacklists_expired'] = $this->blacklists->expireTemporary($tenantId);

        foreach ($tenantIds as $tid) {
            $setting = $this->visitorSettingsRow($tid);
            $now = now();

            // 1. Host response timeout -> alternate host + admin/security
            $timeoutVisits = VisitorVisit::where('tenant_id', $tid)
                ->where('status', 'awaiting_host')
                ->whereNotNull('timeout_at')
                ->where('timeout_at', '<=', $now)
                ->whereNull('timeout_processed_at')
                ->get();
            foreach ($timeoutVisits as $visit) {
                $alt = $visit->alternate_host_user_id ?: $setting->alternate_host_user_id;
                $recipients = array_values(array_unique(array_filter(array_merge(
                    $alt ? [$alt] : [],
                    $this->visitorAdminUserIds($tid),
                    $this->securityStaffUserIds($tid)
                ))));
                $variables = $this->visitorVariables($visit, [
                    'message' => 'Host '.$visit->host_name.' did not respond within '.$setting->host_response_timeout_minutes.' minutes for visitor '.$visit->visitor_name.'. Security decision is required.',
                ]);
                if ($recipients) {
                    $result = $this->engine->trigger($tid, 'security.visitor.host_timeout', $variables, ['user_ids' => $recipients]);
                    if (! empty($result['queued'])) {
                        $counts['host_timeouts']++;
                    }
                }
                $update = ['timeout_processed_at' => $now];
                if (! $visit->host_response) {
                    $update['host_response'] = 'timeout';
                }
                $visit->update($update);
            }

            // 2. Active/overstay visits: reminder, limit alert, exceeded
            $activeVisits = VisitorVisit::with(['meetingRoom', 'gate'])
                ->where('tenant_id', $tid)
                ->whereIn('status', ['active', 'overstay'])
                ->whereNotNull('entry_time')
                ->whereNull('exit_time')
                ->get();
            foreach ($activeVisits as $visit) {
                $deadline = $this->visitDeadline($visit, $setting);
                if (! $deadline) {
                    continue;
                }
                $reminderMinutes = (int) $setting->overstay_reminder_minutes;
                $reminderAt = $deadline->copy()->subMinutes($reminderMinutes);
                $alertedThisPass = false;

                if ($deadline->greaterThan($now) && $now->greaterThanOrEqualTo($reminderAt) && ! $visit->overstay_reminder_sent_at) {
                    $hostIds = $this->hostRecipientUserIds($visit);
                    if (! $hostIds) {
                        $hostIds = array_values(array_unique(array_merge($this->securityStaffUserIds($tid), $this->visitorAdminUserIds($tid))));
                    }
                    $variables = $this->visitorVariables($visit, [
                        'limit_minutes' => (string) (int) $visit->visit_duration_limit_minutes,
                        'minutes_left' => (string) max(0, (int) $now->diffInMinutes($deadline, false)),
                        'deadline' => $deadline->format('d M Y, h:i A'),
                        'message' => 'Visitor '.$visit->visitor_name.' visit limit will end at '.$deadline->format('h:i A').'.',
                    ]);
                    if ($hostIds) {
                        $result = $this->engine->trigger($tid, 'security.visitor.overstay_reminder', $variables, ['user_ids' => $hostIds]);
                        if (! empty($result['queued'])) {
                            $counts['overstay_reminders']++;
                        }
                    }
                    $visit->update(['overstay_reminder_sent_at' => $now]);
                    $this->addOverstayLog($visit, 'reminder', 'Reminder sent '.$reminderMinutes.' minutes before limit.', null);
                    $visit->refresh();
                }

                if ($now->greaterThanOrEqualTo($deadline) && ! $visit->overstay_alert_sent_at) {
                    $recipients = array_values(array_unique(array_merge(
                        $this->securityStaffUserIds($tid),
                        $this->visitorAdminUserIds($tid)
                    )));
                    $variables = $this->visitorVariables($visit, [
                        'limit_minutes' => (string) (int) ($visit->visit_duration_limit_minutes ?: $setting->visit_duration_limit_minutes),
                        'deadline' => $deadline->format('d M Y, h:i A'),
                        'entry_time' => $visit->entry_time?->format('h:i A') ?? '',
                        'overstay_minutes' => '0',
                        'message' => 'Visitor '.$visit->visitor_name.' reached visit duration limit ('.($visit->visit_duration_limit_minutes ?: $setting->visit_duration_limit_minutes).' minutes). Host: '.$visit->host_name.'.',
                    ]);
                    if ($recipients) {
                        $result = $this->engine->trigger($tid, 'security.visitor.overstay_alert', $variables, ['user_ids' => $recipients]);
                        if (! empty($result['queued'])) {
                            $counts['overstay_alerts']++;
                        }
                    }
                    $visit->update(['overstay_alert_sent_at' => $now]);
                    $this->addOverstayLog($visit, 'limit_reached', 'Visit duration limit reached.', null);
                    $visit->refresh();
                    $alertedThisPass = true;
                }

                if ($now->greaterThan($deadline) && ! $alertedThisPass && ! $visit->overstay_exceeded_at) {
                    $overstayMinutes = (int) $deadline->diffInMinutes($now);
                    $recipients = array_values(array_unique(array_filter(array_merge(
                        $this->hostRecipientUserIds($visit),
                        $this->securityStaffUserIds($tid),
                        $this->visitorAdminUserIds($tid)
                    ))));
                    $variables = $this->visitorVariables($visit, [
                        'limit_minutes' => (string) (int) ($visit->visit_duration_limit_minutes ?: $setting->visit_duration_limit_minutes),
                        'deadline' => $deadline->format('d M Y, h:i A'),
                        'entry_time' => $visit->entry_time?->format('h:i A') ?? '',
                        'overstay_minutes' => (string) $overstayMinutes,
                        'message' => 'Visitor '.$visit->visitor_name.' has exceeded the visit limit by '.$overstayMinutes.' minutes. Host: '.$visit->host_name.'.',
                    ]);
                    if ($recipients) {
                        $result = $this->engine->trigger($tid, 'security.visitor.overstay_exceeded', $variables, ['user_ids' => $recipients]);
                        if (! empty($result['queued'])) {
                            $counts['overstay_exceeded']++;
                        }
                    }
                    $visit->update([
                        'status' => 'overstay',
                        'overstay_exceeded_at' => $now,
                    ]);
                    $this->addOverstayLog($visit, 'exceeded', 'Visit limit exceeded by '.$overstayMinutes.' minutes.', null);
                }
            }

            // 3. Unreturned badge alerts (completed visits, badge not returned after 30 minutes)
            $unreturned = VisitorVisit::with(['meetingRoom', 'gate'])
                ->where('tenant_id', $tid)
                ->where('status', 'completed')
                ->where('badge_printed', true)
                ->where('badge_returned', false)
                ->whereNull('badge_unreturned_alerted_at')
                ->whereNotNull('exit_time')
                ->where('exit_time', '<=', $now->copy()->subMinutes(30))
                ->get();
            foreach ($unreturned as $visit) {
                $recipients = array_values(array_unique(array_merge(
                    $this->securityStaffUserIds($tid),
                    $this->visitorAdminUserIds($tid)
                )));
                $variables = $this->visitorVariables($visit, [
                    'exit_time' => $visit->exit_time?->format('d M Y, h:i A') ?? '',
                    'message' => 'Visitor badge '.($visit->badge_number ?: $visit->token_number).' for '.$visit->visitor_name.' has not been returned after exit.',
                ]);
                if ($recipients) {
                    $result = $this->engine->trigger($tid, 'security.visitor.badge_unreturned', $variables, ['user_ids' => $recipients]);
                    if (! empty($result['queued'])) {
                        $counts['badge_unreturned_alerts']++;
                    }
                }
                $visit->update(['badge_unreturned_alerted_at' => $now]);
                $this->addOverstayLog($visit, 'badge_unreturned', 'Unreturned badge alert sent.', null);
            }

            // 4. ID copy retention purge
            $retentionDays = (int) $setting->id_retention_days;
            if ($retentionDays > 0) {
                $cutoff = $now->copy()->subDays($retentionDays);
                $verificationsPurged = VisitorVerification::where('tenant_id', $tid)
                    ->whereNotNull('id_photo_url')
                    ->whereNull('id_copy_purged_at')
                    ->where('created_at', '<=', $cutoff)
                    ->update(['id_photo_url' => null, 'id_copy_purged_at' => $now]);
                $visitorsPurged = Visitor::where('tenant_id', $tid)
                    ->whereNotNull('id_photo_url')
                    ->where('created_at', '<=', $cutoff)
                    ->update(['id_photo_url' => null]);
                $counts['id_copies_purged'] += (int) $verificationsPurged + (int) $visitorsPurged;
            }
        }

        return $counts;
    }
}
