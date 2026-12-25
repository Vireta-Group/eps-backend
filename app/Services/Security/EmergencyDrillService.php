<?php

namespace App\Services\Security;

use App\Models\EmergencyDrill;
use App\Models\EmergencyDrillActionItem;
use App\Models\EmergencyDrillCertificate;
use App\Models\EmergencyDrillEvaluation;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\EmergencyHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class EmergencyDrillService
{
    use EmergencyHelpers;

    public const ANNUAL_REQUIRED_DRILLS = 4;

    public const REMINDER_WINDOW_HOURS = 24;

    public function __construct(
        protected NotificationEngine $engine
    ) {
    }

    public function meta(): array
    {
        return [
            'drill_types' => EmergencyDrill::TYPES,
            'statuses' => EmergencyDrill::STATUSES,
            'issues' => EmergencyDrill::ISSUES,
            'action_item_statuses' => EmergencyDrillActionItem::STATUSES,
            'certificate_types' => EmergencyDrillCertificate::TYPES,
            'overall_ratings' => [
                1 => 'Poor',
                2 => 'Needs Improvement',
                3 => 'Satisfactory',
                4 => 'Good',
                5 => 'Excellent',
            ],
            'annual_requirement' => [
                'required_completed_drills' => self::ANNUAL_REQUIRED_DRILLS,
                'required_types' => ['fire', 'evacuation'],
                'note' => 'Minimum 4 completed drills per calendar year including at least one fire drill and one evacuation drill.',
            ],
            'reminder_window_hours' => self::REMINDER_WINDOW_HOURS,
            'participating_group_options' => ['all', 'students', 'staff', 'teachers', 'admin_staff', 'security_team', 'specific_building'],
            'default_metrics' => [
                'evacuation_time_seconds' => null,
                'assembly_completion_time_seconds' => null,
                'all_clear_signal_time_seconds' => null,
                'headcount_accuracy_percent' => null,
            ],
        ];
    }

    // ===== Drill Schedule CRUD =====

    public function listDrills(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EmergencyDrill::where('tenant_id', $tenantId)
            ->with(['coordinator', 'creator', 'updater', 'evaluation.evaluator', 'actionItems.responsibleUser']);
        if (! empty($filters['drill_type'])) {
            $query->where('drill_type', $filters['drill_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (array_key_exists('is_announced', $filters) && $filters['is_announced'] !== null && $filters['is_announced'] !== '') {
            $query->where('is_announced', filter_var($filters['is_announced'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['coordinator_id'])) {
            $query->where('coordinator_id', $filters['coordinator_id']);
        }
        if (! empty($filters['from'])) {
            $query->where('scheduled_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }
        if (! empty($filters['to'])) {
            $query->where('scheduled_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }
        if (! empty($filters['year'])) {
            $year = (int) $filters['year'];
            $query->whereBetween('scheduled_at', [
                Carbon::create($year, 1, 1)->startOfDay(),
                Carbon::create($year, 12, 31)->endOfDay(),
            ]);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($inner) use ($search) {
                $inner->where('drill_code', 'like', '%'.$search.'%')
                    ->orWhere('title', 'like', '%'.$search.'%')
                    ->orWhere('location', 'like', '%'.$search.'%')
                    ->orWhere('coordinator_name', 'like', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('scheduled_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (EmergencyDrill $drill) => $this->drillPayload($drill));

        return $paginator;
    }

    public function showDrill(string $tenantId, string $id): array
    {
        return $this->drillPayload($this->findEmergencyDrill($tenantId, $id), true);
    }

    protected function resolveDrillCoordinator(string $tenantId, array $data): array
    {
        $coordinatorId = $data['coordinator_id'] ?? null;
        $coordinatorName = $data['coordinator_name'] ?? null;
        if ($coordinatorId) {
            if (! Str::isUuid((string) $coordinatorId)) {
                $this->fail('coordinator_id', 'Invalid coordinator selected.');
            }
            $user = User::where('tenant_id', $tenantId)->find($coordinatorId);
            if (! $user) {
                $this->fail('coordinator_id', 'The selected coordinator does not exist.');
            }
            $coordinatorName = $coordinatorName ?: $this->emergencyDisplayName($user);
        }

        return [$coordinatorId, $coordinatorName];
    }

    protected function normalizeObserverList($observers): array
    {
        if (! is_array($observers)) {
            return [];
        }
        $rows = [];
        foreach ($observers as $observer) {
            if (is_string($observer) && trim($observer) !== '') {
                $rows[] = ['name' => trim($observer)];
            } elseif (is_array($observer) && ! empty($observer['name'])) {
                $rows[] = [
                    'name' => trim((string) $observer['name']),
                    'role' => $observer['role'] ?? null,
                ];
            }
        }

        return $rows;
    }

    public function createDrill(string $tenantId, array $data, User $actor): array
    {
        $scheduledAt = Carbon::parse($data['scheduled_at']);
        [$coordinatorId, $coordinatorName] = $this->resolveDrillCoordinator($tenantId, $data);
        $drill = EmergencyDrill::create([
            'tenant_id' => $tenantId,
            'drill_code' => $this->nextNumber(
                EmergencyDrill::class,
                $tenantId,
                'drill_code',
                'DRL-'.$scheduledAt->format('Y').'-'
            ),
            'drill_type' => $data['drill_type'],
            'title' => $data['title'] ?? (EmergencyDrill::TYPES[$data['drill_type']] ?? 'Emergency Drill'),
            'scheduled_at' => $scheduledAt,
            'is_announced' => (bool) ($data['is_announced'] ?? true),
            'coordinator_id' => $coordinatorId,
            'coordinator_name' => $coordinatorName,
            'observers' => $this->normalizeObserverList($data['observers'] ?? []),
            'expected_duration_minutes' => isset($data['expected_duration_minutes']) ? (int) $data['expected_duration_minutes'] : null,
            'participating_groups' => array_values(array_filter((array) ($data['participating_groups'] ?? []))),
            'location' => $data['location'] ?? null,
            'status' => 'scheduled',
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->drillPayload($drill->fresh(), true);
    }

    public function updateDrill(string $tenantId, string $id, array $data, User $actor): array
    {
        $drill = $this->findEmergencyDrill($tenantId, $id);
        if (in_array($drill->status, ['completed', 'cancelled', 'in_progress'], true)) {
            $this->fail('status', 'Only scheduled drills can be rescheduled or edited.');
        }
        if (array_key_exists('scheduled_at', $data) && $data['scheduled_at'] !== null) {
            $drill->scheduled_at = Carbon::parse($data['scheduled_at']);
            $drill->reminder_sent_at = null;
        }
        if (array_key_exists('drill_type', $data)) {
            $drill->drill_type = $data['drill_type'];
        }
        foreach (['title', 'location', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $drill->{$field} = $data[$field];
            }
        }
        if (array_key_exists('is_announced', $data)) {
            $drill->is_announced = (bool) $data['is_announced'];
            if (! $drill->is_announced) {
                $drill->reminder_sent_at = null;
            }
        }
        if (array_key_exists('coordinator_id', $data) || array_key_exists('coordinator_name', $data)) {
            [$coordinatorId, $coordinatorName] = $this->resolveDrillCoordinator($tenantId, [
                'coordinator_id' => array_key_exists('coordinator_id', $data) ? $data['coordinator_id'] : $drill->coordinator_id,
                'coordinator_name' => array_key_exists('coordinator_name', $data) ? $data['coordinator_name'] : $drill->coordinator_name,
            ]);
            $drill->coordinator_id = $coordinatorId;
            $drill->coordinator_name = $coordinatorName;
        }
        if (array_key_exists('observers', $data)) {
            $drill->observers = $this->normalizeObserverList($data['observers']);
        }
        if (array_key_exists('expected_duration_minutes', $data)) {
            $drill->expected_duration_minutes = $data['expected_duration_minutes'] !== null ? (int) $data['expected_duration_minutes'] : null;
        }
        if (array_key_exists('participating_groups', $data)) {
            $drill->participating_groups = array_values(array_filter((array) ($data['participating_groups'] ?? [])));
        }
        $drill->updated_by = $actor->id;
        $drill->save();

        return $this->drillPayload($drill->fresh(), true);
    }

    public function deleteDrill(string $tenantId, string $id): array
    {
        $drill = $this->findEmergencyDrill($tenantId, $id);
        if (! in_array($drill->status, ['scheduled', 'cancelled'], true)) {
            $this->fail('status', 'Only scheduled or cancelled drills can be deleted. Completed drills remain in history.');
        }
        $drill->delete();

        return ['deleted' => true];
    }

    // ===== Drill Reminder =====

    protected function drillReminderVariables(EmergencyDrill $drill, ?string $customMessage = null): array
    {
        $now = now();
        $typeLabel = EmergencyDrill::TYPES[$drill->drill_type] ?? $drill->drill_type;
        $groups = collect((array) ($drill->participating_groups ?? []))->map(fn ($g) => ucwords(str_replace('_', ' ', (string) $g)))->implode(', ');
        $message = $customMessage ?: 'Upcoming '.$typeLabel.' "'.($drill->title ?: $typeLabel).'" scheduled at '.$drill->scheduled_at->format('d M Y, h:i A').($drill->location ? ' at '.$drill->location : '').'.';

        return [
            'drill_code' => $drill->drill_code,
            'drill_type' => $drill->drill_type,
            'drill_type_label' => $typeLabel,
            'drill_title' => $drill->title ?: $typeLabel,
            'scheduled_date' => $drill->scheduled_at->format('d M Y'),
            'scheduled_time' => $drill->scheduled_at->format('h:i A'),
            'location' => $drill->location ?: 'School Campus',
            'coordinator' => $drill->coordinator_name ?: 'Drill Coordinator',
            'expected_duration' => $drill->expected_duration_minutes ? $drill->expected_duration_minutes.' minutes' : 'Not specified',
            'participating_groups' => $groups ?: 'All',
            'message' => $message,
            'subject' => 'Emergency Drill Reminder - '.($drill->title ?: $typeLabel),
            'school_name' => $this->emergencySchoolName($drill->tenant_id),
            'time' => $now->format('h:i A'),
            'date' => $now->format('d M Y'),
        ];
    }

    public function sendReminder(string $tenantId, string $id, array $data, User $actor): array
    {
        $drill = $this->findEmergencyDrill($tenantId, $id);
        if ($drill->status !== 'scheduled') {
            $this->fail('status', 'Only scheduled drills can receive a reminder.');
        }
        if (! $drill->is_announced) {
            $this->fail('is_announced', 'Reminders are not sent for unannounced drills.');
        }
        $variables = $this->drillReminderVariables($drill, $data['message'] ?? null);
        $result = $this->notifyEmergency($tenantId, 'emergency.drill_reminder', $variables, $this->emergencyStaffUserIds($tenantId));
        $drill->reminder_sent_at = now();
        $drill->save();

        return [
            'drill' => $this->drillPayload($drill->fresh()),
            'notification_result' => $result,
        ];
    }

    public function processReminders(?string $tenantId = null): array
    {
        $now = now();
        $query = EmergencyDrill::where('status', 'scheduled')
            ->where('is_announced', true)
            ->whereNull('reminder_sent_at')
            ->whereBetween('scheduled_at', [$now, $now->copy()->addHours(self::REMINDER_WINDOW_HOURS)]);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }
        $drills = $query->orderBy('scheduled_at')->get();
        $reminded = 0;
        $queued = 0;

        foreach ($drills as $drill) {
            $result = $this->notifyEmergency(
                $drill->tenant_id,
                'emergency.drill_reminder',
                $this->drillReminderVariables($drill),
                $this->emergencyStaffUserIds($drill->tenant_id)
            );
            $drill->reminder_sent_at = $now;
            $drill->save();
            $reminded++;
            $queued += (int) ($result['queued'] ?? 0);
        }

        return [
            'drills_reminded' => $reminded,
            'notifications_queued' => $queued,
        ];
    }

    // ===== Drill Execution =====

    public function startDrill(string $tenantId, string $id, User $actor): array
    {
        $drill = $this->findEmergencyDrill($tenantId, $id);
        if ($drill->status !== 'scheduled') {
            $this->fail('status', 'Only scheduled drills can be started.');
        }
        $drill->status = 'in_progress';
        $drill->started_at = now();
        $drill->updated_by = $actor->id;
        $drill->save();

        return $this->drillPayload($drill->fresh(), true);
    }

    public function completeDrill(string $tenantId, string $id, array $data, User $actor): array
    {
        $drill = $this->findEmergencyDrill($tenantId, $id);
        if ($drill->status === 'completed') {
            $this->fail('status', 'This drill is already completed.');
        }
        if ($drill->status === 'cancelled') {
            $this->fail('status', 'Cancelled drills cannot be completed.');
        }
        if ($drill->status !== 'in_progress') {
            $this->fail('status', 'Start the drill before marking it complete.');
        }
        $endedAt = ! empty($data['ended_at']) ? Carbon::parse($data['ended_at']) : now();
        if ($drill->started_at && $endedAt->lt($drill->started_at)) {
            $this->fail('ended_at', 'The end time cannot be before the start time.');
        }
        $drill->ended_at = $endedAt;
        $drill->actual_duration_minutes = isset($data['actual_duration_minutes'])
            ? (int) $data['actual_duration_minutes']
            : ($drill->started_at ? max(1, (int) round($drill->started_at->diffInMinutes($endedAt))) : null);
        foreach (['evacuation_time_seconds', 'assembly_completion_time_seconds', 'all_clear_signal_time_seconds'] as $field) {
            if (array_key_exists($field, $data)) {
                $drill->{$field} = $data[$field] !== null ? (int) $data[$field] : null;
            }
        }
        if (array_key_exists('headcount_accuracy_percent', $data)) {
            $drill->headcount_accuracy_percent = $data['headcount_accuracy_percent'] !== null ? (float) $data['headcount_accuracy_percent'] : null;
        }
        if (! empty($data['notes'])) {
            $drill->notes = $data['notes'];
        }
        $drill->status = 'completed';
        $drill->updated_by = $actor->id;
        $drill->save();

        return $this->drillPayload($drill->fresh(), true);
    }

    public function cancelDrill(string $tenantId, string $id, array $data, User $actor): array
    {
        $drill = $this->findEmergencyDrill($tenantId, $id);
        if (in_array($drill->status, ['completed', 'cancelled'], true)) {
            $this->fail('status', 'Only scheduled or in-progress drills can be cancelled.');
        }
        $reason = trim((string) ($data['cancellation_reason'] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('cancellation_reason', 'A cancellation reason is required.');
        }
        $drill->status = 'cancelled';
        $drill->cancellation_reason = $reason;
        $drill->updated_by = $actor->id;
        $drill->save();

        return $this->drillPayload($drill->fresh(), true);
    }

    // ===== Drill Evaluation & Action Items =====

    public function saveEvaluation(string $tenantId, string $drillId, array $data, User $actor): array
    {
        $drill = $this->findEmergencyDrill($tenantId, $drillId);
        if ($drill->status !== 'completed') {
            $this->fail('status', 'Only completed drills can be evaluated.');
        }
        $issues = array_values(array_filter((array) ($data['issues_observed'] ?? [])));
        foreach ($issues as $issue) {
            if (! array_key_exists((string) $issue, EmergencyDrill::ISSUES)) {
                $this->fail('issues_observed', 'Invalid issue observed selected.');
            }
        }
        $target = array_key_exists('target_evacuation_time_seconds', $data) && $data['target_evacuation_time_seconds'] !== null
            ? (int) $data['target_evacuation_time_seconds']
            : null;
        $variance = null;
        if ($target !== null && $drill->evacuation_time_seconds !== null) {
            $variance = (int) $drill->evacuation_time_seconds - $target;
        }
        $existing = EmergencyDrillEvaluation::where('tenant_id', $tenantId)->where('drill_id', $drill->id)->first();
        $evaluation = EmergencyDrillEvaluation::updateOrCreate(
            ['drill_id' => $drill->id],
            [
                'tenant_id' => $tenantId,
                'overall_rating' => (int) ($data['overall_rating'] ?? 3),
                'target_evacuation_time_seconds' => $target,
                'evacuation_time_vs_target_seconds' => $variance,
                'issues_observed' => $issues,
                'protocol_compliance_percent' => array_key_exists('protocol_compliance_percent', $data) && $data['protocol_compliance_percent'] !== null
                    ? (float) $data['protocol_compliance_percent']
                    : null,
                'areas_of_improvement' => $data['areas_of_improvement'] ?? null,
                'recommendations' => $data['recommendations'] ?? null,
                'evaluated_by' => $actor->id,
                'evaluated_at' => now(),
                'created_by' => $existing->created_by ?? $actor->id,
                'updated_by' => $actor->id,
            ]
        );

        return [
            'drill' => $this->drillPayload($drill->fresh(), true),
            'evaluation' => $this->drillEvaluationPayload($evaluation->fresh()),
        ];
    }

    public function createActionItem(string $tenantId, string $drillId, array $data, User $actor): array
    {
        $drill = $this->findEmergencyDrill($tenantId, $drillId);
        $drill->loadMissing('evaluation');
        $responsibleUserId = $this->resolveResponsibleUser($tenantId, $data['responsible_user_id'] ?? null);
        $status = $data['status'] ?? 'pending';
        if (! in_array($status, EmergencyDrillActionItem::STATUSES, true)) {
            $this->fail('status', 'Invalid action item status.');
        }
        $item = EmergencyDrillActionItem::create([
            'tenant_id' => $tenantId,
            'drill_id' => $drill->id,
            'evaluation_id' => $data['evaluation_id'] ?? $drill->evaluation?->id,
            'action_item' => $data['action_item'],
            'responsible_person' => $data['responsible_person'] ?? null,
            'responsible_user_id' => $responsibleUserId,
            'deadline' => $data['deadline'] ?? null,
            'status' => $status,
            'completed_at' => $status === 'completed' ? now() : null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        return $this->drillActionItemPayload($item->fresh());
    }

    protected function resolveResponsibleUser(string $tenantId, $userId): ?string
    {
        if (! $userId) {
            return null;
        }
        if (! Str::isUuid((string) $userId) || ! User::where('tenant_id', $tenantId)->where('id', $userId)->exists()) {
            $this->fail('responsible_user_id', 'The selected responsible person does not exist.');
        }

        return (string) $userId;
    }

    public function updateActionItem(string $tenantId, string $drillId, string $itemId, array $data): array
    {
        $drill = $this->findEmergencyDrill($tenantId, $drillId);
        $item = $this->findActionItem($tenantId, $drill->id, $itemId);
        if (array_key_exists('status', $data)) {
            if (! in_array($data['status'], EmergencyDrillActionItem::STATUSES, true)) {
                $this->fail('status', 'Invalid action item status.');
            }
            $item->status = $data['status'];
            $item->completed_at = $item->status === 'completed' ? ($item->completed_at ?? now()) : null;
        }
        foreach (['action_item', 'responsible_person', 'deadline', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $item->{$field} = $data[$field];
            }
        }
        if (array_key_exists('responsible_user_id', $data)) {
            $item->responsible_user_id = $this->resolveResponsibleUser($tenantId, $data['responsible_user_id']);
        }
        $item->save();

        return $this->drillActionItemPayload($item->fresh());
    }

    protected function findActionItem(string $tenantId, string $drillId, string $itemId): EmergencyDrillActionItem
    {
        if (! Str::isUuid($itemId)) {
            abort(404);
        }
        $item = EmergencyDrillActionItem::where('tenant_id', $tenantId)
            ->where('drill_id', $drillId)
            ->find($itemId);
        if (! $item) {
            abort(404);
        }

        return $item;
    }

    public function deleteActionItem(string $tenantId, string $drillId, string $itemId): array
    {
        $drill = $this->findEmergencyDrill($tenantId, $drillId);
        $item = $this->findActionItem($tenantId, $drill->id, $itemId);
        $item->delete();

        return ['deleted' => true];
    }

    // ===== Drill History, Trend, Compliance =====

    public function history(string $tenantId, array $filters = [], int $perPage = 25): array
    {
        $drills = $this->listDrills($tenantId, $filters, $perPage);
        $all = EmergencyDrill::where('tenant_id', $tenantId)->with('evaluation')->get();
        $completed = $all->where('status', 'completed');
        $evaluations = $completed->pluck('evaluation')->filter();

        return [
            'summary' => [
                'total_drills' => $all->count(),
                'completed' => $completed->count(),
                'scheduled' => $all->where('status', 'scheduled')->count(),
                'in_progress' => $all->where('status', 'in_progress')->count(),
                'cancelled' => $all->where('status', 'cancelled')->count(),
                'announced' => $all->where('is_announced', true)->count(),
                'unannounced' => $all->where('is_announced', false)->count(),
                'average_rating' => $evaluations->count() ? round((float) $evaluations->avg('overall_rating'), 2) : null,
                'average_protocol_compliance_percent' => $evaluations->whereNotNull('protocol_compliance_percent')->count()
                    ? round((float) $evaluations->whereNotNull('protocol_compliance_percent')->avg('protocol_compliance_percent'), 2)
                    : null,
                'average_evacuation_time_seconds' => $completed->whereNotNull('evacuation_time_seconds')->count()
                    ? (int) round((float) $completed->whereNotNull('evacuation_time_seconds')->avg('evacuation_time_seconds'))
                    : null,
                'average_headcount_accuracy_percent' => $completed->whereNotNull('headcount_accuracy_percent')->count()
                    ? round((float) $completed->whereNotNull('headcount_accuracy_percent')->avg('headcount_accuracy_percent'), 2)
                    : null,
                'pending_action_items' => EmergencyDrillActionItem::where('tenant_id', $tenantId)->where('status', '!=', 'completed')->count(),
                'overdue_action_items' => EmergencyDrillActionItem::where('tenant_id', $tenantId)
                    ->where('status', '!=', 'completed')
                    ->whereNotNull('deadline')
                    ->where('deadline', '<', now()->toDateString())
                    ->count(),
                'certificates_issued' => EmergencyDrillCertificate::where('tenant_id', $tenantId)->count(),
            ],
            'drills' => $drills,
        ];
    }

    protected function drillYearSummary(string $tenantId, int $year): array
    {
        $start = Carbon::create($year, 1, 1)->startOfDay();
        $end = Carbon::create($year, 12, 31)->endOfDay();
        $drills = EmergencyDrill::where('tenant_id', $tenantId)
            ->where(function ($inner) use ($start, $end) {
                $inner->whereBetween('scheduled_at', [$start, $end])
                    ->orWhereBetween('ended_at', [$start, $end]);
            })
            ->with('evaluation')
            ->get();
        $completed = $drills->where('status', 'completed');
        $evaluations = $completed->pluck('evaluation')->filter();
        $byType = [];
        foreach (EmergencyDrill::TYPES as $type => $label) {
            $byType[$type] = [
                'drill_type' => $type,
                'label' => $label,
                'total' => $drills->where('drill_type', $type)->count(),
                'completed' => $completed->where('drill_type', $type)->count(),
            ];
        }
        $evac = $completed->whereNotNull('evacuation_time_seconds');

        return [
            'year' => $year,
            'total_scheduled' => $drills->count(),
            'completed' => $completed->count(),
            'cancelled' => $drills->where('status', 'cancelled')->count(),
            'average_rating' => $evaluations->count() ? round((float) $evaluations->avg('overall_rating'), 2) : null,
            'average_protocol_compliance_percent' => $evaluations->whereNotNull('protocol_compliance_percent')->count()
                ? round((float) $evaluations->whereNotNull('protocol_compliance_percent')->avg('protocol_compliance_percent'), 2)
                : null,
            'average_evacuation_time_seconds' => $evac->count() ? (int) round((float) $evac->avg('evacuation_time_seconds')) : null,
            'average_headcount_accuracy_percent' => $completed->whereNotNull('headcount_accuracy_percent')->count()
                ? round((float) $completed->whereNotNull('headcount_accuracy_percent')->avg('headcount_accuracy_percent'), 2)
                : null,
            'by_type' => array_values($byType),
        ];
    }

    public function trend(string $tenantId, ?int $years = 5): array
    {
        $currentYear = (int) now()->year;
        $years = max(2, min(10, $years ?: 5));
        $rows = [];
        for ($y = $currentYear - $years + 1; $y <= $currentYear; $y++) {
            $rows[] = $this->drillYearSummary($tenantId, $y);
        }
        $withCompleted = array_values(array_filter($rows, fn ($row) => $row['completed'] > 0 || $row['total_scheduled'] > 0));
        $latest = $withCompleted ? end($withCompleted) : null;
        $previous = count($withCompleted) > 1 ? $withCompleted[count($withCompleted) - 2] : null;
        $ratingChange = ($latest && $previous && $latest['average_rating'] !== null && $previous['average_rating'] !== null)
            ? round($latest['average_rating'] - $previous['average_rating'], 2)
            : null;
        $complianceChange = ($latest && $previous && $latest['average_protocol_compliance_percent'] !== null && $previous['average_protocol_compliance_percent'] !== null)
            ? round($latest['average_protocol_compliance_percent'] - $previous['average_protocol_compliance_percent'], 2)
            : null;

        return [
            'generated_at' => now()->toIso8601String(),
            'years' => $rows,
            'latest_year' => $latest,
            'previous_year' => $previous,
            'rating_change' => $ratingChange,
            'compliance_change' => $complianceChange,
            'direction' => match (true) {
                $ratingChange === null && $complianceChange === null => 'insufficient_data',
                (($ratingChange ?? 0) > 0) || (($ratingChange ?? 0) === 0 && ($complianceChange ?? 0) > 0) => 'improving',
                (($ratingChange ?? 0) < 0) || (($complianceChange ?? 0) < 0) => 'declining',
                default => 'stable',
            },
        ];
    }

    public function complianceData(string $tenantId, ?int $year = null): array
    {
        $year = $year ?: (int) now()->year;
        $start = Carbon::create($year, 1, 1)->startOfDay();
        $end = Carbon::create($year, 12, 31)->endOfDay();
        $completed = EmergencyDrill::where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->where(function ($inner) use ($start, $end) {
                $inner->whereBetween('ended_at', [$start, $end])
                    ->orWhere(function ($fallback) use ($start, $end) {
                        $fallback->whereNull('ended_at')->whereBetween('scheduled_at', [$start, $end]);
                    });
            })
            ->orderByDesc('ended_at')
            ->orderByDesc('scheduled_at')
            ->get();
        $countsByType = [];
        foreach (array_keys(EmergencyDrill::TYPES) as $type) {
            $countsByType[$type] = $completed->where('drill_type', $type)->count();
        }
        $completedCount = $completed->count();
        $hasFire = $countsByType['fire'] >= 1;
        $hasEvacuation = $countsByType['evacuation'] >= 1;
        $missing = [];
        if ($completedCount < self::ANNUAL_REQUIRED_DRILLS) {
            $missing[] = (self::ANNUAL_REQUIRED_DRILLS - $completedCount).' more completed drill(s) required';
        }
        if (! $hasFire) {
            $missing[] = 'At least one fire drill required';
        }
        if (! $hasEvacuation) {
            $missing[] = 'At least one evacuation drill required';
        }
        $requirementsMet = $completedCount >= self::ANNUAL_REQUIRED_DRILLS && $hasFire && $hasEvacuation;
        $certificates = EmergencyDrillCertificate::where('tenant_id', $tenantId)
            ->where('year', $year)
            ->where('certificate_type', 'annual_compliance')
            ->orderByDesc('issued_at')
            ->get()
            ->map(fn (EmergencyDrillCertificate $cert) => $this->drillCertificatePayload($cert))
            ->all();

        return [
            'year' => $year,
            'required_completed_drills' => self::ANNUAL_REQUIRED_DRILLS,
            'completed_drills' => $completedCount,
            'fire_drills_completed' => $countsByType['fire'],
            'evacuation_drills_completed' => $countsByType['evacuation'],
            'has_fire_drill' => $hasFire,
            'has_evacuation_drill' => $hasEvacuation,
            'counts_by_type' => $countsByType,
            'requirements_met' => $requirementsMet,
            'compliance_status' => $requirementsMet ? 'compliant' : 'non_compliant',
            'missing_requirements' => $missing,
            'completed_list' => $completed->map(fn (EmergencyDrill $drill) => [
                'id' => $drill->id,
                'drill_code' => $drill->drill_code,
                'drill_type' => $drill->drill_type,
                'drill_type_label' => EmergencyDrill::TYPES[$drill->drill_type] ?? $drill->drill_type,
                'title' => $drill->title,
                'scheduled_at' => $drill->scheduled_at?->toIso8601String(),
                'ended_at' => $drill->ended_at?->toIso8601String(),
                'evacuation_time_seconds' => $drill->evacuation_time_seconds,
                'headcount_accuracy_percent' => $drill->headcount_accuracy_percent,
            ])->all(),
            'annual_compliance_certificates' => $certificates,
        ];
    }

    public function compliance(string $tenantId, ?int $year = null): array
    {
        return $this->complianceData($tenantId, $year);
    }

    public function yearComparison(string $tenantId, ?int $year = null): array
    {
        $year = $year ?: (int) now()->year;
        $previousYear = $year - 1;
        $current = $this->drillYearSummary($tenantId, $year);
        $previous = $this->drillYearSummary($tenantId, $previousYear);
        $currentCompliance = $this->complianceData($tenantId, $year);
        $previousCompliance = $this->complianceData($tenantId, $previousYear);

        return [
            'generated_at' => now()->toIso8601String(),
            'current' => $current + ['requirements_met' => $currentCompliance['requirements_met'], 'compliance_status' => $currentCompliance['compliance_status']],
            'previous' => $previous + ['requirements_met' => $previousCompliance['requirements_met'], 'compliance_status' => $previousCompliance['compliance_status']],
            'changes' => [
                'completed_delta' => $current['completed'] - $previous['completed'],
                'total_scheduled_delta' => $current['total_scheduled'] - $previous['total_scheduled'],
                'rating_delta' => ($current['average_rating'] !== null && $previous['average_rating'] !== null)
                    ? round($current['average_rating'] - $previous['average_rating'], 2)
                    : null,
                'compliance_percent_delta' => ($current['average_protocol_compliance_percent'] !== null && $previous['average_protocol_compliance_percent'] !== null)
                    ? round($current['average_protocol_compliance_percent'] - $previous['average_protocol_compliance_percent'], 2)
                    : null,
                'evacuation_time_delta_seconds' => ($current['average_evacuation_time_seconds'] !== null && $previous['average_evacuation_time_seconds'] !== null)
                    ? $current['average_evacuation_time_seconds'] - $previous['average_evacuation_time_seconds']
                    : null,
            ],
        ];
    }

    protected function esc($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function authorityReport(string $tenantId, array $filters = [], ?User $actor = null): array
    {
        if (empty($filters['from']) && empty($filters['to'])) {
            $from = now()->startOfYear();
            $to = now()->endOfYear();
        } else {
            [$from, $to] = $this->emergencyPeriodRange($filters, 365);
        }
        $drills = EmergencyDrill::where('tenant_id', $tenantId)
            ->whereBetween('scheduled_at', [$from, $to])
            ->with(['evaluation', 'coordinator', 'actionItems'])
            ->orderBy('scheduled_at')
            ->get();
        $completed = $drills->where('status', 'completed');
        $byType = collect(EmergencyDrill::TYPES)->map(fn ($label, $type) => [
            'drill_type' => $type,
            'label' => $label,
            'total' => $drills->where('drill_type', $type)->count(),
            'completed' => $completed->where('drill_type', $type)->count(),
        ])->values()->all();
        $compliance = $this->complianceData($tenantId, (int) $to->year);
        $summary = [
            'total_drills' => $drills->count(),
            'completed' => $completed->count(),
            'cancelled' => $drills->where('status', 'cancelled')->count(),
            'scheduled' => $drills->where('status', 'scheduled')->count(),
            'announced' => $drills->where('is_announced', true)->count(),
            'unannounced' => $drills->where('is_announced', false)->count(),
            'evaluations_completed' => $drills->pluck('evaluation')->filter()->count(),
            'average_rating' => $drills->pluck('evaluation')->filter()->count()
                ? round((float) $drills->pluck('evaluation')->filter()->avg('overall_rating'), 2)
                : null,
            'pending_action_items' => $drills->pluck('actionItems')->flatten()->where('status', '!=', 'completed')->count(),
            'annual_requirements_met' => $compliance['requirements_met'],
            'compliance_status' => $compliance['compliance_status'],
        ];
        $rows = $drills->map(function (EmergencyDrill $drill) {
            $payload = $this->drillPayload($drill);
            $payload['evaluation_rating'] = $drill->evaluation?->overall_rating;
            $payload['protocol_compliance_percent'] = $drill->evaluation?->protocol_compliance_percent;

            return $payload;
        })->all();
        $html = $this->authorityReportHtml($tenantId, $from, $to, $summary, $byType, $rows, $compliance);

        return [
            'document_type' => 'emergency_drill_authority_report',
            'title' => 'Emergency Drill Authority Submission Report',
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'generated_at' => now()->toIso8601String(),
            'prepared_by' => $actor ? $this->emergencyDisplayName($actor) : null,
            'summary' => $summary,
            'by_type' => $byType,
            'compliance' => [
                'year' => $compliance['year'],
                'required_completed_drills' => $compliance['required_completed_drills'],
                'completed_drills' => $compliance['completed_drills'],
                'fire_drills_completed' => $compliance['fire_drills_completed'],
                'evacuation_drills_completed' => $compliance['evacuation_drills_completed'],
                'requirements_met' => $compliance['requirements_met'],
                'compliance_status' => $compliance['compliance_status'],
                'missing_requirements' => $compliance['missing_requirements'],
            ],
            'drills' => $rows,
            'print_html' => $html,
        ];
    }

    protected function authorityReportHtml(
        string $tenantId,
        Carbon $from,
        Carbon $to,
        array $summary,
        array $byType,
        array $rows,
        array $compliance
    ): string {
        $e = fn ($value) => $this->esc($value);
        $school = $e($this->emergencySchoolName($tenantId));
        $title = 'Emergency Drill Authority Submission Report';
        $style = 'body{font-family:Arial,sans-serif;margin:24px;color:#111}h1{margin:0 0 4px;color:#0f766e}h2{margin-top:20px;border-bottom:2px solid #0f766e;padding-bottom:4px;font-size:16px}table{width:100%;border-collapse:collapse;margin-top:8px;font-size:12px}th,td{border:1px solid #d1d5db;padding:6px;text-align:left;vertical-align:top}th{background:#f3f4f6}.meta{background:#f9fafb;border:1px solid #e5e7eb;padding:8px;border-radius:6px;font-size:12px}.badge{display:inline-block;padding:2px 8px;border-radius:4px;color:#fff;background:#0f766e;font-size:11px;margin-left:6px}.badge.fail{background:#b91c1c}.kv{display:flex;flex-wrap:wrap;gap:10px 25px;font-size:12px;margin-top:6px}.kv span strong{color:#374151}';
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$title.'</title><style>'.$style.'</style></head><body>';
        $html .= '<h1>'.$title.'</h1>';
        $html .= '<div class="meta"><strong>'.$school.'</strong><br>Period: '.$e($from->format('d M Y')).' to '.$e($to->format('d M Y')).' | Generated: '.$e(now()->format('d M Y H:i')).'<br>Annual requirement ('.$e($compliance['year']).'): '.$e(ucwords(str_replace('_', ' ', $compliance['compliance_status']))).'</div>';
        $html .= '<h2>Executive Summary</h2><div class="kv">';
        foreach ([
            'Total Drills' => $summary['total_drills'],
            'Completed' => $summary['completed'],
            'Cancelled' => $summary['cancelled'],
            'Scheduled' => $summary['scheduled'],
            'Announced' => $summary['announced'],
            'Unannounced' => $summary['unannounced'],
            'Evaluations Completed' => $summary['evaluations_completed'],
            'Average Rating' => $summary['average_rating'] !== null ? $summary['average_rating'].' / 5' : '-',
            'Pending Action Items' => $summary['pending_action_items'],
            'Annual Requirement' => $summary['annual_requirements_met'] ? 'MET' : 'NOT MET',
        ] as $label => $value) {
            $html .= '<span><strong>'.$e($label).':</strong> '.$e($value).'</span>';
        }
        $html .= '</div>';
        if (! empty($compliance['missing_requirements'])) {
            $html .= '<p><strong>Missing Requirements:</strong> '.$e(implode('; ', $compliance['missing_requirements'])).'</p>';
        }
        $html .= '<h2>Drill Type Breakdown</h2><table><thead><tr><th>Drill Type</th><th>Total</th><th>Completed</th></tr></thead><tbody>';
        foreach ($byType as $row) {
            $html .= '<tr><td>'.$e($row['label']).'</td><td>'.$e($row['total']).'</td><td>'.$e($row['completed']).'</td></tr>';
        }
        $html .= '</tbody></table>';
        $html .= '<h2>Drill Records</h2><table><thead><tr><th>Code</th><th>Date</th><th>Type</th><th>Title</th><th>Status</th><th>Coordinator</th><th>Evacuation (s)</th><th>Headcount %</th><th>Rating</th></tr></thead><tbody>';
        if (! $rows) {
            $html .= '<tr><td colspan="9">No drills scheduled in this period.</td></tr>';
        }
        foreach ($rows as $row) {
            $html .= '<tr><td>'.$e($row['drill_code']).'</td><td>'.$e($row['scheduled_at'] ? Carbon::parse($row['scheduled_at'])->format('d M Y H:i') : '-').'</td>'
                .'<td>'.$e($row['drill_type_label']).'</td><td>'.$e($row['title'] ?? '-').'</td><td>'.$e($row['status_label'] ?? $row['status']).'</td>'
                .'<td>'.$e($row['coordinator_display_name'] ?? '-').'</td><td>'.$e($row['evacuation_time_seconds'] ?? '-').'</td>'
                .'<td>'.$e($row['headcount_accuracy_percent'] ?? '-').'</td><td>'.$e($row['evaluation_rating'] ?? '-').'</td></tr>';
        }
        $html .= '</tbody></table></body></html>';

        return $html;
    }

    // ===== Certificates =====

    public function generateCertificate(string $tenantId, array $data, User $actor): array
    {
        $type = $data['certificate_type'];
        if (! array_key_exists($type, EmergencyDrillCertificate::TYPES)) {
            $this->fail('certificate_type', 'Invalid certificate type.');
        }
        if ($type === 'drill_completion') {
            if (empty($data['drill_id'])) {
                $this->fail('drill_id', 'Please select a completed drill for the completion certificate.');
            }
            $drill = $this->findEmergencyDrill($tenantId, (string) $data['drill_id']);
            if ($drill->status !== 'completed') {
                $this->fail('drill_id', 'Only completed drills can receive a completion certificate.');
            }
            $year = (int) ($drill->ended_at ?? $drill->scheduled_at)->year;
            $payload = $this->drillPayload($drill, true);
            $payload['issued_for'] = 'drill_completion';
            $title = $data['title'] ?? ('Drill Completion Certificate - '.($drill->title ?: (EmergencyDrill::TYPES[$drill->drill_type] ?? 'Drill')));
            $recipient = $data['recipient_name'] ?? $this->emergencySchoolName($tenantId);
            $certificate = EmergencyDrillCertificate::create([
                'tenant_id' => $tenantId,
                'drill_id' => $drill->id,
                'certificate_number' => $this->nextNumber(
                    EmergencyDrillCertificate::class,
                    $tenantId,
                    'certificate_number',
                    'DRC-'.$year.'-'
                ),
                'certificate_type' => $type,
                'year' => $year,
                'title' => $title,
                'recipient_name' => $recipient,
                'payload' => $payload,
                'issued_at' => now(),
                'issued_by' => $actor->id,
            ]);

            return $this->drillCertificatePayload($certificate->fresh());
        }

        $year = (int) ($data['year'] ?? now()->year);
        $compliance = $this->complianceData($tenantId, $year);
        if (! $compliance['requirements_met']) {
            $this->fail('year', 'Annual drill requirements for '.$year.' are not yet met. Missing: '.implode('; ', $compliance['missing_requirements']));
        }
        $title = $data['title'] ?? ('Annual Emergency Drill Compliance Certificate - '.$year);
        $recipient = $data['recipient_name'] ?? $this->emergencySchoolName($tenantId);
        $certificate = EmergencyDrillCertificate::create([
            'tenant_id' => $tenantId,
            'drill_id' => null,
            'certificate_number' => $this->nextNumber(
                EmergencyDrillCertificate::class,
                $tenantId,
                'certificate_number',
                'CMP-'.$year.'-'
            ),
            'certificate_type' => $type,
            'year' => $year,
            'title' => $title,
            'recipient_name' => $recipient,
            'payload' => $compliance,
            'issued_at' => now(),
            'issued_by' => $actor->id,
        ]);

        return $this->drillCertificatePayload($certificate->fresh());
    }

    public function listCertificates(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EmergencyDrillCertificate::where('tenant_id', $tenantId)->with(['drill', 'issuer']);
        if (! empty($filters['certificate_type'])) {
            $query->where('certificate_type', $filters['certificate_type']);
        }
        if (! empty($filters['year'])) {
            $query->where('year', (int) $filters['year']);
        }
        if (! empty($filters['drill_id'])) {
            $query->where('drill_id', $filters['drill_id']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($inner) use ($search) {
                $inner->where('certificate_number', 'like', '%'.$search.'%')
                    ->orWhere('title', 'like', '%'.$search.'%')
                    ->orWhere('recipient_name', 'like', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('issued_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (EmergencyDrillCertificate $cert) => $this->drillCertificatePayload($cert));

        return $paginator;
    }

    protected function findCertificate(string $tenantId, string $id): EmergencyDrillCertificate
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $certificate = EmergencyDrillCertificate::where('tenant_id', $tenantId)->find($id);
        if (! $certificate) {
            abort(404);
        }

        return $certificate;
    }

    public function showCertificate(string $tenantId, string $id): array
    {
        return $this->drillCertificatePayload($this->findCertificate($tenantId, $id));
    }

    public function certificatePrint(string $tenantId, string $id): array
    {
        $certificate = $this->findCertificate($tenantId, $id);
        $payload = $this->drillCertificatePayload($certificate);
        $html = $this->certificateHtml($tenantId, $certificate, $payload);

        return [
            'certificate' => $payload,
            'print_html' => $html,
        ];
    }

    protected function certificateHtml(string $tenantId, EmergencyDrillCertificate $certificate, array $payload): string
    {
        $e = fn ($value) => $this->esc($value);
        $school = $e($this->emergencySchoolName($tenantId));
        $isCompliance = $certificate->certificate_type === 'annual_compliance';
        $accent = $isCompliance ? '#1d4ed8' : '#0f766e';
        $body = $isCompliance
            ? 'This certifies that the school has successfully fulfilled the annual emergency drill requirements for the year '.$certificate->year
                .' with '.($payload['payload']['completed_drills'] ?? 0).' completed drill(s), including fire and evacuation drills.'
            : 'This certifies the successful completion of the '.($payload['drill_type_label'] ?? 'Emergency Drill').' conducted on '
                .($payload['ended_at'] ? Carbon::parse($payload['ended_at'])->format('d M Y') : Carbon::parse($payload['scheduled_at'])->format('d M Y'))
                .($payload['location'] ? ' at '.$payload['location'] : '').'.';
        $detailRows = '';
        if ($isCompliance) {
            $details = [
                'Year' => $certificate->year,
                'Completed Drills' => $payload['payload']['completed_drills'] ?? 0,
                'Fire Drills' => $payload['payload']['fire_drills_completed'] ?? 0,
                'Evacuation Drills' => $payload['payload']['evacuation_drills_completed'] ?? 0,
                'Compliance Status' => 'Compliant',
            ];
        } else {
            $details = [
                'Drill Code' => $payload['drill_code'] ?? '-',
                'Drill Type' => $payload['drill_type_label'] ?? '-',
                'Evacuation Time' => isset($payload['evacuation_time_seconds']) && $payload['evacuation_time_seconds'] !== null
                    ? $payload['evacuation_time_seconds'].' seconds'
                    : '-',
                'Headcount Accuracy' => isset($payload['headcount_accuracy_percent']) && $payload['headcount_accuracy_percent'] !== null
                    ? $payload['headcount_accuracy_percent'].'%'
                    : '-',
                'Overall Rating' => $payload['evaluation']['overall_rating'] ?? '-',
            ];
        }
        foreach ($details as $label => $value) {
            $detailRows .= '<tr><td style="font-weight:bold;width:38%">'.$e($label).'</td><td>'.$e($value).'</td></tr>';
        }
        $style = 'body{font-family:Georgia,serif;margin:0;padding:30px;background:#f3f4f6;color:#111}.certificate{max-width:820px;margin:0 auto;background:#fff;border:8px double '.$accent.';padding:36px;text-align:center}.school{font-size:16px;letter-spacing:1px;text-transform:uppercase;color:#374151}h1{color:'.$accent.';font-size:30px;margin:16px 0 8px;font-family:Arial,sans-serif}.type{color:#6b7280;font-size:13px;margin-bottom:20px}.recipient{font-size:24px;font-weight:bold;margin:14px 0;color:#111}.body{font-size:15px;line-height:1.7;margin:16px 24px}.details{width:100%;max-width:520px;margin:18px auto;border-collapse:collapse;font-size:13px;font-family:Arial,sans-serif}.details td{border:1px solid #d1d5db;padding:8px;text-align:left}.footer{display:flex;justify-content:space-between;margin-top:44px;font-size:12px;font-family:Arial,sans-serif;color:#374151}.line{border-top:1px solid #111;padding-top:5px;min-width:190px}';
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$e($certificate->title ?: 'Emergency Drill Certificate').'</title><style>'.$style.'</style></head><body><div class="certificate">';
        $html .= '<div class="school">'.$school.'</div>';
        $html .= '<h1>Certificate of Achievement</h1>';
        $html .= '<div class="type">'.$e($payload['certificate_type_label'] ?? 'Emergency Drill Certificate').'</div>';
        $html .= '<div class="body">This is to certify that</div>';
        $html .= '<div class="recipient">'.$e($certificate->recipient_name ?: $this->emergencySchoolName($tenantId)).'</div>';
        $html .= '<p class="body">'.$e($body).'</p>';
        $html .= '<table class="details">'.$detailRows.'</table>';
        $html .= '<table class="details"><tr><td style="font-weight:bold;width:38%">Certificate Number</td><td>'.$e($certificate->certificate_number).'</td></tr>'
            .'<tr><td style="font-weight:bold">Issue Date</td><td>'.$e($certificate->issued_at?->format('d M Y')).'</td></tr></table>';
        $html .= '<div class="footer"><div class="line">Coordinator / Principal Signature</div><div class="line">Issued by: '.$e($payload['issued_by_name'] ?? 'School Administration').'</div></div>';
        $html .= '</div></body></html>';

        return $html;
    }
}
