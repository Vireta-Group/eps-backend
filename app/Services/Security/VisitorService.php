<?php

namespace App\Services\Security;

use App\Models\Tenant;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorBlacklist;
use App\Models\VisitorIncident;
use App\Models\VisitorMeetingRoom;
use App\Models\VisitorSetting;
use App\Models\VisitorVerification;
use App\Models\VisitorVisit;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\VisitorHelpers;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class VisitorService
{
    use VisitorHelpers;

    public function __construct(
        protected NotificationDispatchService $dispatcher,
        protected NotificationEngine $engine,
        protected VisitorBlacklistService $blacklists
    ) {
    }

    public function meta(): array
    {
        return [
            'default_settings' => VisitorSetting::DEFAULTS,
            'host_types' => collect(VisitorVisit::HOST_TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'relations' => collect(VisitorVisit::RELATIONS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'purposes' => collect(VisitorVisit::PURPOSES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'id_types' => collect(Visitor::ID_TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'verification_results' => VisitorVerification::RESULTS,
            'visit_statuses' => VisitorVisit::STATUSES,
            'badge_colors' => [
                ['value' => 'red', 'label' => 'Red (Official/Government)'],
                ['value' => 'blue', 'label' => 'Blue (Parent/Guardian)'],
                ['value' => 'green', 'label' => 'Green (Delivery/Maintenance)'],
                ['value' => 'yellow', 'label' => 'Yellow (General Visitor)'],
            ],
            'printer_types' => VisitorSetting::PRINTER_TYPES,
            'badge_sizes' => VisitorSetting::BADGE_SIZES,
            'blacklist_reason_types' => collect(VisitorBlacklist::REASON_TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'blacklist_duration_types' => VisitorBlacklist::DURATION_TYPES,
            'blacklist_statuses' => VisitorBlacklist::STATUSES,
            'incident_types' => collect(VisitorIncident::TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'incident_statuses' => VisitorIncident::STATUSES,
            'default_badge_template' => $this->defaultBadgeTemplate(),
        ];
    }

    public function defaultBadgeTemplate(): array
    {
        return [
            'title' => 'VISITOR',
            'show_logo' => true,
            'show_photo' => true,
            'show_qr' => true,
            'show_host' => true,
            'show_purpose' => true,
            'show_expiry' => true,
            'show_date_time' => true,
            'footer_text' => 'Please return this badge at the gate.',
        ];
    }

    public function settings(string $tenantId): array
    {
        $setting = $this->visitorSettingsRow($tenantId);
        $data = $setting->toArray();
        $data['badge_template'] = array_merge($this->defaultBadgeTemplate(), $setting->badge_template ?? []);
        $data['badge_color_lookup'] = [
            'red' => 'Official/Government',
            'blue' => 'Parent/Guardian',
            'green' => 'Delivery/Maintenance',
            'yellow' => 'General Visitor',
        ];

        return $data;
    }

    public function updateSettings(string $tenantId, array $data, User $actor): array
    {
        $setting = $this->visitorSettingsRow($tenantId);
        $allowed = [
            'visit_duration_limit_minutes', 'overstay_reminder_minutes', 'host_response_timeout_minutes',
            'alternate_host_user_id', 'waiting_area', 'badge_template', 'badge_printer_type',
            'badge_size', 'id_retention_days', 'contact_phone', 'blacklist_instructions', 'notes',
        ];
        $payload = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        if (! empty($payload['alternate_host_user_id'])) {
            $alternate = User::where('tenant_id', $tenantId)->find($payload['alternate_host_user_id']);
            if (! $alternate) {
                $this->fail('alternate_host_user_id', 'Alternate host user not found.');
            }
        }
        if (array_key_exists('badge_template', $payload) && is_array($payload['badge_template'])) {
            $payload['badge_template'] = array_merge($this->defaultBadgeTemplate(), $payload['badge_template']);
        }
        $payload['updated_by'] = $actor->id;
        $setting->update($payload);

        return $this->settings($tenantId);
    }

    // ===== Visitor Registry =====

    public function listVisitors(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = Visitor::where('tenant_id', $tenantId);
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('name_en', 'ilike', $like)
                    ->orWhere('name_bn', 'ilike', $like)
                    ->orWhere('mobile', 'ilike', $like)
                    ->orWhere('id_number', 'ilike', $like)
                    ->orWhere('visitor_code', 'ilike', $like)
                    ->orWhere('organization', 'ilike', $like);
            });
        }
        if (! empty($filters['id_type'])) {
            $query->where('id_type', $filters['id_type']);
        }
        if (array_key_exists('is_allowed', $filters) && $filters['is_allowed'] !== null && $filters['is_allowed'] !== '') {
            $query->where('is_allowed', filter_var($filters['is_allowed'], FILTER_VALIDATE_BOOLEAN));
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (Visitor $visitor) => $this->visitorPayload($visitor));
    }

    public function findVisitor(string $tenantId, string $id): Visitor
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $visitor = Visitor::where('tenant_id', $tenantId)->find($id);
        if (! $visitor) {
            abort(404);
        }

        return $visitor;
    }

    public function createVisitor(string $tenantId, array $data, User $actor): array
    {
        $visitor = Visitor::create([
            'tenant_id' => $tenantId,
            'visitor_code' => $this->nextNumber(Visitor::class, $tenantId, 'visitor_code', 'VIS-'),
            'name_en' => $data['name_en'],
            'name_bn' => $data['name_bn'] ?? null,
            'mobile' => $data['mobile'] ?? null,
            'id_type' => $data['id_type'] ?? null,
            'id_number' => isset($data['id_number']) ? trim((string) $data['id_number']) : null,
            'id_photo_url' => $data['id_photo_url'] ?? null,
            'photo_url' => $data['photo_url'] ?? null,
            'organization' => $data['organization'] ?? null,
            'is_allowed' => (bool) ($data['is_allowed'] ?? false),
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
        $blacklist = $this->blacklists->findActiveMatch($tenantId, $visitor->id_number, $visitor->mobile, $visitor->name_en);

        return $this->visitorPayload($visitor, $blacklist);
    }

    public function updateVisitor(string $tenantId, string $id, array $data, User $actor): array
    {
        $visitor = $this->findVisitor($tenantId, $id);
        $allowed = [
            'name_en', 'name_bn', 'mobile', 'id_type', 'id_number', 'id_photo_url',
            'photo_url', 'organization', 'is_allowed', 'notes',
        ];
        $payload = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        $payload['updated_by'] = $actor->id;
        $visitor->update($payload);
        $blacklist = $this->blacklists->findActiveMatch($tenantId, $visitor->id_number, $visitor->mobile, $visitor->name_en);

        return $this->visitorPayload($visitor->fresh(), $blacklist);
    }

    public function deleteVisitor(string $tenantId, string $id): void
    {
        $visitor = $this->findVisitor($tenantId, $id);
        $active = VisitorVisit::where('tenant_id', $tenantId)
            ->where('visitor_id', $visitor->id)
            ->whereIn('status', ['pre_registered', 'awaiting_host', 'waiting', 'approved', 'active', 'overstay'])
            ->exists();
        if ($active) {
            $this->fail('visitor', 'Cannot delete a visitor with active or pending visits.');
        }
        $visitor->delete();
    }

    protected function visitorPayload(Visitor $visitor, ?VisitorBlacklist $blacklist = null): array
    {
        $data = $this->visitorPayloadBase($visitor);
        $data['is_blacklisted'] = $blacklist !== null;
        $data['blacklist'] = $blacklist ? $this->blacklists->payload($blacklist) : null;

        return $data;
    }

    protected function visitorPayloadBase(Visitor $visitor): array
    {
        $data = $visitor->toArray();
        $data['id_type_label'] = $visitor->id_type ? (Visitor::ID_TYPES[$visitor->id_type] ?? $visitor->id_type) : null;

        return $data;
    }

    public function findOrCreateVisitor(string $tenantId, array $data, User $actor): Visitor
    {
        $idNumber = isset($data['id_number']) ? trim((string) $data['id_number']) : null;
        $mobile = trim((string) ($data['mobile'] ?? ''));
        $visitor = null;
        if ($idNumber) {
            $visitor = Visitor::where('tenant_id', $tenantId)
                ->whereRaw('LOWER(id_number) = ?', [strtolower($idNumber)])
                ->first();
        }
        if (! $visitor && $mobile !== '') {
            $visitor = Visitor::where('tenant_id', $tenantId)->where('mobile', $mobile)->first();
        }
        $name = trim((string) ($data['name_en'] ?? $data['name'] ?? $visitor?->name_en ?? ''));
        if ($name === '') {
            $this->fail('name_en', 'Visitor name is required.');
        }
        $payload = [
            'name_en' => $name,
            'name_bn' => $data['name_bn'] ?? $visitor?->name_bn,
            'mobile' => $mobile !== '' ? $mobile : $visitor?->mobile,
            'id_type' => $data['id_type'] ?? $visitor?->id_type,
            'id_number' => $idNumber ?: $visitor?->id_number,
            'id_photo_url' => $data['id_photo_url'] ?? $visitor?->id_photo_url,
            'photo_url' => $data['photo_url'] ?? $visitor?->photo_url,
            'organization' => $data['organization'] ?? $visitor?->organization,
        ];
        if ($visitor) {
            $payload['updated_by'] = $actor->id;
            $visitor->update($payload);
        } else {
            $visitor = Visitor::create($payload + [
                'tenant_id' => $tenantId,
                'visitor_code' => $this->nextNumber(Visitor::class, $tenantId, 'visitor_code', 'VIS-'),
                'is_allowed' => false,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
        }

        return $visitor->fresh();
    }

    public function lookup(string $tenantId, array $filters): array
    {
        $query = Visitor::where('tenant_id', $tenantId);
        $search = trim((string) ($filters['query'] ?? $filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($where) use ($like) {
                $where->where('name_en', 'ilike', $like)
                    ->orWhere('name_bn', 'ilike', $like)
                    ->orWhere('mobile', 'ilike', $like)
                    ->orWhere('id_number', 'ilike', $like)
                    ->orWhere('visitor_code', 'ilike', $like);
            });
        }
        if (! empty($filters['mobile'])) {
            $query->where('mobile', $filters['mobile']);
        }
        if (! empty($filters['id_number'])) {
            $query->whereRaw('LOWER(id_number) = ?', [strtolower(trim((string) $filters['id_number']))]);
        }
        $visitors = $query->orderByDesc('updated_at')->limit(25)->get();

        $results = $visitors->map(function (Visitor $visitor) use ($tenantId) {
            $blacklist = $this->blacklists->findActiveMatch($tenantId, $visitor->id_number, $visitor->mobile, $visitor->name_en);
            $latestVisit = VisitorVisit::where('tenant_id', $tenantId)
                ->where('visitor_id', $visitor->id)
                ->orderByDesc('created_at')
                ->first();

            return array_merge($this->visitorPayload($visitor, $blacklist), [
                'visit_count' => VisitorVisit::where('tenant_id', $tenantId)->where('visitor_id', $visitor->id)->count(),
                'last_visit_at' => $latestVisit?->entry_time?->toIso8601String() ?? $latestVisit?->expected_visit_at?->toIso8601String(),
            ]);
        })->all();

        return [
            'query' => $search,
            'total' => count($results),
            'visitors' => $results,
        ];
    }

    // ===== ID Verification =====

    public function verify(string $tenantId, array $data, User $actor): array
    {
        $visitor = null;
        if (! empty($data['visitor_id'])) {
            if (! Str::isUuid($data['visitor_id'])) {
                $this->fail('visitor_id', 'Visitor not found.');
            }
            $visitor = Visitor::where('tenant_id', $tenantId)->find($data['visitor_id']);
            if (! $visitor) {
                $this->fail('visitor_id', 'Visitor not found.');
            }
        }
        $visit = null;
        if (! empty($data['visit_id'])) {
            if (! Str::isUuid($data['visit_id'])) {
                $this->fail('visit_id', 'Visit not found.');
            }
            $visit = VisitorVisit::where('tenant_id', $tenantId)->find($data['visit_id']);
            if (! $visit) {
                $this->fail('visit_id', 'Visit not found.');
            }
        }
        if (! $visitor && $visit?->visitor_id) {
            $visitor = Visitor::where('tenant_id', $tenantId)->find($visit->visitor_id);
        }

        $idType = $data['id_type'] ?? $visitor?->id_type ?? $visit?->visitor_id_type;
        $idNumber = trim((string) ($data['id_number'] ?? $visitor?->id_number ?? $visit?->visitor_id_number ?? ''));
        $mobile = trim((string) ($data['mobile'] ?? $visitor?->mobile ?? $visit?->visitor_mobile ?? ''));
        $name = trim((string) ($data['name'] ?? $visitor?->name_en ?? $visit?->visitor_name ?? ''));
        $idPhotoUrl = $data['id_photo_url'] ?? null;
        $idValid = (bool) ($data['id_valid'] ?? false);
        $isSuspicious = (bool) ($data['is_suspicious'] ?? false);

        $blacklist = $this->blacklists->findActiveMatch($tenantId, $idNumber, $mobile, $name);
        $allowedMatch = (bool) ($visitor?->is_allowed ?? false) || (bool) ($data['allowed_list_match'] ?? false);

        if ($blacklist) {
            $result = 'blacklisted';
        } elseif ($isSuspicious) {
            $result = 'suspicious';
        } elseif ($allowedMatch || $idValid) {
            $result = 'allowed';
        } else {
            $result = 'unknown';
        }

        $verification = VisitorVerification::create([
            'tenant_id' => $tenantId,
            'visitor_id' => $visitor?->id ?? $visit?->visitor_id,
            'visit_id' => $visit?->id,
            'id_type' => $idType,
            'id_number' => $idNumber !== '' ? $idNumber : null,
            'id_photo_url' => $idPhotoUrl,
            'id_valid' => $idValid,
            'blacklist_checked' => true,
            'blacklist_match' => $blacklist !== null,
            'blacklist_id' => $blacklist?->id,
            'allowed_list_checked' => true,
            'allowed_list_match' => $allowedMatch,
            'result' => $result,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        $extra = [];
        if ($visit) {
            $visit->update([
                'verification_result' => $result,
                'visitor_id' => $visit->visitor_id ?: $visitor?->id,
            ]);
            $extra['visit'] = $this->visitPayload($visit->fresh());
        }

        if ($blacklist) {
            $handled = $this->blacklists->handleBlacklistArrival(
                $tenantId,
                $blacklist,
                $visitor,
                $visit,
                $visit?->entry_gate_id,
                $actor,
                'id_verification'
            );
            $extra['blacklist'] = $handled['blacklist'];
            $extra['incident'] = $handled['incident'];
            $extra['alerted'] = $handled['alerted'];
            $extra['instructions'] = $handled['instructions'];
            $extra['contact_phone'] = $handled['contact_phone'];
            if ($visit) {
                $extra['visit'] = $this->visitPayload($visit->fresh());
            }
        } elseif ($result === 'suspicious') {
            $incident = VisitorIncident::create([
                'tenant_id' => $tenantId,
                'visitor_id' => $visitor?->id ?? $visit?->visitor_id,
                'visit_id' => $visit?->id,
                'incident_type' => 'suspicious_id',
                'title' => 'Suspicious ID verification: '.($name ?: $idNumber),
                'description' => 'ID verification flagged as suspicious and requires security staff review.'.($data['notes'] ? ' Notes: '.$data['notes'] : ''),
                'occurred_at' => now(),
                'gate_id' => $visit?->entry_gate_id,
                'status' => 'open',
                'created_by' => $actor->id,
            ]);
            $extra['incident'] = $this->blacklists->incidentPayload($incident->fresh(['visitor', 'visit', 'blacklist']));
        }

        $verification->load(['visitor', 'visit', 'blacklist']);

        return array_merge([
            'verification' => $this->verificationPayload($verification),
            'result' => $result,
            'result_label' => ucfirst($result),
            'blacklist_match' => $blacklist !== null,
            'allowed_list_match' => $allowedMatch,
            'id_valid' => $idValid,
            'requires_host_confirmation' => $result === 'unknown',
            'entry_denied' => $result === 'blacklisted',
        ], $extra);
    }

    public function verificationPayload(VisitorVerification $verification): array
    {
        $data = $verification->toArray();
        $data['result_label'] = ucfirst((string) $verification->result);
        $data['visitor_name'] = $verification->visitor?->name_en ?? $verification->visit?->visitor_name;
        $data['token_number'] = $verification->visit?->token_number;

        return $data;
    }

    public function listVerifications(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = VisitorVerification::with(['visitor', 'visit', 'blacklist'])->where('tenant_id', $tenantId);
        foreach (['result', 'visitor_id', 'visit_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (VisitorVerification $verification) => $this->verificationPayload($verification));
    }
}
