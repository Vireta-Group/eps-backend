<?php

namespace App\Services\Security;

use App\Models\Tenant;
use App\Models\User;
use App\Models\Visitor;
use App\Models\VisitorBlacklist;
use App\Models\VisitorBlacklistHistory;
use App\Models\VisitorIncident;
use App\Models\VisitorVisit;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\VisitorHelpers;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class VisitorBlacklistService
{
    use VisitorHelpers;

    public function __construct(
        protected NotificationDispatchService $dispatcher,
        protected NotificationEngine $engine
    ) {
    }

    public function meta(): array
    {
        return [
            'reason_types' => collect(VisitorBlacklist::REASON_TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'duration_types' => VisitorBlacklist::DURATION_TYPES,
            'statuses' => VisitorBlacklist::STATUSES,
        ];
    }

    public function payload(VisitorBlacklist $blacklist): array
    {
        $blacklist->loadMissing(['addedBy', 'removedBy', 'visitor']);
        $data = $blacklist->toArray();
        $data['reason_type_label'] = VisitorBlacklist::REASON_TYPES[$blacklist->reason_type] ?? $blacklist->reason_type;
        $data['duration_type_label'] = ucfirst((string) $blacklist->duration_type);
        $data['status_label'] = ucfirst((string) $blacklist->status);
        $data['added_by_name'] = $blacklist->addedBy?->name_en ?: $blacklist->addedBy?->name_bn;
        $data['removed_by_name'] = $blacklist->removedBy?->name_en ?: $blacklist->removedBy?->name_bn;
        $data['visitor_name'] = $blacklist->visitor?->name_en;
        $data['is_expired'] = $blacklist->status === 'active'
            && $blacklist->duration_type === 'temporary'
            && $blacklist->expires_at
            && $blacklist->expires_at->isPast();

        return $data;
    }

    public function listBlacklists(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $this->expireTemporary($tenantId);
        $query = VisitorBlacklist::with(['addedBy', 'removedBy', 'visitor'])->where('tenant_id', $tenantId);
        foreach (['status', 'reason_type', 'duration_type', 'visitor_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('name', 'ilike', $like)
                    ->orWhere('mobile', 'ilike', $like)
                    ->orWhere('id_number', 'ilike', $like);
            });
        }
        if (! empty($filters['from'])) {
            $query->whereDate('blacklist_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('blacklist_date', '<=', $filters['to']);
        }

        return $query->orderByDesc('blacklist_date')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (VisitorBlacklist $blacklist) => $this->payload($blacklist));
    }

    public function findBlacklist(string $tenantId, string $id): VisitorBlacklist
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $blacklist = VisitorBlacklist::with(['addedBy', 'removedBy', 'visitor', 'histories'])
            ->where('tenant_id', $tenantId)
            ->find($id);
        if (! $blacklist) {
            abort(404);
        }
        if ($blacklist->status === 'active'
            && $blacklist->duration_type === 'temporary'
            && $blacklist->expires_at
            && $blacklist->expires_at->isPast()) {
            $this->expireRow($blacklist);
            $blacklist->refresh()->load(['addedBy', 'removedBy', 'visitor', 'histories']);
        }

        return $blacklist;
    }

    public function addBlacklist(string $tenantId, array $data, User $actor): array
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
        } elseif (! empty($data['id_number']) || ! empty($data['mobile'])) {
            $visitor = Visitor::where('tenant_id', $tenantId)
                ->where(function ($query) use ($data) {
                    if (! empty($data['id_number'])) {
                        $query->orWhereRaw('LOWER(id_number) = ?', [strtolower(trim((string) $data['id_number']))]);
                    }
                    if (! empty($data['mobile'])) {
                        $query->orWhere('mobile', $data['mobile']);
                    }
                })
                ->first();
        }

        $name = trim((string) ($data['name'] ?? $visitor?->name_en ?? $visitor?->name_bn ?? ''));
        if ($name === '') {
            $this->fail('name', 'Blacklist name is required.');
        }
        $durationType = $data['duration_type'] ?? 'permanent';
        $expiresAt = null;
        if ($durationType === 'temporary') {
            if (empty($data['expires_at'])) {
                $this->fail('expires_at', 'Expiry date is required for temporary blacklist.');
            }
            $expiresAt = Carbon::parse($data['expires_at']);
            if ($expiresAt->isPast()) {
                $this->fail('expires_at', 'Expiry date must be in the future.');
            }
        }

        $blacklist = VisitorBlacklist::create([
            'tenant_id' => $tenantId,
            'visitor_id' => $visitor?->id,
            'name' => $name,
            'mobile' => $data['mobile'] ?? $visitor?->mobile,
            'id_type' => $data['id_type'] ?? $visitor?->id_type,
            'id_number' => $data['id_number'] ?? $visitor?->id_number,
            'photo_url' => $data['photo_url'] ?? $visitor?->photo_url,
            'reason_type' => $data['reason_type'],
            'reason' => $data['reason'] ?? null,
            'blacklist_date' => ! empty($data['blacklist_date']) ? Carbon::parse($data['blacklist_date'])->toDateString() : now()->toDateString(),
            'added_by' => $actor->id,
            'duration_type' => $durationType,
            'expires_at' => $expiresAt,
            'status' => 'active',
            'notes' => $data['notes'] ?? null,
        ]);

        VisitorBlacklistHistory::create([
            'tenant_id' => $tenantId,
            'blacklist_id' => $blacklist->id,
            'visitor_id' => $blacklist->visitor_id,
            'action' => 'created',
            'reason' => $blacklist->reason,
            'notes' => 'Blacklist added ('.$durationType.').',
            'actor_id' => $actor->id,
        ]);

        return $this->payload($blacklist->fresh(['addedBy', 'removedBy', 'visitor']));
    }

    public function removeBlacklist(string $tenantId, string $id, array $data, User $actor): array
    {
        $blacklist = $this->findBlacklist($tenantId, $id);
        if ($blacklist->status !== 'active') {
            $this->fail('status', 'Only an active blacklist entry can be removed.');
        }
        $reason = trim((string) ($data['removal_reason'] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('removal_reason', 'Removal reason is required.');
        }
        $blacklist->update([
            'status' => 'removed',
            'removed_by' => $actor->id,
            'removed_at' => now(),
            'removal_reason' => $reason,
        ]);
        VisitorBlacklistHistory::create([
            'tenant_id' => $tenantId,
            'blacklist_id' => $blacklist->id,
            'visitor_id' => $blacklist->visitor_id,
            'action' => 'removed',
            'reason' => $reason,
            'notes' => $data['notes'] ?? null,
            'actor_id' => $actor->id,
        ]);

        return $this->payload($blacklist->fresh(['addedBy', 'removedBy', 'visitor']));
    }

    public function histories(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = VisitorBlacklistHistory::where('tenant_id', $tenantId);
        if (! empty($filters['blacklist_id'])) {
            $query->where('blacklist_id', $filters['blacklist_id']);
        }
        if (! empty($filters['visitor_id'])) {
            $query->where('visitor_id', $filters['visitor_id']);
        }
        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }

        return $query->orderByDesc('created_at')->paginate($perPage);
    }

    public function expireTemporary(?string $tenantId = null): int
    {
        $query = VisitorBlacklist::where('status', 'active')
            ->where('duration_type', 'temporary')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }
        $rows = $query->get();
        foreach ($rows as $blacklist) {
            $this->expireRow($blacklist);
        }

        return $rows->count();
    }

    protected function expireRow(VisitorBlacklist $blacklist): void
    {
        $blacklist->update(['status' => 'expired']);
        VisitorBlacklistHistory::create([
            'tenant_id' => $blacklist->tenant_id,
            'blacklist_id' => $blacklist->id,
            'visitor_id' => $blacklist->visitor_id,
            'action' => 'expired',
            'reason' => 'Temporary blacklist expired automatically.',
            'notes' => 'Expired at '.now()->format('d M Y, h:i A'),
            'actor_id' => null,
        ]);
    }

    public function findActiveMatch(string $tenantId, ?string $idNumber, ?string $mobile, ?string $name): ?VisitorBlacklist
    {
        $idNumber = trim((string) $idNumber);
        $mobile = trim((string) $mobile);
        $name = trim((string) $name);
        if ($idNumber === '' && $mobile === '' && $name === '') {
            return null;
        }

        return VisitorBlacklist::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->where(function ($query) use ($idNumber, $mobile, $name) {
                if ($idNumber !== '') {
                    $query->orWhereRaw('LOWER(id_number) = ?', [strtolower($idNumber)]);
                }
                if ($mobile !== '') {
                    $query->orWhere('mobile', $mobile);
                }
                if ($name !== '') {
                    $query->orWhereRaw('LOWER(name) = ?', [strtolower($name)]);
                }
            })
            ->orderBy('created_at')
            ->first();
    }

    public function handleBlacklistArrival(
        string $tenantId,
        VisitorBlacklist $blacklist,
        ?Visitor $visitor = null,
        ?VisitorVisit $visit = null,
        ?string $gateId = null,
        ?User $actor = null,
        string $source = 'gate',
        ?string $gateName = null
    ): array {
        $setting = $this->visitorSettingsRow($tenantId);
        $tenant = Tenant::find($tenantId);
        $instructions = $setting->blacklist_instructions
            ?: 'Visitor entry automatically denied. Contact security staff and follow school security protocol. Do not allow entry.';
        $contactPhone = $setting->contact_phone ?: ($tenant?->phone_primary ?: '');
        $reasonLabel = VisitorBlacklist::REASON_TYPES[$blacklist->reason_type] ?? $blacklist->reason_type;

        if ($visit) {
            $visit->update([
                'status' => 'denied',
                'verification_result' => 'blacklisted',
                'security_decision' => 'denied',
                'decided_by' => $actor?->id,
                'decided_at' => now(),
                'decision_notes' => 'Entry automatically denied: blacklisted visitor ('.$reasonLabel.').',
            ]);
        }

        $description = 'Blacklisted person detected at '.$source.'. Reason: '.$reasonLabel
            .($blacklist->reason ? ' - '.$blacklist->reason : '')
            .'. Instructions: '.$instructions;

        $incident = VisitorIncident::create([
            'tenant_id' => $tenantId,
            'visitor_id' => $visitor?->id ?? $blacklist->visitor_id,
            'visit_id' => $visit?->id,
            'blacklist_id' => $blacklist->id,
            'incident_type' => 'blacklist_arrival',
            'title' => 'Blacklisted person attempted entry: '.$blacklist->name,
            'description' => $description,
            'occurred_at' => now(),
            'gate_id' => $gateId ?: $visit?->entry_gate_id,
            'status' => 'open',
            'created_by' => $actor?->id,
        ]);

        $recipients = array_values(array_unique(array_merge(
            $this->securityStaffUserIds($tenantId),
            $this->visitorAdminUserIds($tenantId)
        )));
        $variables = [
            'visitor_name' => $blacklist->name,
            'visitor_name_bn' => $visitor?->name_bn ?? '',
            'visitor_mobile' => $blacklist->mobile ?? '',
            'visitor_photo_url' => $blacklist->photo_url ?? '',
            'token_number' => $visit?->token_number ?? '',
            'badge_number' => $visit?->badge_number ?? '',
            'host_name' => $visit?->host_name ?? '',
            'gate_name' => $gateName ?? '',
            'reason' => $blacklist->reason ?? '',
            'reason_label' => $reasonLabel,
            'reason_type' => $reasonLabel,
            'instructions' => $instructions,
            'contact_phone' => $contactPhone,
            'staff_phone' => $contactPhone,
            'school_name' => $tenant?->name_en ?: ($tenant?->name_bn ?: ''),
            'time' => now()->format('h:i A'),
            'date' => now()->format('d M Y'),
            'message' => 'Blacklisted person '.$blacklist->name.' detected. Reason: '.$reasonLabel.'. Entry denied. '.$instructions,
        ];
        $alerted = 0;
        if ($recipients) {
            $result = $this->engine->trigger($tenantId, 'security.visitor.blacklisted_alert', $variables, ['user_ids' => $recipients]);
            $alerted = (int) ($result['queued'] ?? 0);
        }

        return [
            'blacklist' => $this->payload($blacklist),
            'visit' => $visit ? $this->visitPayload($visit->fresh()) : null,
            'incident' => $this->incidentPayload($incident->fresh(['visitor', 'visit', 'blacklist'])),
            'alerted' => $alerted,
            'instructions' => $instructions,
            'contact_phone' => $contactPhone,
        ];
    }

    public function incidentPayload(VisitorIncident $incident): array
    {
        $incident->loadMissing(['visitor', 'visit', 'blacklist']);
        $data = $incident->toArray();
        $data['incident_type_label'] = VisitorIncident::TYPES[$incident->incident_type] ?? $incident->incident_type;
        $data['status_label'] = ucfirst((string) $incident->status);
        $data['visitor_name'] = $incident->visit?->visitor_name ?? $incident->visitor?->name_en;
        $data['token_number'] = $incident->visit?->token_number;
        $data['blacklist_reason'] = $incident->blacklist?->reason;
        $data['blacklist_reason_type'] = $incident->blacklist?->reason_type;
        $data['blacklist_photo_url'] = $incident->blacklist?->photo_url;

        return $data;
    }

    public function listIncidents(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = VisitorIncident::with(['visitor', 'visit', 'blacklist'])->where('tenant_id', $tenantId);
        foreach (['incident_type', 'status', 'visitor_id', 'visit_id', 'blacklist_id', 'gate_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['from'])) {
            $query->whereDate('occurred_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('occurred_at', '<=', $filters['to']);
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('title', 'ilike', $like)->orWhere('description', 'ilike', $like);
            });
        }

        return $query->orderByDesc('occurred_at')
            ->paginate($perPage)
            ->through(fn (VisitorIncident $incident) => $this->incidentPayload($incident));
    }

    public function findIncident(string $tenantId, string $id): VisitorIncident
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $incident = VisitorIncident::with(['visitor', 'visit', 'blacklist'])->where('tenant_id', $tenantId)->find($id);
        if (! $incident) {
            abort(404);
        }

        return $incident;
    }

    public function updateIncident(string $tenantId, string $id, array $data, User $actor): array
    {
        $incident = $this->findIncident($tenantId, $id);
        $payload = [];
        if (array_key_exists('status', $data)) {
            $payload['status'] = $data['status'];
            if (in_array($data['status'], ['resolved', 'closed'], true)) {
                $payload['handled_by'] = $actor->id;
            }
        }
        if (array_key_exists('notes', $data)) {
            $payload['notes'] = $data['notes'];
        }
        $incident->update($payload);

        return $this->incidentPayload($incident->fresh(['visitor', 'visit', 'blacklist']));
    }

    public function exportBlacklists(string $tenantId, array $filters = []): array
    {
        $this->expireTemporary($tenantId);
        $query = VisitorBlacklist::with(['addedBy', 'removedBy', 'visitor'])->where('tenant_id', $tenantId);
        foreach (['status', 'reason_type', 'duration_type'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('name', 'ilike', $like)
                    ->orWhere('mobile', 'ilike', $like)
                    ->orWhere('id_number', 'ilike', $like);
            });
        }
        if (! empty($filters['from'])) {
            $query->whereDate('blacklist_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('blacklist_date', '<=', $filters['to']);
        }
        $rows = $query->orderByDesc('blacklist_date')->get();
        $headers = [
            'Name', 'Mobile', 'ID Type', 'ID Number', 'Reason Type', 'Reason', 'Blacklist Date',
            'Duration', 'Expires At', 'Status', 'Added By', 'Removed By', 'Removed At', 'Removal Reason',
            'Photo URL',
        ];
        $exportRows = $rows->map(function (VisitorBlacklist $b) {
            return [
                $b->name,
                $b->mobile,
                $b->id_type ? (Visitor::ID_TYPES[$b->id_type] ?? $b->id_type) : null,
                $b->id_number,
                VisitorBlacklist::REASON_TYPES[$b->reason_type] ?? $b->reason_type,
                $b->reason,
                $b->blacklist_date?->format('Y-m-d'),
                $b->duration_type,
                $b->expires_at?->format('Y-m-d H:i'),
                $b->status,
                $b->addedBy?->name_en ?: $b->addedBy?->name_bn,
                $b->removedBy?->name_en ?: $b->removedBy?->name_bn,
                $b->removed_at?->format('Y-m-d H:i'),
                $b->removal_reason,
                $b->photo_url,
            ];
        })->all();
        $tenant = Tenant::find($tenantId);

        return [
            'headers' => $headers,
            'rows' => $exportRows,
            'total' => count($exportRows),
            'csv' => $this->rowsToCsv($headers, $exportRows),
            'print_html' => $this->rowsToHtml('Visitor Blacklist Export', $tenant?->name_en ?? 'School', $headers, $exportRows),
            'filename' => 'visitor-blacklist-'.now()->format('Ymd-His'),
        ];
    }

    protected function rowsToCsv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($value) => $value ?? '', $row));
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return (string) $csv;
    }

    protected function rowsToHtml(string $title, string $schoolName, array $headers, array $rows): string
    {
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

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.e($title).'</title>'
            .'<style>body{font-family:Arial,sans-serif;font-size:11px;color:#111827;}table{width:100%;border-collapse:collapse;}th,td{border:1px solid #cbd5e1;padding:5px;text-align:left;}th{background:#f1f5f9;}</style>'
            .'</head><body><h1>'.e($schoolName).'</h1><h2>'.e($title).'</h2>'
            .'<p>Generated: '.e(now()->format('d M Y, h:i A')).' | Total: '.count($rows).'</p>'
            .'<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table></body></html>';
    }
}
