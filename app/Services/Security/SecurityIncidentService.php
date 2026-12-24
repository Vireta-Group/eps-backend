<?php

namespace App\Services\Security;

use App\Models\CctvCamera;
use App\Models\CctvRecording;
use App\Models\SecurityIncident;
use App\Models\SecurityIncidentEvidence;
use App\Models\SecurityIncidentFollowup;
use App\Models\SecurityIncidentNote;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\CctvHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class SecurityIncidentService
{
    use CctvHelpers;

    public function __construct(
        protected NotificationEngine $engine
    ) {
    }

    protected function assertAllowed(string $field, $value, array $allowed, string $label): void
    {
        if ($value !== null && ! in_array($value, $allowed, true)) {
            $this->fail($field, 'Invalid '.$label.'.');
        }
    }

    // ===== Incident Log =====

    public function listIncidents(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = SecurityIncident::where('tenant_id', $tenantId)
            ->with(['camera', 'reporter', 'investigator']);
        foreach (['status', 'incident_type', 'severity', 'camera_id', 'investigator_id', 'reported_by'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['from'])) {
            $query->where('occurred_at', '>=', Carbon::parse($filters['from']));
        }
        if (! empty($filters['to'])) {
            $query->where('occurred_at', '<=', Carbon::parse($filters['to']));
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('incident_code', 'ilike', $like)
                    ->orWhere('description', 'ilike', $like)
                    ->orWhere('location', 'ilike', $like)
                    ->orWhere('involved_person', 'ilike', $like)
                    ->orWhere('custom_type', 'ilike', $like);
            });
        }

        return $query->orderByDesc('occurred_at')->paginate($perPage)
            ->through(fn (SecurityIncident $incident) => $this->incidentPayload($incident, false));
    }

    public function findIncident(string $tenantId, string $id): SecurityIncident
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $incident = SecurityIncident::where('tenant_id', $tenantId)
            ->with(['camera', 'reporter', 'investigator'])
            ->find($id);
        if (! $incident) {
            abort(404);
        }

        return $incident;
    }

    public function createIncident(string $tenantId, array $data, User $actor): array
    {
        $incidentType = $data['incident_type'] ?? null;
        $this->assertAllowed('incident_type', $incidentType, array_keys(SecurityIncident::TYPES), 'incident type');
        if (! $incidentType) {
            $this->fail('incident_type', 'Incident type is required.');
        }
        $customType = filled($data['custom_type'] ?? null) ? trim((string) $data['custom_type']) : null;
        if ($incidentType === 'custom' && ! $customType) {
            $this->fail('custom_type', 'Custom incident type is required when incident type is custom.');
        }

        $camera = null;
        if (! empty($data['camera_id'])) {
            $camera = $this->findCctvCamera($tenantId, $data['camera_id']);
        }

        $location = trim((string) ($data['location'] ?? ''));
        if ($location === '' && $camera) {
            $location = (string) ($camera->location_details
                ?: (CctvCamera::LOCATION_TYPES[$camera->location_type] ?? $camera->name));
        }
        if ($location === '' && $camera) {
            $location = $camera->name;
        }

        $reportedBy = $actor->id;
        if (! empty($data['reported_by'])) {
            if (! Str::isUuid($data['reported_by']) || ! User::where('tenant_id', $tenantId)->whereKey($data['reported_by'])->exists()) {
                $this->fail('reported_by', 'Reported by user not found.');
            }
            $reportedBy = $data['reported_by'];
        }

        $severity = $data['severity'] ?? 'medium';
        $this->assertAllowed('severity', $severity, SecurityIncident::SEVERITIES, 'severity');
        $status = $data['status'] ?? 'open';
        $this->assertAllowed('status', $status, SecurityIncident::STATUSES, 'status');

        $occurredAt = ! empty($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now();
        $videoStart = ! empty($data['video_clip_start_at']) ? Carbon::parse($data['video_clip_start_at']) : null;
        $videoEnd = ! empty($data['video_clip_end_at']) ? Carbon::parse($data['video_clip_end_at']) : null;
        if ($videoStart && $videoEnd && $videoEnd->lte($videoStart)) {
            $this->fail('video_clip_end_at', 'Video clip end time must be after start time.');
        }

        $now = now();
        $incident = SecurityIncident::create([
            'tenant_id' => $tenantId,
            'incident_code' => $this->nextNumber(SecurityIncident::class, $tenantId, 'incident_code', 'INC-'),
            'occurred_at' => $occurredAt,
            'camera_id' => $camera?->id,
            'location' => $location !== '' ? $location : null,
            'incident_type' => $incidentType,
            'custom_type' => $customType,
            'description' => $data['description'] ?? null,
            'involved_person' => $data['involved_person'] ?? null,
            'reported_by' => $reportedBy,
            'severity' => $severity,
            'video_clip_start_at' => $videoStart,
            'video_clip_end_at' => $videoEnd,
            'photo_evidence_url' => $data['photo_evidence_url'] ?? null,
            'action_taken' => $data['action_taken'] ?? null,
            'status' => $status,
            'investigation_started_at' => in_array($status, ['under_investigation', 'resolved', 'closed'], true) ? $now : null,
            'resolved_at' => in_array($status, ['resolved', 'closed'], true) ? $now : null,
            'closed_at' => $status === 'closed' ? $now : null,
            'resolution_notes' => $data['resolution_notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->incidentPayload($incident->fresh(), true);
    }

    public function updateIncident(string $tenantId, string $id, array $data, User $actor): array
    {
        $incident = $this->findIncident($tenantId, $id);
        $payload = [];

        foreach (['location', 'description', 'involved_person', 'photo_evidence_url', 'action_taken', 'resolution_notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        if (array_key_exists('camera_id', $data)) {
            $payload['camera_id'] = ! empty($data['camera_id']) ? $this->findCctvCamera($tenantId, $data['camera_id'])->id : null;
        }
        if (array_key_exists('occurred_at', $data) && ! empty($data['occurred_at'])) {
            $payload['occurred_at'] = Carbon::parse($data['occurred_at']);
        }
        if (array_key_exists('incident_type', $data)) {
            $this->assertAllowed('incident_type', $data['incident_type'], array_keys(SecurityIncident::TYPES), 'incident type');
            $payload['incident_type'] = $data['incident_type'];
        }
        $finalType = $payload['incident_type'] ?? $incident->incident_type;
        if (array_key_exists('custom_type', $data)) {
            $payload['custom_type'] = filled($data['custom_type']) ? trim((string) $data['custom_type']) : null;
        }
        $finalCustomType = array_key_exists('custom_type', $payload) ? $payload['custom_type'] : $incident->custom_type;
        if ($finalType === 'custom' && ! $finalCustomType) {
            $this->fail('custom_type', 'Custom incident type is required when incident type is custom.');
        }
        if (array_key_exists('reported_by', $data) && ! empty($data['reported_by'])) {
            if (! Str::isUuid($data['reported_by']) || ! User::where('tenant_id', $tenantId)->whereKey($data['reported_by'])->exists()) {
                $this->fail('reported_by', 'Reported by user not found.');
            }
            $payload['reported_by'] = $data['reported_by'];
        }
        if (array_key_exists('severity', $data)) {
            $this->assertAllowed('severity', $data['severity'], SecurityIncident::SEVERITIES, 'severity');
            $payload['severity'] = $data['severity'];
        }

        $videoStart = array_key_exists('video_clip_start_at', $data)
            ? (! empty($data['video_clip_start_at']) ? Carbon::parse($data['video_clip_start_at']) : null)
            : $incident->video_clip_start_at;
        $videoEnd = array_key_exists('video_clip_end_at', $data)
            ? (! empty($data['video_clip_end_at']) ? Carbon::parse($data['video_clip_end_at']) : null)
            : $incident->video_clip_end_at;
        if ($videoStart && $videoEnd && $videoEnd->lte($videoStart)) {
            $this->fail('video_clip_end_at', 'Video clip end time must be after start time.');
        }
        if (array_key_exists('video_clip_start_at', $data)) {
            $payload['video_clip_start_at'] = $videoStart;
        }
        if (array_key_exists('video_clip_end_at', $data)) {
            $payload['video_clip_end_at'] = $videoEnd;
        }

        if (array_key_exists('status', $data)) {
            $this->assertAllowed('status', $data['status'], SecurityIncident::STATUSES, 'status');
            $status = $data['status'];
            $payload['status'] = $status;
            $now = now();
            if ($status === 'open') {
                $payload['resolved_at'] = null;
                $payload['closed_at'] = null;
            } elseif ($status === 'under_investigation') {
                $payload['investigation_started_at'] = $incident->investigation_started_at ?? $now;
                $payload['resolved_at'] = null;
                $payload['closed_at'] = null;
            } elseif ($status === 'resolved') {
                $payload['investigation_started_at'] = $incident->investigation_started_at ?? $now;
                $payload['resolved_at'] = $incident->occurred_at && $incident->status === 'resolved' ? ($incident->resolved_at ?? $now) : $now;
                $payload['closed_at'] = null;
            } elseif ($status === 'closed') {
                $payload['investigation_started_at'] = $incident->investigation_started_at ?? $now;
                $payload['resolved_at'] = $incident->resolved_at ?? $now;
                $payload['closed_at'] = $incident->closed_at ?? $now;
            }
        }
        $payload['updated_by'] = $actor->id;
        $incident->update($payload);

        return $this->incidentPayload($incident->fresh(), true);
    }

    public function deleteIncident(string $tenantId, string $id): void
    {
        $this->findIncident($tenantId, $id)->delete();
    }

    // ===== Investigation =====

    public function assignInvestigator(string $tenantId, string $id, array $data, User $actor): array
    {
        $incident = $this->findIncident($tenantId, $id);
        $investigatorId = $data['investigator_id'] ?? null;
        if (! $investigatorId || ! Str::isUuid($investigatorId)) {
            $this->fail('investigator_id', 'A valid investigator is required.');
        }
        $investigator = User::where('tenant_id', $tenantId)->find($investigatorId);
        if (! $investigator) {
            $this->fail('investigator_id', 'Investigator user not found.');
        }
        if (in_array($this->cctvUserCategory($investigator), ['privacy', 'none'], true)) {
            $this->fail('investigator_id', 'Selected user is not eligible to be an investigator.');
        }
        $update = [
            'investigator_id' => $investigator->id,
            'updated_by' => $actor->id,
        ];
        if ($incident->status === 'open') {
            $update['status'] = 'under_investigation';
            $update['investigation_started_at'] = $incident->investigation_started_at ?? now();
        } elseif ($incident->investigation_started_at === null) {
            $update['investigation_started_at'] = now();
        }
        $incident->update($update);

        return $this->incidentPayload($incident->fresh(), true);
    }

    public function addNote(string $tenantId, string $id, array $data, User $actor): array
    {
        $incident = $this->findIncident($tenantId, $id);
        $noteText = trim((string) ($data['note'] ?? ''));
        if ($noteText === '') {
            $this->fail('note', 'Investigation note is required.');
        }
        $note = SecurityIncidentNote::create([
            'tenant_id' => $tenantId,
            'incident_id' => $incident->id,
            'note' => $noteText,
            'author_id' => $actor->id,
        ]);
        if ($incident->status === 'open') {
            $update = [
                'status' => 'under_investigation',
                'investigation_started_at' => $incident->investigation_started_at ?? now(),
                'updated_by' => $actor->id,
            ];
            if (! $incident->investigator_id) {
                $update['investigator_id'] = $actor->id;
            }
            $incident->update($update);
        }
        $note->loadMissing('author');

        return [
            'id' => $note->id,
            'incident_id' => $note->incident_id,
            'note' => $note->note,
            'author_id' => $note->author_id,
            'author_name' => $this->userDisplayName($note->author),
            'created_at' => $note->created_at?->toIso8601String(),
        ];
    }

    public function updateStatus(string $tenantId, string $id, array $data, User $actor): array
    {
        $status = $data['status'] ?? null;
        $this->assertAllowed('status', $status, SecurityIncident::STATUSES, 'status');
        if (! $status) {
            $this->fail('status', 'Status is required.');
        }
        $incident = $this->findIncident($tenantId, $id);
        $now = now();
        $payload = ['status' => $status, 'updated_by' => $actor->id];
        if (array_key_exists('resolution_notes', $data)) {
            $payload['resolution_notes'] = $data['resolution_notes'] === '' ? null : $data['resolution_notes'];
        }
        if (array_key_exists('final_report', $data) && filled($data['final_report'])) {
            $payload['final_report'] = $data['final_report'];
            $payload['final_report_generated_at'] = $now;
        }
        if ($status === 'open') {
            $payload['resolved_at'] = null;
            $payload['closed_at'] = null;
        } elseif ($status === 'under_investigation') {
            $payload['investigation_started_at'] = $incident->investigation_started_at ?? $now;
            $payload['resolved_at'] = null;
            $payload['closed_at'] = null;
        } elseif ($status === 'resolved') {
            $payload['investigation_started_at'] = $incident->investigation_started_at ?? $now;
            $payload['resolved_at'] = $incident->status === 'resolved' && $incident->resolved_at ? $incident->resolved_at : $now;
            $payload['closed_at'] = null;
        } elseif ($status === 'closed') {
            $payload['investigation_started_at'] = $incident->investigation_started_at ?? $now;
            $payload['resolved_at'] = $incident->resolved_at ?? $now;
            $payload['closed_at'] = $incident->closed_at ?? $now;
        }
        $incident->update($payload);

        return $this->incidentPayload($incident->fresh(), true);
    }

    public function generateFinalReport(string $tenantId, string $id, array $data, User $actor): array
    {
        $incident = $this->findIncident($tenantId, $id);
        $dataPayload = $this->incidentPayload($incident, true);
        $additional = trim((string) ($data['additional_notes'] ?? $data['conclusion'] ?? ''));
        $generatedAt = now();

        $lines = [];
        $lines[] = 'SECURITY INCIDENT FINAL REPORT';
        $lines[] = '================================';
        $lines[] = 'Incident ID: '.$incident->incident_code;
        $lines[] = 'Occurred At: '.($incident->occurred_at?->format('d M Y, h:i A') ?? '-');
        $lines[] = 'Location: '.($incident->location ?: '-');
        $lines[] = 'Camera: '.($dataPayload['camera_name'] ?? '-').(! empty($dataPayload['camera_code']) ? ' ('.$dataPayload['camera_code'].')' : '');
        $lines[] = 'Incident Type: '.$dataPayload['incident_type_label'];
        $lines[] = 'Severity: '.$dataPayload['severity_label'];
        $lines[] = 'Status: '.$dataPayload['status_label'];
        $lines[] = 'Involved Person: '.($incident->involved_person ?: '-');
        $lines[] = 'Reported By: '.($dataPayload['reported_by_name'] ?? '-');
        $lines[] = 'Investigator: '.($dataPayload['investigator_name'] ?? '-');
        $lines[] = '';
        $lines[] = 'Description:';
        $lines[] = $incident->description ?: '-';
        $lines[] = '';
        $lines[] = 'Action Taken:';
        $lines[] = $incident->action_taken ?: '-';
        if ($incident->video_clip_start_at || $incident->video_clip_end_at) {
            $lines[] = '';
            $lines[] = 'Video Clip Reference: '
                .($incident->video_clip_start_at?->format('d M Y, h:i A') ?? '?')
                .' - '
                .($incident->video_clip_end_at?->format('d M Y, h:i A') ?? '?');
        }

        $evidence = $dataPayload['evidence'] ?? [];
        $lines[] = '';
        $lines[] = 'Evidence ('.count($evidence).'):';
        if (! $evidence) {
            $lines[] = '- None';
        } else {
            foreach ($evidence as $item) {
                $line = '- ['.($item['evidence_type_label'] ?? 'Evidence').'] ';
                $line .= ($item['title'] ?? 'Untitled');
                if (! empty($item['file_url'])) {
                    $line .= ' | File: '.$item['file_url'];
                }
                if (! empty($item['tamper_hash'])) {
                    $line .= ' | Hash ('.($item['hash_algorithm'] ?? 'sha256').'): '.$item['tamper_hash'];
                }
                if (! empty($item['shared_with'])) {
                    $line .= ' | Shared With: '.$item['shared_with'];
                }
                $lines[] = $line;
            }
        }

        $notes = $dataPayload['notes'] ?? [];
        $lines[] = '';
        $lines[] = 'Investigation Notes ('.count($notes).'):';
        if (! $notes) {
            $lines[] = '- None';
        } else {
            foreach (array_reverse($notes) as $note) {
                $lines[] = '- '.($note['created_at'] ?? '').' '.($note['author_name'] ?? 'User').': '.$note['note'];
            }
        }

        $followups = $dataPayload['followups'] ?? [];
        $lines[] = '';
        $lines[] = 'Follow-up Actions ('.count($followups).'):';
        if (! $followups) {
            $lines[] = '- None';
        } else {
            foreach ($followups as $followup) {
                $line = '- '.$followup['action'].' ['.($followup['status_label'] ?? $followup['status']).']';
                if (! empty($followup['responsible_name']) || ! empty($followup['assignee_name'])) {
                    $line .= ' | Responsible: '.($followup['responsible_name'] ?: $followup['assignee_name']);
                }
                if (! empty($followup['due_date'])) {
                    $line .= ' | Due: '.(is_string($followup['due_date']) ? substr($followup['due_date'], 0, 10) : $followup['due_date']);
                }
                $lines[] = $line;
            }
        }

        if (filled($incident->resolution_notes)) {
            $lines[] = '';
            $lines[] = 'Resolution Notes:';
            $lines[] = $incident->resolution_notes;
        }
        if ($additional !== '') {
            $lines[] = '';
            $lines[] = 'Additional Notes / Conclusion:';
            $lines[] = $additional;
        }
        $lines[] = '';
        $lines[] = 'Report Generated: '.$generatedAt->format('d M Y, h:i A').' by '.($this->userDisplayName($actor) ?: 'User');

        $update = [
            'final_report' => implode("\n", $lines),
            'final_report_generated_at' => $generatedAt,
            'updated_by' => $actor->id,
        ];
        if ($incident->status === 'open') {
            $update['status'] = 'under_investigation';
            $update['investigation_started_at'] = $incident->investigation_started_at ?? $generatedAt;
            if (! $incident->investigator_id) {
                $update['investigator_id'] = $actor->id;
            }
        }
        $incident->update($update);

        return $this->incidentPayload($incident->fresh(), true);
    }

    // ===== Follow-up Actions =====

    public function findFollowup(string $tenantId, string $incidentId, string $followupId): SecurityIncidentFollowup
    {
        if (! Str::isUuid($followupId)) {
            abort(404);
        }
        $followup = SecurityIncidentFollowup::where('tenant_id', $tenantId)
            ->where('incident_id', $incidentId)
            ->with('assignee')
            ->find($followupId);
        if (! $followup) {
            abort(404);
        }

        return $followup;
    }

    protected function resolveFollowupAssignee(string $tenantId, $assignedTo): ?string
    {
        if ($assignedTo === null || $assignedTo === '') {
            return null;
        }
        if (! Str::isUuid($assignedTo) || ! User::where('tenant_id', $tenantId)->whereKey($assignedTo)->exists()) {
            $this->fail('assigned_to', 'Assigned user not found.');
        }

        return $assignedTo;
    }

    public function addFollowup(string $tenantId, string $incidentId, array $data, User $actor): array
    {
        $incident = $this->findIncident($tenantId, $incidentId);
        $status = $data['status'] ?? 'pending';
        $this->assertAllowed('status', $status, SecurityIncidentFollowup::STATUSES, 'follow-up status');
        $followup = SecurityIncidentFollowup::create([
            'tenant_id' => $tenantId,
            'incident_id' => $incident->id,
            'action' => $data['action'],
            'details' => $data['details'] ?? null,
            'assigned_to' => $this->resolveFollowupAssignee($tenantId, $data['assigned_to'] ?? null),
            'responsible_name' => $data['responsible_name'] ?? null,
            'due_date' => ! empty($data['due_date']) ? Carbon::parse($data['due_date'])->toDateString() : null,
            'status' => $status,
            'completed_at' => $status === 'completed' ? now() : null,
            'created_by' => $actor->id,
        ]);

        return $this->followupPayload($followup->fresh('assignee'));
    }

    public function updateFollowup(string $tenantId, string $incidentId, string $followupId, array $data): array
    {
        $followup = $this->findFollowup($tenantId, $incidentId, $followupId);
        $payload = [];
        if (array_key_exists('action', $data)) {
            $payload['action'] = $data['action'];
        }
        if (array_key_exists('details', $data)) {
            $payload['details'] = $data['details'] === '' ? null : $data['details'];
        }
        if (array_key_exists('assigned_to', $data)) {
            $payload['assigned_to'] = $this->resolveFollowupAssignee($tenantId, $data['assigned_to']);
        }
        if (array_key_exists('responsible_name', $data)) {
            $payload['responsible_name'] = $data['responsible_name'] === '' ? null : $data['responsible_name'];
        }
        if (array_key_exists('due_date', $data)) {
            $payload['due_date'] = ! empty($data['due_date']) ? Carbon::parse($data['due_date'])->toDateString() : null;
        }
        if (array_key_exists('status', $data)) {
            $this->assertAllowed('status', $data['status'], SecurityIncidentFollowup::STATUSES, 'follow-up status');
            $payload['status'] = $data['status'];
            $payload['completed_at'] = $data['status'] === 'completed' ? ($followup->completed_at ?? now()) : null;
        }
        $followup->update($payload);

        return $this->followupPayload($followup->fresh('assignee'));
    }

    public function deleteFollowup(string $tenantId, string $incidentId, string $followupId): void
    {
        $this->findFollowup($tenantId, $incidentId, $followupId)->delete();
    }

    // ===== Evidence, Video Clip Marking, Tamper Hash, Download & Share =====

    public function findEvidence(string $tenantId, string $incidentId, string $evidenceId): SecurityIncidentEvidence
    {
        if (! Str::isUuid($evidenceId)) {
            abort(404);
        }
        $evidence = SecurityIncidentEvidence::where('tenant_id', $tenantId)
            ->where('incident_id', $incidentId)
            ->with(['incident', 'camera', 'uploader', 'sharer'])
            ->find($evidenceId);
        if (! $evidence) {
            abort(404);
        }

        return $evidence;
    }

    public function preserveOverlappingRecordings(
        string $tenantId,
        string $cameraId,
        Carbon $start,
        Carbon $end,
        User $actor,
        string $label
    ): array {
        $recordings = CctvRecording::where('tenant_id', $tenantId)
            ->where('camera_id', $cameraId)
            ->where('status', 'available')
            ->where('started_at', '<=', $end)
            ->where(function ($query) use ($start) {
                $query->whereNull('ended_at')->orWhere('ended_at', '>=', $start);
            })
            ->orderBy('started_at')
            ->get();
        $preserved = [];
        foreach ($recordings as $recording) {
            $update = ['is_preserved' => true];
            if (! $recording->is_preserved) {
                $update['preserved_at'] = now();
                $update['preserved_by'] = $actor->id;
                $update['preserve_label'] = Str::limit($label, 150, '');
            } elseif ($recording->preserved_at === null) {
                $update['preserved_at'] = now();
                $update['preserved_by'] = $actor->id;
            }
            $recording->update($update);
            $preserved[] = $recording;
        }

        return $preserved;
    }

    public function addEvidence(string $tenantId, string $incidentId, array $data, User $actor): array
    {
        $incident = $this->findIncident($tenantId, $incidentId);
        $type = $data['evidence_type'] ?? 'photo';
        $this->assertAllowed('evidence_type', $type, array_keys(SecurityIncidentEvidence::TYPES), 'evidence type');

        if (array_key_exists('camera_id', $data)) {
            $cameraId = ! empty($data['camera_id']) ? $this->findCctvCamera($tenantId, $data['camera_id'])->id : null;
        } else {
            $cameraId = $incident->camera_id;
        }

        $clipStart = ! empty($data['clip_start_at']) ? Carbon::parse($data['clip_start_at']) : null;
        $clipEnd = ! empty($data['clip_end_at']) ? Carbon::parse($data['clip_end_at']) : null;
        if ($clipStart && $clipEnd && $clipEnd->lte($clipStart)) {
            $this->fail('clip_end_at', 'Clip end time must be after start time.');
        }

        $title = filled($data['title'] ?? null) ? $data['title'] : null;
        $description = $data['description'] ?? null;
        $fileUrl = $data['file_url'] ?? null;

        $hashFields = [
            'tenant_id' => $tenantId,
            'incident_id' => $incident->id,
            'camera_id' => $cameraId,
            'evidence_type' => $type,
            'title' => $title,
            'description' => $description,
            'file_url' => $fileUrl,
            'clip_start_at' => $clipStart?->toIso8601String(),
            'clip_end_at' => $clipEnd?->toIso8601String(),
            'uploaded_by' => $actor->id,
        ];
        $tamperHash = $this->evidenceHashFields($hashFields);

        $evidence = SecurityIncidentEvidence::create([
            'tenant_id' => $tenantId,
            'incident_id' => $incident->id,
            'camera_id' => $cameraId,
            'evidence_type' => $type,
            'title' => $title,
            'description' => $description,
            'file_url' => $fileUrl,
            'clip_start_at' => $clipStart,
            'clip_end_at' => $clipEnd,
            'is_preserved' => true,
            'tamper_hash' => $tamperHash,
            'hash_algorithm' => 'sha256',
            'download_count' => 0,
            'uploaded_by' => $actor->id,
        ]);

        $preservedCount = 0;
        if ($type === 'video_clip' && $cameraId && $clipStart && $clipEnd) {
            $label = 'Evidence: '.$incident->incident_code.($title ? ' - '.$title : '');
            $preserved = $this->preserveOverlappingRecordings($tenantId, $cameraId, $clipStart, $clipEnd, $actor, $label);
            $preservedCount = count($preserved);
        }

        return [
            'evidence' => $this->evidencePayload($evidence->fresh()),
            'preserved_recordings' => $preservedCount,
        ];
    }

    public function markVideoClip(string $tenantId, string $incidentId, array $data, User $actor): array
    {
        $incident = $this->findIncident($tenantId, $incidentId);
        $clipStart = ! empty($data['clip_start_at']) ? Carbon::parse($data['clip_start_at']) : null;
        $clipEnd = ! empty($data['clip_end_at']) ? Carbon::parse($data['clip_end_at']) : null;
        if (! $clipStart || ! $clipEnd) {
            $this->fail('clip_start_at', 'Clip start time and end time are required.');
        }
        if ($clipEnd->lte($clipStart)) {
            $this->fail('clip_end_at', 'Clip end time must be after start time.');
        }
        $payload = [
            'evidence_type' => 'video_clip',
            'title' => filled($data['title'] ?? null) ? $data['title'] : 'Incident Clip '.$incident->incident_code,
            'description' => $data['description'] ?? null,
            'file_url' => $data['file_url'] ?? null,
            'clip_start_at' => $clipStart,
            'clip_end_at' => $clipEnd,
        ];
        if (array_key_exists('camera_id', $data)) {
            $payload['camera_id'] = $data['camera_id'];
        }
        $result = $this->addEvidence($tenantId, $incident->id, $payload, $actor);

        $incidentUpdate = [
            'video_clip_start_at' => $clipStart,
            'video_clip_end_at' => $clipEnd,
            'updated_by' => $actor->id,
        ];
        if (! $incident->camera_id && ! empty($data['camera_id'])) {
            $incidentUpdate['camera_id'] = $data['camera_id'];
        }
        $incident->update($incidentUpdate);

        return [
            'evidence' => $result['evidence'],
            'preserved_recordings' => $result['preserved_recordings'],
            'incident' => $this->incidentPayload($incident->fresh(), false),
        ];
    }

    public function downloadEvidence(User $user, string $incidentId, string $evidenceId): array
    {
        $tenantId = $user->tenant_id;
        $incident = $this->findIncident($tenantId, $incidentId)->loadMissing('camera');
        $evidence = $this->findEvidence($tenantId, $incident->id, $evidenceId);
        $access = $this->cctvAccessFor($user, $incident->camera);
        if (! $access['can_export_clip']) {
            $this->logCctvAccess($user, $incident->camera, 'evidence_download', false, $access['reason'], $incident->id);
            $this->fail('evidence', 'You do not have permission to download incident evidence.');
        }
        if (! filled($evidence->file_url)) {
            $this->fail('evidence', 'No file is attached to this evidence.');
        }
        $evidence->update([
            'download_count' => (int) $evidence->download_count + 1,
            'last_downloaded_at' => now(),
            'last_downloaded_by' => $user->id,
        ]);
        $this->logCctvAccess($user, $incident->camera, 'evidence_download', true, 'evidence_download', $incident->id);

        return [
            'evidence' => $this->evidencePayload($evidence->fresh()),
            'file_url' => $evidence->file_url,
            'tamper_hash' => $evidence->tamper_hash,
            'hash_algorithm' => $evidence->hash_algorithm,
            'downloaded_at' => now()->toIso8601String(),
        ];
    }

    public function shareEvidence(User $user, string $incidentId, string $evidenceId, array $data): array
    {
        $tenantId = $user->tenant_id;
        $incident = $this->findIncident($tenantId, $incidentId)->loadMissing('camera');
        $evidence = $this->findEvidence($tenantId, $incident->id, $evidenceId);
        $access = $this->cctvAccessFor($user, $incident->camera);
        if (! $access['can_share_clip']) {
            $this->logCctvAccess($user, $incident->camera, 'evidence_share', false, $access['reason'], $incident->id);
            $this->fail('evidence', 'You do not have permission to share incident evidence.');
        }
        $sharedWith = trim((string) ($data['shared_with'] ?? ''));
        if ($sharedWith === '') {
            $this->fail('shared_with', 'Recipient (law enforcement / authority) is required.');
        }
        $evidence->update([
            'shared_with' => Str::limit($sharedWith, 200, ''),
            'share_reference' => $data['share_reference'] ?? null,
            'shared_at' => now(),
            'shared_by' => $user->id,
        ]);
        $this->logCctvAccess($user, $incident->camera, 'evidence_share', true, 'Shared with '.$sharedWith, $incident->id);

        return $this->evidencePayload($evidence->fresh());
    }

    // ===== Incident Analytics =====

    public function analytics(string $tenantId, array $filters = []): array
    {
        $query = SecurityIncident::where('tenant_id', $tenantId)->with('camera');
        if (! empty($filters['from'])) {
            $query->where('occurred_at', '>=', Carbon::parse($filters['from']));
        }
        if (! empty($filters['to'])) {
            $query->where('occurred_at', '<=', Carbon::parse($filters['to']));
        }
        foreach (['camera_id', 'severity', 'incident_type', 'status'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $incidents = $query->orderBy('occurred_at')->get();
        $total = $incidents->count();

        $statusCounts = array_fill_keys(SecurityIncident::STATUSES, 0);
        $severityCounts = array_fill_keys(SecurityIncident::SEVERITIES, 0);
        $typeCounts = [];
        $monthly = [];
        $hourly = array_fill(0, 24, 0);
        $dayCounts = [];
        $locationCounts = [];
        $personCounts = [];
        $pairCounts = [];
        $resolutionHours = [];

        foreach ($incidents as $incident) {
            if (array_key_exists($incident->status, $statusCounts)) {
                $statusCounts[$incident->status]++;
            }
            if (array_key_exists($incident->severity, $severityCounts)) {
                $severityCounts[$incident->severity]++;
            }
            $typeKey = $incident->incident_type;
            if (! isset($typeCounts[$typeKey])) {
                $typeCounts[$typeKey] = 0;
            }
            $typeCounts[$typeKey]++;

            if ($incident->occurred_at) {
                $monthKey = $incident->occurred_at->format('Y-m');
                $monthly[$monthKey] = ($monthly[$monthKey] ?? 0) + 1;
                $hour = (int) $incident->occurred_at->format('G');
                $hourly[$hour]++;
                $dayName = $incident->occurred_at->format('l');
                $dayCounts[$dayName] = ($dayCounts[$dayName] ?? 0) + 1;
            } else {
                $monthly['unknown'] = ($monthly['unknown'] ?? 0) + 1;
            }

            $location = trim((string) ($incident->location ?: ''));
            if ($location === '') {
                $location = $incident->camera?->name ?: 'Unknown';
            }
            $locationCounts[$location] = ($locationCounts[$location] ?? 0) + 1;

            $person = trim((string) ($incident->involved_person ?: ''));
            if ($person !== '') {
                $personCounts[$person] = ($personCounts[$person] ?? 0) + 1;
            }

            $pairKey = $location.'|'.$typeKey;
            if (! isset($pairCounts[$pairKey])) {
                $pairCounts[$pairKey] = ['location' => $location, 'incident_type' => $typeKey, 'count' => 0];
            }
            $pairCounts[$pairKey]['count']++;

            if ($incident->resolved_at && $incident->occurred_at) {
                $hours = ($incident->resolved_at->getTimestamp() - $incident->occurred_at->getTimestamp()) / 3600;
                $resolutionHours[] = max(0, $hours);
            }
        }

        // Month-wise trend
        ksort($monthly);
        $monthlyTrend = [];
        foreach ($monthly as $month => $count) {
            $label = $month;
            if ($month !== 'unknown') {
                try {
                    $label = Carbon::createFromFormat('Y-m', $month)->format('M Y');
                } catch (\Throwable $e) {
                    $label = $month;
                }
            }
            $monthlyTrend[] = ['month' => $month, 'label' => $label, 'count' => $count];
        }

        // Incident type distribution
        $typeDistribution = [];
        foreach ($typeCounts as $type => $count) {
            $label = $type === 'custom' ? 'Custom' : (SecurityIncident::TYPES[$type] ?? $type);
            $typeDistribution[] = [
                'type' => $type,
                'label' => $label,
                'count' => $count,
                'percentage' => $total > 0 ? round(($count / $total) * 100, 2) : 0.0,
            ];
        }
        usort($typeDistribution, fn ($a, $b) => $b['count'] <=> $a['count']);

        // Location hotspots
        arsort($locationCounts);
        $locationHotspots = [];
        foreach ($locationCounts as $location => $count) {
            $locationHotspots[] = [
                'location' => $location,
                'count' => $count,
                'percentage' => $total > 0 ? round(($count / $total) * 100, 2) : 0.0,
            ];
        }

        // Average resolution time
        $avgResolutionHours = $resolutionHours ? round(array_sum($resolutionHours) / count($resolutionHours), 2) : null;
        $avgResolutionDays = $avgResolutionHours !== null ? round($avgResolutionHours / 24, 2) : null;

        // Repeat incident pattern
        $repeatLocations = [];
        foreach ($locationCounts as $location => $count) {
            if ($count > 1) {
                $repeatLocations[] = ['location' => $location, 'count' => $count];
            }
        }
        usort($repeatLocations, fn ($a, $b) => $b['count'] <=> $a['count']);
        $repeatPersons = [];
        foreach ($personCounts as $person => $count) {
            if ($count > 1) {
                $repeatPersons[] = ['involved_person' => $person, 'count' => $count];
            }
        }
        usort($repeatPersons, fn ($a, $b) => $b['count'] <=> $a['count']);
        $repeatPairs = [];
        $repeatIncidentCount = 0;
        foreach ($pairCounts as $pair) {
            if ($pair['count'] > 1) {
                $pair['incident_type_label'] = $pair['incident_type'] === 'custom'
                    ? 'Custom'
                    : (SecurityIncident::TYPES[$pair['incident_type']] ?? $pair['incident_type']);
                $repeatPairs[] = $pair;
                $repeatIncidentCount += $pair['count'];
            }
        }
        usort($repeatPairs, fn ($a, $b) => $b['count'] <=> $a['count']);

        // Peak incident time analysis
        $peakHour = null;
        $peakHourCount = 0;
        $hourlyDistribution = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $count = $hourly[$hour];
            if ($count > $peakHourCount) {
                $peakHour = $hour;
                $peakHourCount = $count;
            }
            $hourlyDistribution[] = [
                'hour' => $hour,
                'range' => sprintf('%02d:00-%02d:00', $hour, ($hour + 1) % 24),
                'count' => $count,
            ];
        }
        $dayOrder = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $dayDistribution = [];
        $peakDay = null;
        $peakDayCount = 0;
        foreach ($dayOrder as $day) {
            $count = $dayCounts[$day] ?? 0;
            if ($count > $peakDayCount) {
                $peakDay = $day;
                $peakDayCount = $count;
            }
            $dayDistribution[] = ['day' => $day, 'count' => $count];
        }

        return [
            'filters' => [
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
                'camera_id' => $filters['camera_id'] ?? null,
                'severity' => $filters['severity'] ?? null,
                'incident_type' => $filters['incident_type'] ?? null,
                'status' => $filters['status'] ?? null,
            ],
            'total_incidents' => $total,
            'status_distribution' => $statusCounts,
            'severity_distribution' => $severityCounts,
            'type_distribution' => $typeDistribution,
            'monthly_trend' => $monthlyTrend,
            'location_hotspots' => $locationHotspots,
            'avg_resolution_time' => [
                'resolved_incidents' => count($resolutionHours),
                'avg_hours' => $avgResolutionHours,
                'avg_days' => $avgResolutionDays,
            ],
            'repeat_pattern' => [
                'repeat_locations' => $repeatLocations,
                'repeat_persons' => $repeatPersons,
                'repeat_location_type_patterns' => $repeatPairs,
                'repeat_incidents_count' => $repeatIncidentCount,
            ],
            'peak_time' => [
                'peak_hour' => $peakHour,
                'peak_hour_label' => $peakHour !== null ? sprintf('%02d:00-%02d:00', $peakHour, ($peakHour + 1) % 24) : null,
                'peak_hour_count' => $peakHourCount,
                'hourly_distribution' => $hourlyDistribution,
                'peak_day' => $peakDay,
                'peak_day_count' => $peakDayCount,
                'day_distribution' => $dayDistribution,
            ],
        ];
    }
}
