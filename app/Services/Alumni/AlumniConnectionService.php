<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniConnection;
use App\Models\AlumniPortalNotification;
use App\Models\Tenant;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class AlumniConnectionService
{
    use AlumniHelpers;

    public function __construct(
        protected AlumniPrivacyService $privacy,
        protected AlumniDirectoryService $directory
    ) {
    }

    public function meta(AlumniAccount $account): array
    {
        $alumniId = $account->alumni_id;
        $base = AlumniConnection::where('tenant_id', $account->tenant_id);

        $accepted = (clone $base)->where('status', AlumniConnection::STATUS_ACCEPTED)
            ->where(function ($q) use ($alumniId) {
                $q->where('requester_alumni_id', $alumniId)->orWhere('addressee_alumni_id', $alumniId);
            })->count();
        $pendingReceived = (clone $base)->where('status', AlumniConnection::STATUS_PENDING)
            ->where('addressee_alumni_id', $alumniId)->count();
        $pendingSent = (clone $base)->where('status', AlumniConnection::STATUS_PENDING)
            ->where('requester_alumni_id', $alumniId)->count();

        return [
            'feature' => 'Alumni Connection System',
            'statuses' => $this->keyOptions(AlumniConnection::STATUSES),
            'stats' => [
                'connections' => $accepted,
                'pending_received' => $pendingReceived,
                'pending_sent' => $pendingSent,
            ],
            'actions' => [
                'send_request' => true,
                'accept' => true,
                'ignore' => true,
                'cancel' => true,
                'remove' => true,
                'view_mutual_connections' => true,
            ],
            'privacy_note' => 'Connected alumni can view extended profile details. Field-level private settings are always respected.',
        ];
    }

    public function index(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $alumniId = $viewer->id;

        $rows = AlumniConnection::where('tenant_id', $account->tenant_id)
            ->where('status', AlumniConnection::STATUS_ACCEPTED)
            ->where(function ($q) use ($alumniId) {
                $q->where('requester_alumni_id', $alumniId)->orWhere('addressee_alumni_id', $alumniId);
            })
            ->orderByDesc('responded_at')
            ->orderByDesc('updated_at')
            ->get();

        $otherIds = [];
        foreach ($rows as $row) {
            $otherIds[] = $row->requester_alumni_id === $alumniId ? $row->addressee_alumni_id : $row->requester_alumni_id;
        }
        $otherIds = array_values(array_unique($otherIds));

        $alumniQuery = Alumni::where('tenant_id', $account->tenant_id)
            ->whereIn('id', $otherIds)
            ->where('status', '!=', Alumni::STATUS_DECEASED)
            ->with(['batch:id,name,graduation_year', 'professionalProfile', 'locations']);

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $alumniQuery->where(function ($q) use ($search) {
                $q->where('full_name_en', 'ilike', "%{$search}%")
                    ->orWhere('full_name_bn', 'ilike', "%{$search}%")
                    ->orWhere('alumni_id', 'ilike', "%{$search}%")
                    ->orWhereHas('professionalProfile', function ($pq) use ($search) {
                        $pq->where('current_organization', 'ilike', "%{$search}%")
                            ->orWhere('current_designation', 'ilike', "%{$search}%");
                    });
            });
        }
        if (! empty($filters['batch_id'])) {
            $alumniQuery->where('batch_id', $filters['batch_id']);
        }
        if (! empty($filters['graduation_year'])) {
            $alumniQuery->where('graduation_year', (int) $filters['graduation_year']);
        }

        $matched = $alumniQuery->get()->keyBy('id');
        $rows = $rows->filter(function (AlumniConnection $row) use ($alumniId, $matched) {
            $other = $row->requester_alumni_id === $alumniId ? $row->addressee_alumni_id : $row->requester_alumni_id;

            return $matched->has($other);
        })->values();

        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = $rows->count();
        $slice = $rows->forPage($page, $perPage)->values();
        $maps = $this->privacy->privacyMapsFor($slice->map(function (AlumniConnection $row) use ($alumniId, $matched) {
            $other = $row->requester_alumni_id === $alumniId ? $row->addressee_alumni_id : $row->requester_alumni_id;

            return $matched->get($other);
        })->filter()->values());

        $items = $slice->map(function (AlumniConnection $row) use ($viewer, $matched, $alumniId, $maps) {
            $otherId = $row->requester_alumni_id === $alumniId ? $row->addressee_alumni_id : $row->requester_alumni_id;
            $other = $matched->get($otherId);

            return $this->connectionPayload($row, $other, $viewer, $maps[$otherId] ?? null);
        })->values()->all();

        return new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => request()?->url(),
            'query' => request()?->query(),
        ]);
    }

    public function pendingReceived(AlumniAccount $account, int $perPage = 25): LengthAwarePaginator
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $paginator = AlumniConnection::where('tenant_id', $account->tenant_id)
            ->where('status', AlumniConnection::STATUS_PENDING)
            ->where('addressee_alumni_id', $viewer->id)
            ->with(['requester.batch:id,name,graduation_year', 'requester.professionalProfile'])
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $requesters = $paginator->getCollection()->map(fn (AlumniConnection $row) => $row->requester)->filter()->values();
        $maps = $this->privacy->privacyMapsFor($requesters);

        return $paginator->through(function (AlumniConnection $row) use ($viewer, $maps) {
            $requester = $row->requester;

            return $this->requestPayload($row, $requester, $viewer, $maps[$row->requester_alumni_id] ?? null, 'received');
        });
    }

    public function pendingSent(AlumniAccount $account, int $perPage = 25): LengthAwarePaginator
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $paginator = AlumniConnection::where('tenant_id', $account->tenant_id)
            ->where('status', AlumniConnection::STATUS_PENDING)
            ->where('requester_alumni_id', $viewer->id)
            ->with(['addressee.batch:id,name,graduation_year', 'addressee.professionalProfile'])
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $addressees = $paginator->getCollection()->map(fn (AlumniConnection $row) => $row->addressee)->filter()->values();
        $maps = $this->privacy->privacyMapsFor($addressees);

        return $paginator->through(function (AlumniConnection $row) use ($viewer, $maps) {
            $addressee = $row->addressee;

            return $this->requestPayload($row, $addressee, $viewer, $maps[$row->addressee_alumni_id] ?? null, 'sent');
        });
    }

    public function status(AlumniAccount $account, string $targetAlumniId): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $target = $this->findAlumni($account->tenant_id, $targetAlumniId);
        $info = $this->directory->connectionInfo($viewer, $target->id);
        $mutual = $this->directory->mutualConnections($viewer, $target->id, 10);

        return [
            'alumni_id' => $target->id,
            'connection_status' => $info['status'],
            'connection_id' => $info['connection_id'],
            'direction' => $info['direction'],
            'can_connect' => $info['status'] === 'none',
            'can_accept' => $info['status'] === 'pending_received',
            'is_connected' => $info['status'] === 'connected',
            'mutual_connections' => $mutual,
        ];
    }

    public function request(AlumniAccount $account, array $data): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $targetId = (string) ($data['alumni_id'] ?? $data['target_alumni_id'] ?? $data['addressee_alumni_id'] ?? '');
        if ($targetId === '') {
            $this->fail('Alumni ID is required.', 'alumni_id');
        }
        $target = $this->findAlumni($account->tenant_id, $targetId);
        if ($target->id === $viewer->id) {
            $this->fail('You cannot send a connection request to yourself.', 'alumni_id');
        }
        if ($target->status === Alumni::STATUS_DECEASED) {
            $this->fail('A connection request cannot be sent to this alumni.', 'alumni_id');
        }

        $existingRows = AlumniConnection::where('tenant_id', $account->tenant_id)
            ->where(function ($q) use ($viewer, $target) {
                $q->where(function ($inner) use ($viewer, $target) {
                    $inner->where('requester_alumni_id', $viewer->id)->where('addressee_alumni_id', $target->id);
                })->orWhere(function ($inner) use ($viewer, $target) {
                    $inner->where('requester_alumni_id', $target->id)->where('addressee_alumni_id', $viewer->id);
                });
            })
            ->orderByDesc('updated_at')
            ->get();

        foreach ($existingRows as $row) {
            if ($row->status === AlumniConnection::STATUS_ACCEPTED) {
                $this->fail('You are already connected with this alumni.', 'alumni_id');
            }
            if ($row->status === AlumniConnection::STATUS_PENDING) {
                if ($row->requester_alumni_id === $target->id) {
                    $this->fail('This alumni has already sent you a connection request. Accept it from your pending requests.', 'alumni_id');
                }
                $this->fail('A connection request is already pending with this alumni.', 'alumni_id');
            }
        }

        $message = isset($data['message']) && trim((string) $data['message']) !== '' ? trim((string) $data['message']) : null;
        $forward = AlumniConnection::where('tenant_id', $account->tenant_id)
            ->where('requester_alumni_id', $viewer->id)
            ->where('addressee_alumni_id', $target->id)
            ->first();

        $old = $forward ? ['status' => $forward->status, 'message' => $forward->message] : null;
        if ($forward) {
            $forward->forceFill([
                'status' => AlumniConnection::STATUS_PENDING,
                'message' => $message,
                'responded_at' => null,
            ])->save();
            $connection = $forward->fresh();
        } else {
            $connection = AlumniConnection::create([
                'tenant_id' => $account->tenant_id,
                'requester_alumni_id' => $viewer->id,
                'addressee_alumni_id' => $target->id,
                'status' => AlumniConnection::STATUS_PENDING,
                'message' => $message,
            ]);
        }

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_connection_requested', 'alumni_connection', $connection->id, $old, [
            'requester_alumni_id' => $viewer->id,
            'addressee_alumni_id' => $target->id,
            'status' => AlumniConnection::STATUS_PENDING,
            'message' => $message,
        ]);

        $targetAccount = AlumniAccount::where('tenant_id', $account->tenant_id)
            ->where('alumni_id', $target->id)
            ->first();
        $this->notifyPortal(
            $targetAccount,
            'New Connection Request',
            $viewer->full_name_en.' sent you a connection request.',
            AlumniPortalNotification::TYPE_CONNECTION,
            'alumni.connection_request',
            [
                'connection_id' => $connection->id,
                'requester_alumni_id' => $viewer->id,
                'requester_name' => $viewer->full_name_en,
                'connection_message' => $message,
            ],
            '/alumni/portal/connections/pending',
            'alumni_connection',
            $connection->id
        );

        if ($targetAccount && filled($targetAccount->email)) {
            $tenant = Tenant::find($account->tenant_id);
            $baseUrl = rtrim((string) config('app.url'), '/');
            $this->sendAlumniNotification($account->tenant_id, 'alumni.connection_request', 'email', [
                'alumni_name' => $target->full_name_en,
                'alumni_id' => $target->alumni_id,
                'requester_name' => $viewer->full_name_en,
                'connection_message' => (string) ($message ?? ''),
                'profile_url' => $baseUrl.'/alumni/portal/connections/pending',
                'message' => $viewer->full_name_en.' sent you a connection request on the alumni portal.',
                'school_name' => $tenant?->name ?: config('app.name'),
                'date' => now()->toDateString(),
            ], (string) $targetAccount->email);
        }

        return [
            'connection' => $this->connectionPayload($connection, $target, $viewer, $this->privacy->privacyMap($target)),
            'status' => $connection->status,
            'message' => 'Connection request sent successfully.',
        ];
    }

    public function accept(AlumniAccount $account, string $connectionId, array $data = []): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $connection = $this->findConnection($account->tenant_id, $connectionId);
        if ($connection->addressee_alumni_id !== $viewer->id) {
            $this->fail('Only the recipient can accept this connection request.', 'connection');
        }
        if ($connection->status !== AlumniConnection::STATUS_PENDING) {
            $this->fail('This connection request is no longer pending.', 'status');
        }

        $old = ['status' => $connection->status];
        $connection->forceFill([
            'status' => AlumniConnection::STATUS_ACCEPTED,
            'responded_at' => now(),
        ])->save();

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_connection_accepted', 'alumni_connection', $connection->id, $old, [
            'status' => AlumniConnection::STATUS_ACCEPTED,
        ]);

        $requester = Alumni::where('tenant_id', $account->tenant_id)->find($connection->requester_alumni_id);
        $requesterAccount = $requester ? AlumniAccount::where('tenant_id', $account->tenant_id)->where('alumni_id', $requester->id)->first() : null;
        $this->notifyPortal(
            $requesterAccount,
            'Connection Request Accepted',
            $viewer->full_name_en.' accepted your connection request.',
            AlumniPortalNotification::TYPE_CONNECTION,
            'alumni.connection_accepted',
            [
                'connection_id' => $connection->id,
                'alumni_id' => $viewer->id,
                'accepter_name' => $viewer->full_name_en,
            ],
            '/alumni/portal/connections',
            'alumni_connection',
            $connection->id
        );

        if ($requester && $requesterAccount && filled($requesterAccount->email)) {
            $tenant = Tenant::find($account->tenant_id);
            $baseUrl = rtrim((string) config('app.url'), '/');
            $this->sendAlumniNotification($account->tenant_id, 'alumni.connection_accepted', 'email', [
                'alumni_name' => $requester->full_name_en,
                'alumni_id' => $requester->alumni_id,
                'requester_name' => $viewer->full_name_en,
                'profile_url' => $baseUrl.'/alumni/portal/connections',
                'message' => $viewer->full_name_en.' accepted your connection request. You can now view their extended profile and message them.',
                'school_name' => $tenant?->name ?: config('app.name'),
                'date' => now()->toDateString(),
            ], (string) $requesterAccount->email);
        }

        return [
            'connection' => $this->connectionPayload($connection->fresh(), $requester, $viewer, $requester ? $this->privacy->privacyMap($requester) : []),
            'status' => $connection->status,
            'message' => 'Connection request accepted.',
        ];
    }

    public function ignore(AlumniAccount $account, string $connectionId): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $connection = $this->findConnection($account->tenant_id, $connectionId);
        if ($connection->addressee_alumni_id !== $viewer->id) {
            $this->fail('Only the recipient can ignore this connection request.', 'connection');
        }
        if ($connection->status !== AlumniConnection::STATUS_PENDING) {
            $this->fail('This connection request is no longer pending.', 'status');
        }

        $connection->forceFill([
            'status' => AlumniConnection::STATUS_IGNORED,
            'responded_at' => now(),
        ])->save();

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_connection_ignored', 'alumni_connection', $connection->id, [
            'status' => AlumniConnection::STATUS_PENDING,
        ], [
            'status' => AlumniConnection::STATUS_IGNORED,
        ]);

        return [
            'connection_id' => $connection->id,
            'status' => $connection->status,
            'message' => 'Connection request ignored.',
        ];
    }

    public function cancel(AlumniAccount $account, string $connectionId): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $connection = $this->findConnection($account->tenant_id, $connectionId);
        if ($connection->requester_alumni_id !== $viewer->id) {
            $this->fail('Only the sender can cancel this connection request.', 'connection');
        }
        if ($connection->status !== AlumniConnection::STATUS_PENDING) {
            $this->fail('This connection request is no longer pending.', 'status');
        }

        $connection->forceFill([
            'status' => AlumniConnection::STATUS_CANCELLED,
            'responded_at' => now(),
        ])->save();

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_connection_cancelled', 'alumni_connection', $connection->id, [
            'status' => AlumniConnection::STATUS_PENDING,
        ], [
            'status' => AlumniConnection::STATUS_CANCELLED,
        ]);

        return [
            'connection_id' => $connection->id,
            'status' => $connection->status,
            'message' => 'Connection request cancelled.',
        ];
    }

    public function remove(AlumniAccount $account, string $connectionId): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $connection = $this->findConnection($account->tenant_id, $connectionId);
        if (! in_array($viewer->id, [$connection->requester_alumni_id, $connection->addressee_alumni_id], true)) {
            $this->fail('You are not a participant of this connection.', 'connection');
        }
        if ($connection->status !== AlumniConnection::STATUS_ACCEPTED) {
            $this->fail('Only an accepted connection can be removed.', 'status');
        }

        $connection->forceFill([
            'status' => AlumniConnection::STATUS_REMOVED,
            'responded_at' => now(),
        ])->save();

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_connection_removed', 'alumni_connection', $connection->id, [
            'status' => AlumniConnection::STATUS_ACCEPTED,
        ], [
            'status' => AlumniConnection::STATUS_REMOVED,
        ]);

        return [
            'connection_id' => $connection->id,
            'status' => $connection->status,
            'message' => 'Connection removed.',
        ];
    }

    public function mutual(AlumniAccount $account, string $targetAlumniId): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $target = $this->findAlumni($account->tenant_id, $targetAlumniId);

        return [
            'alumni_id' => $target->id,
            'full_name_en' => $target->full_name_en,
            'mutual_connections' => $this->directory->mutualConnections($viewer, $target->id, 25),
        ];
    }

    protected function findConnection(string $tenantId, string $id): AlumniConnection
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $connection = AlumniConnection::where('tenant_id', $tenantId)->find($id);
        if (! $connection) {
            abort(404);
        }

        return $connection;
    }

    protected function connectionPayload(AlumniConnection $connection, ?Alumni $other, Alumni $viewer, ?array $map): array
    {
        $payload = [
            'connection_id' => $connection->id,
            'status' => $connection->status,
            'status_label' => AlumniConnection::STATUSES[$connection->status] ?? $connection->status,
            'message' => $connection->message,
            'requested_at' => $connection->created_at?->toIso8601String(),
            'connected_at' => $connection->responded_at?->toIso8601String(),
            'alumni' => null,
        ];

        if (! $other) {
            return $payload;
        }

        $map ??= $this->privacy->privacyMap($other);
        $isConnected = $connection->status === AlumniConnection::STATUS_ACCEPTED;
        $can = fn (string $field) => $this->privacy->canViewField($other, $field, $viewer, $isConnected, false, $map);
        $professional = $other->professionalProfile;

        $payload['alumni'] = [
            'id' => $other->id,
            'alumni_code' => $other->alumni_id,
            'full_name_en' => $other->full_name_en,
            'full_name_bn' => $other->full_name_bn,
            'photo_url' => $can('photo') ? $other->photo_url : null,
            'batch' => $other->batch ? [
                'id' => $other->batch->id,
                'name' => $other->batch->name,
                'graduation_year' => $other->batch->graduation_year,
            ] : null,
            'graduation_year' => $other->graduation_year,
            'current_designation' => $can('current_job') ? $professional?->current_designation : null,
            'current_organization' => $can('current_job') ? $professional?->current_organization : null,
            'industry' => $can('current_job') ? $professional?->industry : null,
            'industry_label' => $can('current_job') && $professional?->industry
                ? (\App\Models\AlumniProfessionalProfile::INDUSTRIES[$professional->industry] ?? $professional->industry)
                : null,
            'mentor_available' => $can('current_job') ? (bool) ($professional?->mentor_available ?? false) : false,
            'location' => $can('current_location') ? $this->primaryLocationLabel($other) : null,
        ];

        return $payload;
    }

    protected function requestPayload(AlumniConnection $connection, ?Alumni $other, Alumni $viewer, ?array $map, string $direction): array
    {
        $payload = $this->connectionPayload($connection, $other, $viewer, $map);
        $payload['direction'] = $direction;

        return $payload;
    }

    protected function primaryLocationLabel(Alumni $alumni): ?string
    {
        $location = $alumni->locations->firstWhere('location_type', \App\Models\AlumniLocation::TYPE_RESIDENCE)
            ?? $alumni->locations->firstWhere('is_primary', true)
            ?? $alumni->locations->first();
        if (! $location) {
            $professional = $alumni->professionalProfile;
            if ($professional && ($professional->work_city || $professional->work_country)) {
                return implode(', ', array_filter([$professional->work_city, $professional->work_country]));
            }

            return null;
        }
        $label = implode(', ', array_filter([$location->area, $location->city_district, $location->division_state, $location->country]));

        return $label !== '' ? $label : null;
    }
}
