<?php

namespace App\Services\Certificate;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateAnalyticsHelpers;
use App\Services\Settings\AuditService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class CertificateAuditService
{
    use CertificateAnalyticsHelpers;

    public const ACTION_LABELS = [
        'issue_requested' => 'Certificate Issue Requested',
        'issue_scheduled' => 'Certificate Scheduled',
        'issued' => 'Certificate Issued',
        'issue_approved' => 'Certificate Approved',
        'issue_rejected' => 'Certificate Rejected',
        'certificate_revoked' => 'Certificate Revoked',
        'certificate_reinstated' => 'Certificate Reinstated',
        'template_created' => 'Template Created',
        'template_updated' => 'Template Updated',
        'template_deleted' => 'Template Deleted',
        'template_published' => 'Template Published',
        'template_rolled_back' => 'Template Rolled Back',
        'request_submitted' => 'Certificate Request Submitted',
        'request_reviewed' => 'Certificate Request Reviewed',
        'request_status_updated' => 'Certificate Request Status Updated',
        'request_rejected' => 'Certificate Request Rejected',
        'request_cancelled' => 'Certificate Request Cancelled',
        'request_issued' => 'Certificate Request Issued',
        'portfolio_created' => 'Portfolio Created',
        'portfolio_updated' => 'Portfolio Updated',
        'portfolio_synced' => 'Portfolio Synced',
        'portfolio_public_enabled' => 'Portfolio Public Link Enabled',
        'portfolio_public_disabled' => 'Portfolio Public Link Disabled',
        'portfolio_private_enabled' => 'Portfolio Private Link Enabled',
        'portfolio_private_disabled' => 'Portfolio Private Link Disabled',
        'portfolio_password_updated' => 'Portfolio Password Updated',
        'portfolio_item_updated' => 'Portfolio Item Updated',
        'portfolio_exported' => 'Portfolio PDF Exported',
        'blockchain_settings_updated' => 'Blockchain Settings Updated',
        'blockchain_anchored' => 'Certificate Anchored on Blockchain',
        'certificate_integration_settings_updated' => 'Integration Settings Updated',
        'certificate_integration_submitted' => 'Certificate Submitted to External System',
        'certificate_integration_retried' => 'Integration Submission Retried',
        'certificate_integration_verified' => 'External Certificate Verification',
        'audit_report_generated' => 'Certificate Audit Report Generated',
        'audit_exported' => 'Certificate Audit Trail Exported',
    ];

    public const ENTITY_TYPES = [
        'certificate_issuance' => 'Certificate Issuance',
        'certificate_template' => 'Certificate Template',
        'certificate_request' => 'Certificate Request',
        'certificate_revocation' => 'Certificate Revocation',
        'certificate_portfolio' => 'Certificate Portfolio',
        'certificate_blockchain' => 'Blockchain Record',
        'certificate_integration' => 'External Integration',
        'certificate_settings' => 'Certificate Settings',
        'audit_report' => 'Audit Report',
    ];

    public function __construct(
        protected AuditService $audit
    ) {
    }

    /**
     * Append a certificate audit entry to the immutable hash-chained audit_logs table.
     * Never throws so that audit failures do not break certificate operations.
     */
    public function recordAction(
        string $tenantId,
        ?User $actor,
        string $action,
        ?string $entityType = null,
        ?string $entityId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        bool $success = true,
        ?string $errorMessage = null
    ): ?AuditLog {
        try {
            $payload = is_array($newValues) ? $newValues : [];
            if ($actor) {
                $payload['actor_name'] = $payload['actor_name'] ?? $this->certificateDisplayName($actor);
                $payload['actor_email'] = $payload['actor_email'] ?? $actor->email;
            }

            $request = app()->bound('request') ? request() : null;
            $ip = $request?->ip();
            $userAgent = $request?->userAgent();

            return $this->audit->record(
                $tenantId,
                $actor?->id,
                $actor?->user_type,
                $action,
                'certificate',
                $entityType,
                $entityId,
                $oldValues,
                $payload !== [] ? $payload : null,
                $ip,
                $userAgent,
                $success,
                $errorMessage
            );
        } catch (\Throwable) {
            return null;
        }
    }

    public function meta(): array
    {
        return [
            'actions' => collect(self::ACTION_LABELS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'entity_types' => collect(self::ENTITY_TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'actions_grouped' => [
                'issue' => ['issue_requested', 'issue_scheduled', 'issued', 'issue_approved', 'issue_rejected'],
                'template' => ['template_created', 'template_updated', 'template_deleted', 'template_published', 'template_rolled_back'],
                'revocation' => ['certificate_revoked', 'certificate_reinstated'],
                'request' => ['request_submitted', 'request_reviewed', 'request_status_updated', 'request_rejected', 'request_cancelled', 'request_issued'],
                'portfolio' => ['portfolio_created', 'portfolio_updated', 'portfolio_synced', 'portfolio_public_enabled', 'portfolio_public_disabled', 'portfolio_private_enabled', 'portfolio_private_disabled', 'portfolio_password_updated', 'portfolio_item_updated', 'portfolio_exported'],
                'blockchain' => ['blockchain_settings_updated', 'blockchain_anchored'],
                'integration' => ['certificate_integration_settings_updated', 'certificate_integration_submitted', 'certificate_integration_retried', 'certificate_integration_verified'],
                'audit' => ['audit_report_generated', 'audit_exported'],
            ],
            'modules' => ['certificate'],
            'note' => 'Certificate audit entries are stored in the immutable, hash-chained audit_logs table and cannot be modified or deleted.',
        ];
    }

    protected function baseQuery(string $tenantId)
    {
        return AuditLog::query()
            ->where('tenant_id', $tenantId)
            ->where('module', 'certificate');
    }

    protected function applyFilters($query, array $filters): void
    {
        if (! empty($filters['action'])) {
            $query->where('action', (string) $filters['action']);
        }
        if (! empty($filters['entity_type'])) {
            $query->where('entity_type', (string) $filters['entity_type']);
        }
        if (! empty($filters['entity_id']) && Str::isUuid((string) $filters['entity_id'])) {
            $query->where('entity_id', (string) $filters['entity_id']);
        }
        if (! empty($filters['user_id']) && Str::isUuid((string) $filters['user_id'])) {
            $query->where('user_id', (string) $filters['user_id']);
        }
        if (! empty($filters['action_group'])) {
            $group = (string) $filters['action_group'];
            $map = [
                'issue' => ['issue_requested', 'issue_scheduled', 'issued', 'issue_approved', 'issue_rejected'],
                'template' => ['template_created', 'template_updated', 'template_deleted', 'template_published', 'template_rolled_back'],
                'revocation' => ['certificate_revoked', 'certificate_reinstated'],
                'request' => ['request_submitted', 'request_reviewed', 'request_status_updated', 'request_rejected', 'request_cancelled', 'request_issued'],
                'portfolio' => ['portfolio_created', 'portfolio_updated', 'portfolio_synced', 'portfolio_public_enabled', 'portfolio_public_disabled', 'portfolio_private_enabled', 'portfolio_private_disabled', 'portfolio_password_updated', 'portfolio_item_updated', 'portfolio_exported'],
                'blockchain' => ['blockchain_settings_updated', 'blockchain_anchored'],
                'integration' => ['certificate_integration_settings_updated', 'certificate_integration_submitted', 'certificate_integration_retried', 'certificate_integration_verified'],
                'audit' => ['audit_report_generated', 'audit_exported'],
            ];
            if (isset($map[$group])) {
                $query->whereIn('action', $map[$group]);
            }
        }
        if (! empty($filters['success']) && $filters['success'] !== 'all') {
            $value = filter_var($filters['success'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($value !== null) {
                $query->where('success', $value);
            }
        }
        $from = $filters['date_from'] ?? ($filters['from'] ?? null);
        $to = $filters['date_to'] ?? ($filters['to'] ?? null);
        if ($from) {
            $query->where('created_at', '>=', Carbon::parse($from)->startOfDay());
        }
        if ($to) {
            $query->where('created_at', '<=', Carbon::parse($to)->endOfDay());
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $pattern = '%'.Str::lower($search).'%';
            $query->where(function ($where) use ($search, $pattern) {
                $where->where('action', 'ilike', '%'.$search.'%')
                    ->orWhere('entity_type', 'ilike', '%'.$search.'%')
                    ->orWhere('user_type', 'ilike', '%'.$search.'%')
                    ->orWhereRaw("LOWER(COALESCE(new_values::text, '')) LIKE ?", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(old_values::text, '')) LIKE ?", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(error_message, '')) LIKE ?", [$pattern]);
                if (Str::isUuid($search)) {
                    $where->orWhere('entity_id', $search);
                }
            });
        }
    }

    public function trail(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = $this->baseQuery($tenantId);
        $this->applyFilters($query, $filters);
        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);

        $users = $this->actorMap($paginator->getCollection()->pluck('user_id')->filter()->unique()->values()->all());
        $paginator->getCollection()->transform(fn (AuditLog $log) => $this->trailPayload($log, $users));

        return $paginator;
    }

    public function show(string $tenantId, string $id): array
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $log = $this->baseQuery($tenantId)->find($id);
        if (! $log) {
            abort(404);
        }
        $users = $this->actorMap(array_values(array_filter([$log->user_id])));

        return $this->trailPayload($log, $users) + [
            'immutable' => true,
            'entry_hash' => $log->entry_hash,
            'previous_hash' => $log->previous_hash,
        ];
    }

    protected function actorMap(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return User::whereIn('id', $userIds)
            ->get(['id', 'name_en', 'name_bn', 'email', 'user_type'])
            ->keyBy('id')
            ->all();
    }

    public function trailPayload(AuditLog $log, array $users = []): array
    {
        $newValues = is_array($log->new_values) ? $log->new_values : [];
        $oldValues = is_array($log->old_values) ? $log->old_values : [];
        $actor = $log->user_id ? ($users[$log->user_id] ?? null) : null;
        $actorName = $newValues['actor_name'] ?? null;
        if (! $actorName && $actor) {
            $actorName = $actor->name_en ?: ($actor->name_bn ?: $actor->email);
        }
        $actorEmail = $newValues['actor_email'] ?? $actor?->email;
        $reason = $newValues['reason'] ?? ($newValues['change_notes'] ?? ($newValues['description'] ?? ($newValues['error_message'] ?? null)));
        if ($reason === null && $log->error_message) {
            $reason = $log->error_message;
        }
        $certificateNumber = $newValues['certificate_number'] ?? ($newValues['request_number'] ?? ($newValues['reference_number'] ?? null));

        return [
            'id' => $log->id,
            'tenant_id' => $log->tenant_id,
            'action' => $log->action,
            'action_label' => self::ACTION_LABELS[$log->action] ?? Str::headline((string) $log->action),
            'module' => $log->module,
            'entity_type' => $log->entity_type,
            'entity_type_label' => $log->entity_type ? (self::ENTITY_TYPES[$log->entity_type] ?? Str::headline((string) $log->entity_type)) : null,
            'entity_id' => $log->entity_id,
            'user_id' => $log->user_id,
            'user_type' => $log->user_type,
            'actor_name' => $actorName,
            'actor_email' => $actorEmail,
            'reason' => is_scalar($reason) ? (string) $reason : json_encode($reason, JSON_UNESCAPED_UNICODE),
            'certificate_number' => is_scalar($certificateNumber) ? (string) $certificateNumber : null,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'changed_fields' => is_array($log->changed_fields) ? $log->changed_fields : [],
            'ip_address' => $log->ip_address,
            'user_agent' => $log->user_agent,
            'success' => (bool) $log->success,
            'error_message' => $log->error_message,
            'previous_hash' => $log->previous_hash,
            'entry_hash' => $log->entry_hash,
            'created_at' => $log->created_at?->toIso8601String(),
            'when' => $log->created_at?->format('Y-m-d H:i:s'),
        ];
    }

    public function report(string $tenantId, array $filters = []): array
    {
        [$from, $to] = $this->analyticsDateRange($filters);
        $filters['date_from'] = $from->format('Y-m-d');
        $filters['date_to'] = $to->format('Y-m-d');

        $query = $this->baseQuery($tenantId);
        $this->applyFilters($query, $filters);
        $logs = $query->orderBy('created_at')->orderBy('id')->get();
        $users = $this->actorMap($logs->pluck('user_id')->filter()->unique()->values()->all());
        $entries = $logs->map(fn (AuditLog $log) => $this->trailPayload($log, $users))->values()->all();

        $byAction = [];
        $byEntity = [];
        $byActor = [];
        $timeline = [];
        $reasons = [];
        $successCount = 0;
        $failedCount = 0;
        $certificateNumbers = [];
        $actorBuckets = [
            'who_issued' => [],
            'who_approved' => [],
            'who_revoked' => [],
            'who_modified_template' => [],
        ];

        foreach ($entries as $entry) {
            $action = (string) $entry['action'];
            $byAction[$action] = ($byAction[$action] ?? 0) + 1;
            $entity = (string) ($entry['entity_type'] ?? 'other');
            $byEntity[$entity] = ($byEntity[$entity] ?? 0) + 1;
            $success = (bool) $entry['success'];
            $success ? $successCount++ : $failedCount++;
            if ($entry['certificate_number']) {
                $certificateNumbers[$entry['certificate_number']] = true;
            }
            $dateKey = $entry['created_at'] ? Carbon::parse($entry['created_at'])->format('Y-m-d') : 'unknown';
            $timeline[$dateKey] = ($timeline[$dateKey] ?? 0) + 1;

            $actorKey = $entry['user_id'] ?: 'system';
            if (! isset($byActor[$actorKey])) {
                $byActor[$actorKey] = [
                    'user_id' => $entry['user_id'],
                    'actor_name' => $entry['actor_name'] ?: 'System',
                    'actor_email' => $entry['actor_email'],
                    'user_type' => $entry['user_type'],
                    'total' => 0,
                    'actions' => [],
                ];
            }
            $byActor[$actorKey]['total']++;
            $byActor[$actorKey]['actions'][$action] = ($byActor[$actorKey]['actions'][$action] ?? 0) + 1;

            if ($action === 'issued') {
                $this->pushActorBucket($actorBuckets['who_issued'], $entry, $action);
            } elseif ($action === 'issue_approved') {
                $this->pushActorBucket($actorBuckets['who_approved'], $entry, $action);
            } elseif ($action === 'certificate_revoked') {
                $this->pushActorBucket($actorBuckets['who_revoked'], $entry, $action);
            } elseif (str_starts_with($action, 'template_')) {
                $this->pushActorBucket($actorBuckets['who_modified_template'], $entry, $action);
            }

            if ($entry['reason'] !== '' && $entry['reason'] !== null) {
                $reasons[] = [
                    'action' => $action,
                    'action_label' => $entry['action_label'],
                    'reason' => $entry['reason'],
                    'certificate_number' => $entry['certificate_number'],
                    'entity_type' => $entry['entity_type'],
                    'entity_id' => $entry['entity_id'],
                    'actor_name' => $entry['actor_name'] ?: 'System',
                    'created_at' => $entry['created_at'],
                    'when' => $entry['when'],
                ];
            }
        }

        $total = count($entries);
        $byActionRows = collect($byAction)
            ->map(fn ($count, $action) => [
                'action' => $action,
                'label' => self::ACTION_LABELS[$action] ?? Str::headline((string) $action),
                'count' => (int) $count,
                'percentage' => $this->analyticsPercent((int) $count, $total),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
        $byEntityRows = collect($byEntity)
            ->map(fn ($count, $entity) => [
                'entity_type' => $entity,
                'label' => self::ENTITY_TYPES[$entity] ?? Str::headline((string) $entity),
                'count' => (int) $count,
                'percentage' => $this->analyticsPercent((int) $count, $total),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
        $byActorRows = collect($byActor)->sortByDesc('total')->values()->all();
        $timelineRows = collect($timeline)->sortKeys()->map(fn ($count, $date) => ['date' => $date, 'count' => (int) $count])->values()->all();
        foreach ($actorBuckets as $key => $bucket) {
            $actorBuckets[$key] = collect($bucket)->sortByDesc('count')->values()->all();
        }

        $recent = array_reverse($entries);

        return [
            'tenant_id' => $tenantId,
            'filters' => [
                'date_from' => $from->format('Y-m-d'),
                'date_to' => $to->format('Y-m-d'),
                'action' => $filters['action'] ?? null,
                'entity_type' => $filters['entity_type'] ?? null,
                'action_group' => $filters['action_group'] ?? null,
                'user_id' => $filters['user_id'] ?? null,
                'search' => $filters['search'] ?? null,
            ],
            'summary' => [
                'total_actions' => $total,
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'unique_actors' => count(array_filter(array_keys($byActor), fn ($key) => $key !== 'system')),
                'unique_certificates' => count($certificateNumbers),
                'range_from' => $from->toIso8601String(),
                'range_to' => $to->toIso8601String(),
            ],
            'by_action' => $byActionRows,
            'by_entity_type' => $byEntityRows,
            'by_actor' => $byActorRows,
            'who_issued' => $actorBuckets['who_issued'],
            'who_approved' => $actorBuckets['who_approved'],
            'who_revoked' => $actorBuckets['who_revoked'],
            'who_modified_template' => $actorBuckets['who_modified_template'],
            'reasons' => $reasons,
            'timeline' => $timelineRows,
            'entries' => $recent,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    protected function pushActorBucket(array &$bucket, array $entry, string $action): void
    {
        $key = $entry['user_id'] ?: 'system';
        if (! isset($bucket[$key])) {
            $bucket[$key] = [
                'user_id' => $entry['user_id'],
                'actor_name' => $entry['actor_name'] ?: 'System',
                'actor_email' => $entry['actor_email'],
                'count' => 0,
                'actions' => [],
                'certificates' => [],
                'last_at' => null,
            ];
        }
        $bucket[$key]['count']++;
        $bucket[$key]['actions'][$action] = ($bucket[$key]['actions'][$action] ?? 0) + 1;
        if ($entry['certificate_number'] && ! in_array($entry['certificate_number'], $bucket[$key]['certificates'], true)) {
            $bucket[$key]['certificates'][] = $entry['certificate_number'];
        }
        $bucket[$key]['last_at'] = $entry['created_at'];
    }

    public function reportExportData(array $report): array
    {
        $headers = ['Date & Time', 'Action', 'Actor', 'Actor Type', 'Entity Type', 'Certificate / Reference', 'Reason / Details', 'Status', 'IP Address'];
        $rows = [];
        foreach (($report['entries'] ?? []) as $entry) {
            $reference = $entry['certificate_number'] ?: ($entry['entity_id'] ?: '-');
            $reason = $entry['reason'];
            if (($reason === null || $reason === '') && $entry['error_message']) {
                $reason = $entry['error_message'];
            }
            $rows[] = [
                $entry['when'] ?: ($entry['created_at'] ?: '-'),
                $entry['action_label'] ?: $entry['action'],
                $entry['actor_name'] ?: 'System',
                $entry['user_type'] ?: '-',
                $entry['entity_type_label'] ?: ($entry['entity_type'] ?: '-'),
                $reference,
                $reason !== null && $reason !== '' ? $reason : '-',
                $entry['success'] ? 'Success' : 'Failed',
                $entry['ip_address'] ?: '-',
            ];
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    public function auditPrintHtml(array $report): string
    {
        $tenantId = (string) ($report['tenant_id'] ?? '');
        $school = $tenantId !== '' ? $this->certificateSchoolInfo($tenantId) : ['name' => 'School', 'address' => null];
        $summary = $report['summary'] ?? [];
        $esc = fn ($v) => $this->analyticsEscape($v);
        $actionRows = '';
        foreach (($report['by_action'] ?? []) as $row) {
            $actionRows .= '<tr><td>'.$esc($row['label']).'</td><td>'.$esc($row['count']).'</td><td>'.$esc($row['percentage']).'%</td></tr>';
        }
        $reasons = '';
        foreach (array_slice($report['reasons'] ?? [], 0, 100) as $row) {
            $reasons .= '<tr><td>'.$esc($row['when']).'</td><td>'.$esc($row['action_label']).'</td><td>'.$esc($row['certificate_number'] ?: '-').'</td><td>'.$esc($row['actor_name']).'</td><td>'.$esc($row['reason']).'</td></tr>';
        }
        $entries = '';
        foreach (($report['entries'] ?? []) as $entry) {
            $entries .= '<tr><td>'.$esc($entry['when']).'</td><td>'.$esc($entry['action_label']).'</td><td>'.$esc($entry['actor_name'] ?: 'System').'</td><td>'.$esc($entry['entity_type_label'] ?: '-').'</td><td>'.$esc($entry['certificate_number'] ?: ($entry['entity_id'] ?: '-')).'</td><td>'.$esc($entry['reason'] ?: '-').'</td><td>'.($entry['success'] ? 'Success' : 'Failed').'</td></tr>';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Certificate Audit Report - '.$esc($school['name']).'</title>'
            .'<style>body{font-family:Arial,sans-serif;font-size:11px;color:#111827;margin:20px;}h1{margin:0 0 4px;}h2{margin:18px 0 6px;font-size:14px;}table{width:100%;border-collapse:collapse;margin-bottom:14px;}th,td{border:1px solid #cbd5e1;padding:5px;text-align:left;vertical-align:top;}th{background:#f1f5f9;}.meta{color:#475569;font-size:10px;}</style></head><body>'
            .'<h1>'.$esc($school['name']).'</h1>'
            .'<div class="meta">'.$esc($school['address'] ?? '').'</div>'
            .'<h2>Certificate Management Audit Report</h2>'
            .'<p class="meta">Period: '.$esc($report['filters']['date_from'] ?? '').' to '.$esc($report['filters']['date_to'] ?? '').' | Generated: '.$esc($report['generated_at'] ?? '').'</p>'
            .'<p><strong>Total Actions:</strong> '.$esc($summary['total_actions'] ?? 0)
            .' | <strong>Success:</strong> '.$esc($summary['success_count'] ?? 0)
            .' | <strong>Failed:</strong> '.$esc($summary['failed_count'] ?? 0)
            .' | <strong>Unique Actors:</strong> '.$esc($summary['unique_actors'] ?? 0)
            .' | <strong>Certificates Touched:</strong> '.$esc($summary['unique_certificates'] ?? 0).'</p>'
            .'<h2>Action Breakdown</h2><table><thead><tr><th>Action</th><th>Count</th><th>Share</th></tr></thead><tbody>'.$actionRows.'</tbody></table>'
            .'<h2>Reasons &amp; Notes</h2><table><thead><tr><th>When</th><th>Action</th><th>Certificate / Ref</th><th>Actor</th><th>Reason / Details</th></tr></thead><tbody>'.($reasons ?: '<tr><td colspan="5">No reasons or notes recorded.</td></tr>').'</tbody></table>'
            .'<h2>Audit Trail Entries</h2><table><thead><tr><th>When</th><th>Action</th><th>Actor</th><th>Entity</th><th>Reference</th><th>Reason / Details</th><th>Status</th></tr></thead><tbody>'.($entries ?: '<tr><td colspan="7">No audit entries found in this period.</td></tr>').'</tbody></table>'
            .'<p class="meta">Audit log entries are append-only and hash-chained; they cannot be edited or deleted.</p>'
            .'</body></html>';
    }

    public function verifyChain(string $tenantId): array
    {
        $chain = $this->audit->verifyChain($tenantId);
        $base = $this->baseQuery($tenantId);

        return array_merge($chain, [
            'tenant_id' => $tenantId,
            'module' => 'certificate',
            'certificate_entries' => (clone $base)->count(),
            'latest_certificate_entry_at' => (clone $base)->max('created_at'),
            'latest_entry_hash' => (clone $base)->orderByDesc('created_at')->orderByDesc('id')->value('entry_hash'),
            'verified_at' => now()->toIso8601String(),
        ]);
    }
}
