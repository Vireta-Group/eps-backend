<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\Visitor;
use App\Models\VisitorBlacklist;
use App\Models\VisitorIncident;
use App\Services\Security\VisitorBlacklistService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'Visitor blacklist management: add permanent/temporary blacklist entries with reason and photo, blacklist history/removal, automatic expiry, security-staff export, blacklist arrival alert/auto-deny/incident logging and incident registry.', weight: 116)]
class VisitorBlacklistController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected VisitorBlacklistService $blacklists
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view visitor blacklists.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(VisitorBlacklist::STATUSES)],
            'reason_type' => ['nullable', Rule::in(array_keys(VisitorBlacklist::REASON_TYPES))],
            'duration_type' => ['nullable', Rule::in(VisitorBlacklist::DURATION_TYPES)],
            'visitor_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->blacklists->listBlacklists($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to blacklist visitors.', 403);
        }

        $validated = $request->validate([
            'visitor_id' => ['nullable', 'uuid'],
            'name' => ['required_without:visitor_id', 'nullable', 'string', 'max:150'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'id_type' => ['nullable', Rule::in(array_keys(Visitor::ID_TYPES))],
            'id_number' => ['nullable', 'string', 'max:100'],
            'photo_url' => ['nullable', 'string', 'max:500'],
            'reason_type' => ['required', Rule::in(array_keys(VisitorBlacklist::REASON_TYPES))],
            'reason' => ['nullable', 'string'],
            'blacklist_date' => ['nullable', 'date'],
            'duration_type' => ['nullable', Rule::in(VisitorBlacklist::DURATION_TYPES)],
            'expires_at' => ['nullable', 'date', 'required_if:duration_type,temporary'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->blacklists->addBlacklist($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visitor blacklisted.',
        ], 201);
    }

    public function show(Request $request, string $blacklist): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view visitor blacklists.', 403);
        }

        $row = $this->blacklists->findBlacklist($request->user()->tenant_id, $blacklist);
        $data = $this->blacklists->payload($row);
        $data['histories'] = $row->histories()->orderByDesc('created_at')->get()->toArray();

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function remove(Request $request, string $blacklist): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to remove visitor blacklist entries.', 403);
        }

        $validated = $request->validate([
            'removal_reason' => ['required', 'string', 'max:1000'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->blacklists->removeBlacklist($request->user()->tenant_id, $blacklist, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Blacklist entry removed.',
        ]);
    }

    public function histories(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view blacklist history.', 403);
        }

        $validated = $request->validate([
            'blacklist_id' => ['nullable', 'uuid'],
            'visitor_id' => ['nullable', 'uuid'],
            'action' => ['nullable', Rule::in(['created', 'removed', 'expired'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->blacklists->histories($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function export(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to export visitor blacklists.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(VisitorBlacklist::STATUSES)],
            'reason_type' => ['nullable', Rule::in(array_keys(VisitorBlacklist::REASON_TYPES))],
            'duration_type' => ['nullable', Rule::in(VisitorBlacklist::DURATION_TYPES)],
            'search' => ['nullable', 'string', 'max:150'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'format' => ['nullable', Rule::in(['excel', 'csv', 'pdf'])],
        ]);
        $format = $validated['format'] ?? 'excel';
        $data = $this->blacklists->exportBlacklists($request->user()->tenant_id, $validated);
        $data['format'] = $format;

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function incidentsIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view visitor incidents.', 403);
        }

        $validated = $request->validate([
            'incident_type' => ['nullable', Rule::in(array_keys(VisitorIncident::TYPES))],
            'status' => ['nullable', Rule::in(VisitorIncident::STATUSES)],
            'visitor_id' => ['nullable', 'uuid'],
            'visit_id' => ['nullable', 'uuid'],
            'blacklist_id' => ['nullable', 'uuid'],
            'gate_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->blacklists->listIncidents($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function incidentsShow(Request $request, string $incident): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view visitor incidents.', 403);
        }

        $row = $this->blacklists->findIncident($request->user()->tenant_id, $incident);

        return response()->json([
            'status' => 'success',
            'data' => $this->blacklists->incidentPayload($row),
        ]);
    }

    public function incidentsUpdate(Request $request, string $incident): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to update visitor incidents.', 403);
        }

        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(VisitorIncident::STATUSES)],
            'notes' => ['nullable', 'string'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->blacklists->updateIncident($request->user()->tenant_id, $incident, $validated, $request->user()),
            'message' => 'Visitor incident updated.',
        ]);
    }
}
