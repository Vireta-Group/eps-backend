<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventTask;
use App\Models\EventTaskDependency;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventTaskService
{
    public function __construct(
        protected NotificationEngine $notifications
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public function list(Event $event, array $filters = []): array
    {
        $query = EventTask::where('event_id', $event->id)
            ->with(['dependencies', 'dependents'])
            ->orderBy('sort_order')
            ->orderByRaw("CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")
            ->orderBy('due_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (! empty($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }
        if (! empty($filters['assigned_to_id'])) {
            $query->where('assigned_to_id', $filters['assigned_to_id']);
        }
        if (! empty($filters['assigned_to_type'])) {
            $query->where('assigned_to_type', $filters['assigned_to_type']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%')
                    ->orWhere('assigned_to_name', 'like', '%'.$search.'%');
            });
        }

        return $query->get()->map(fn (EventTask $task) => $this->payload($task))->values()->all();
    }

    public function board(Event $event, string $view = 'kanban', array $filters = []): array
    {
        $tasks = $this->list($event, $filters);
        $summary = $this->summaryFromPayloads($tasks);

        if ($view === 'kanban') {
            $columns = [];
            foreach (EventTask::STATUSES as $status) {
                $columns[$status] = [
                    'status' => $status,
                    'label' => $this->statusLabel($status),
                    'count' => 0,
                    'tasks' => [],
                ];
            }
            foreach ($tasks as $task) {
                $columns[$task['status']]['tasks'][] = $task;
                $columns[$task['status']]['count']++;
            }

            return [
                'view' => 'kanban',
                'columns' => array_values($columns),
                'summary' => $summary,
            ];
        }

        if ($view === 'calendar') {
            $groups = [];
            foreach ($tasks as $task) {
                $key = $task['due_at'] ? substr($task['due_at'], 0, 10) : 'unscheduled';
                if (! isset($groups[$key])) {
                    $groups[$key] = ['date' => $key === 'unscheduled' ? null : $key, 'count' => 0, 'tasks' => []];
                }
                $groups[$key]['tasks'][] = $task;
                $groups[$key]['count']++;
            }
            ksort($groups);

            return [
                'view' => 'calendar',
                'days' => array_values($groups),
                'summary' => $summary,
            ];
        }

        return [
            'view' => 'list',
            'tasks' => $tasks,
            'summary' => $summary,
        ];
    }

    private function summaryFromPayloads(array $tasks): array
    {
        $total = count($tasks);
        $counts = array_fill_keys(EventTask::STATUSES, 0);
        $overdue = 0;
        $blockedByDependency = 0;

        foreach ($tasks as $task) {
            $counts[$task['status']] = ($counts[$task['status']] ?? 0) + 1;
            if ($task['is_overdue']) {
                $overdue++;
            }
            if ($task['is_blocked_by_dependency']) {
                $blockedByDependency++;
            }
        }

        $activeTotal = $total - $counts[EventTask::STATUS_CANCELLED];

        return [
            'total' => $total,
            'by_status' => $counts,
            'completed' => $counts[EventTask::STATUS_COMPLETED],
            'in_progress' => $counts[EventTask::STATUS_IN_PROGRESS],
            'blocked' => $counts[EventTask::STATUS_BLOCKED],
            'not_started' => $counts[EventTask::STATUS_NOT_STARTED],
            'cancelled' => $counts[EventTask::STATUS_CANCELLED],
            'overdue' => $overdue,
            'blocked_by_dependency' => $blockedByDependency,
            'progress_percent' => $activeTotal > 0
                ? round(($counts[EventTask::STATUS_COMPLETED] / $activeTotal) * 100, 2)
                : 0.0,
        ];
    }

    public function show(EventTask $task): array
    {
        return $this->payload($task->loadMissing(['dependencies', 'dependents']));
    }

    public function createTask(Event $event, User $actor, array $data): EventTask
    {
        $task = DB::transaction(function () use ($event, $actor, $data) {
            $assigned = $this->resolveAssignment($event, $data);

            $task = EventTask::create([
                'tenant_id' => $event->tenant_id,
                'event_id' => $event->id,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'category' => $data['category'] ?? EventTask::CATEGORY_PRE,
                'priority' => $data['priority'] ?? EventTask::PRIORITY_MEDIUM,
                'assigned_to_type' => $assigned['type'],
                'assigned_to_id' => $assigned['id'],
                'assigned_to_name' => $assigned['name'],
                'due_at' => $data['due_at'] ?? null,
                'estimated_hours' => $data['estimated_hours'] ?? null,
                'resources_needed' => $data['resources_needed'] ?? null,
                'budget_allocation' => $data['budget_allocation'] ?? 0,
                'status' => $data['status'] ?? EventTask::STATUS_NOT_STARTED,
                'blocked_reason' => $data['blocked_reason'] ?? null,
                'sort_order' => $data['sort_order'] ?? ((int) EventTask::where('event_id', $event->id)->max('sort_order') + 1),
                'created_by' => $actor->id,
            ]);

            if (! empty($data['dependency_ids']) && is_array($data['dependency_ids'])) {
                $this->syncDependencies($task, $data['dependency_ids']);
            }

            return $task;
        });

        $task->load(['dependencies', 'dependents', 'event']);

        if ($task->assigned_to_id && $task->assigned_to_type === 'user') {
            $this->notifyAssigned($task, 'event.task.assigned');
        }

        return $task;
    }

    public function updateTask(EventTask $task, User $actor, array $data): EventTask
    {
        $event = Event::findOrFail($task->event_id);
        $previousAssignee = [$task->assigned_to_type, $task->assigned_to_id];

        DB::transaction(function () use ($event, $task, $data) {
            $updates = [];

            foreach (['title', 'description', 'category', 'priority', 'due_at', 'estimated_hours', 'resources_needed', 'budget_allocation', 'sort_order'] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field];
                }
            }

            if (array_key_exists('assigned_to_type', $data) || array_key_exists('assigned_to_id', $data) || array_key_exists('assigned_to_name', $data)) {
                $assigned = $this->resolveAssignment($event, [
                    'assigned_to_type' => $data['assigned_to_type'] ?? $task->assigned_to_type,
                    'assigned_to_id' => $data['assigned_to_id'] ?? $task->assigned_to_id,
                    'assigned_to_name' => $data['assigned_to_name'] ?? $task->assigned_to_name,
                ]);
                $updates['assigned_to_type'] = $assigned['type'];
                $updates['assigned_to_id'] = $assigned['id'];
                $updates['assigned_to_name'] = $assigned['name'];
            }

            if (array_key_exists('due_at', $data)) {
                $updates['overdue_notified_at'] = null;
            }

            if ($updates !== []) {
                $task->update($updates);
            }

            if (array_key_exists('dependency_ids', $data) && is_array($data['dependency_ids'])) {
                $this->syncDependencies($task, $data['dependency_ids']);
            }

            if (! empty($data['status']) && $data['status'] !== $task->status) {
                $this->applyStatus($task, $actor, $data['status'], $data);
            }
        });

        $task->refresh()->load(['dependencies', 'dependents', 'event']);

        $assigneeChanged = $previousAssignee !== [$task->assigned_to_type, $task->assigned_to_id];
        $actorIsAssignee = $task->assigned_to_type === 'user' && $task->assigned_to_id === $actor->id;

        if ($assigneeChanged) {
            if ($task->assigned_to_id && $task->assigned_to_type === 'user') {
                $this->notifyAssigned($task, 'event.task.assigned');
            }
        } elseif (! $actorIsAssignee && $task->assigned_to_type === 'user' && $task->assigned_to_id) {
            $this->notifyAssigned($task, 'event.task.updated');
        }

        return $task;
    }

    public function updateStatus(EventTask $task, User $actor, string $status, array $data = []): EventTask
    {
        if (! in_array($status, EventTask::STATUSES, true)) {
            $this->fail('status', 'Invalid task status.');
        }

        DB::transaction(function () use ($task, $actor, $status, $data) {
            $this->applyStatus($task, $actor, $status, $data);
        });

        $task->refresh()->load(['dependencies', 'dependents', 'event']);

        return $task;
    }

    public function completeTask(EventTask $task, User $actor, array $data = []): EventTask
    {
        $updates = [];
        if (array_key_exists('evidence_path', $data)) {
            $updates['evidence_path'] = $data['evidence_path'];
        }
        if (array_key_exists('evidence_note', $data)) {
            $updates['evidence_note'] = $data['evidence_note'];
        }
        if ($updates !== []) {
            $task->update($updates);
        }

        return $this->updateStatus($task, $actor, EventTask::STATUS_COMPLETED, $data);
    }

    private function applyStatus(EventTask $task, User $actor, string $status, array $data = []): void
    {
        $event = Event::findOrFail($task->event_id);

        if (in_array($status, [EventTask::STATUS_IN_PROGRESS, EventTask::STATUS_COMPLETED], true)) {
            $blockedDeps = $task->dependencies()
                ->whereNotIn('event_tasks.status', [EventTask::STATUS_COMPLETED, EventTask::STATUS_CANCELLED])
                ->get();
            if ($blockedDeps->isNotEmpty()) {
                $reason = 'Waiting for dependency: '.$blockedDeps->pluck('title')->implode(', ');
                $task->update([
                    'status' => EventTask::STATUS_BLOCKED,
                    'blocked_reason' => $reason,
                ]);
                $this->notifyAssigned($task->fresh(), 'event.task.blocked', [
                    'blocked_reason' => $reason,
                    'message' => sprintf('Task "%s" is blocked by incomplete dependencies: %s', $task->title, $blockedDeps->pluck('title')->implode(', ')),
                ]);

                $this->fail('status', 'Task is blocked by incomplete dependencies: '.$blockedDeps->pluck('title')->implode(', '));
            }
        }

        $updates = ['status' => $status];

        if ($status === EventTask::STATUS_BLOCKED) {
            $reason = $data['blocked_reason'] ?? $task->blocked_reason ?? 'Task blocked';
            $updates['blocked_reason'] = $reason;
        } else {
            $updates['blocked_reason'] = null;
        }

        if ($status === EventTask::STATUS_COMPLETED) {
            $updates['completed_at'] = now();
            $updates['completed_by'] = $actor->id;
            if (array_key_exists('evidence_path', $data)) {
                $updates['evidence_path'] = $data['evidence_path'];
            }
            if (array_key_exists('evidence_note', $data)) {
                $updates['evidence_note'] = $data['evidence_note'];
            }
        } else {
            $updates['completed_at'] = null;
            $updates['completed_by'] = null;
        }

        $task->update($updates);
        $task->refresh();

        $message = sprintf('Task "%s" status changed to %s.', $task->title, $this->statusLabel($status));

        if ($status === EventTask::STATUS_BLOCKED) {
            $this->notifyAssigned($task, 'event.task.blocked', [
                'blocked_reason' => (string) $task->blocked_reason,
                'message' => $message,
            ]);
        } else {
            $this->notifyAssigned($task, 'event.task.updated', [
                'message' => $message,
            ]);
        }

        // When a dependency is completed, notify downstream task assignees that they are unblocked.
        if ($status === EventTask::STATUS_COMPLETED) {
            $dependents = $task->dependents()->with('dependencies')->get();
            foreach ($dependents as $dependent) {
                $stillBlocked = $dependent->dependencies()
                    ->whereNotIn('event_tasks.status', [EventTask::STATUS_COMPLETED, EventTask::STATUS_CANCELLED])
                    ->exists();
                if (! $stillBlocked && $dependent->assigned_to_type === 'user' && $dependent->assigned_to_id) {
                    $this->notifyAssigned($dependent, 'event.task.updated', [
                        'message' => sprintf('Dependency "%s" completed. Task "%s" is ready to proceed.', $task->title, $dependent->title),
                    ]);
                }
            }
        }
        unset($event);
    }

    private function resolveAssignment(Event $event, array $data): array
    {
        $type = $data['assigned_to_type'] ?? null;
        $id = $data['assigned_to_id'] ?? null;
        $name = $data['assigned_to_name'] ?? null;

        if ($type !== null && ! in_array($type, EventTask::ASSIGNEE_TYPES, true)) {
            $this->fail('assigned_to_type', 'Assignee type must be user, staff or volunteer.');
        }
        if ($id && ! $type) {
            $type = 'user';
        }

        if ($type === 'user' && $id) {
            $user = User::where('tenant_id', $event->tenant_id)->where('id', $id)->first();
            if (! $user) {
                $this->fail('assigned_to_id', 'Assigned user not found in this school.');
            }
            $name = $name ?: $user->name_en;
        }

        if ($id && ! $name && $type !== 'user') {
            $name = null;
        }

        return ['type' => $type, 'id' => $id, 'name' => $name];
    }

    public function addDependencies(EventTask $task, array $dependencyIds): EventTask
    {
        $current = EventTaskDependency::where('task_id', $task->id)->pluck('depends_on_task_id')->all();
        $merged = array_values(array_unique(array_merge($current, array_filter($dependencyIds))));
        $this->syncDependencies($task, $merged);

        return $task->fresh(['dependencies', 'dependents', 'event']);
    }

    public function removeDependency(EventTask $task, string $dependencyId): EventTask
    {
        EventTaskDependency::where('task_id', $task->id)
            ->where('depends_on_task_id', $dependencyId)
            ->delete();

        return $task->fresh(['dependencies', 'dependents', 'event']);
    }

    private function syncDependencies(EventTask $task, array $dependencyIds): void
    {
        $dependencyIds = array_values(array_unique(array_filter($dependencyIds)));

        if (in_array($task->id, $dependencyIds, true)) {
            $this->fail('dependency_ids', 'A task cannot depend on itself.');
        }

        $deps = EventTask::where('event_id', $task->event_id)->whereIn('id', $dependencyIds)->get();
        if ($deps->count() !== count($dependencyIds)) {
            $this->fail('dependency_ids', 'One or more dependency tasks were not found in this event.');
        }

        foreach ($deps as $dep) {
            if ($this->dependsTransitively($dep, $task->id)) {
                $this->fail('dependency_ids', 'Circular dependency detected between tasks.');
            }
        }

        EventTaskDependency::where('task_id', $task->id)->delete();
        foreach ($dependencyIds as $depId) {
            EventTaskDependency::create([
                'tenant_id' => $task->tenant_id,
                'task_id' => $task->id,
                'depends_on_task_id' => $depId,
            ]);
        }
    }

    private function dependsTransitively(EventTask $candidate, string $targetId, array $visited = []): bool
    {
        if ($candidate->id === $targetId) {
            return true;
        }
        if (isset($visited[$candidate->id])) {
            return false;
        }
        $visited[$candidate->id] = true;

        $depIds = EventTaskDependency::where('task_id', $candidate->id)->pluck('depends_on_task_id');
        foreach ($depIds as $depId) {
            $dep = EventTask::find($depId);
            if ($dep && $this->dependsTransitively($dep, $targetId, $visited)) {
                return true;
            }
        }

        return false;
    }

    public function deleteTask(EventTask $task): void
    {
        $task->delete();
    }

    public function teamDashboard(Event $event): array
    {
        $tasks = EventTask::where('event_id', $event->id)
            ->with(['dependencies', 'dependents'])
            ->orderBy('sort_order')
            ->get();

        $payloads = $tasks->map(fn (EventTask $task) => $this->payload($task))->values()->all();
        $summary = $this->summaryFromPayloads($payloads);

        $members = [];
        $openTotal = 0;
        foreach ($payloads as $task) {
            $key = $task['assigned_to_id'] ?: 'unassigned';
            $isOpen = ! in_array($task['status'], [EventTask::STATUS_COMPLETED, EventTask::STATUS_CANCELLED], true);
            if ($isOpen) {
                $openTotal++;
            }

            if (! isset($members[$key])) {
                $members[$key] = [
                    'assigned_to_type' => $task['assigned_to_type'],
                    'assigned_to_id' => $task['assigned_to_id'],
                    'member_name' => $task['assigned_to_name'] ?: 'Unassigned',
                    'total_tasks' => 0,
                    'completed' => 0,
                    'in_progress' => 0,
                    'not_started' => 0,
                    'blocked' => 0,
                    'cancelled' => 0,
                    'overdue' => 0,
                    'open_tasks' => 0,
                    'estimated_hours' => 0.0,
                    'tasks' => [],
                ];
            }

            $member = &$members[$key];
            $member['total_tasks']++;
            $member['estimated_hours'] += (float) ($task['estimated_hours'] ?? 0);
            if (isset($member[$task['status']])) {
                $member[$task['status']]++;
            }
            if ($task['is_overdue']) {
                $member['overdue']++;
            }
            if ($isOpen) {
                $member['open_tasks']++;
            }
            $member['tasks'][] = [
                'id' => $task['id'],
                'title' => $task['title'],
                'status' => $task['status'],
                'priority' => $task['priority'],
                'due_at' => $task['due_at'],
                'is_overdue' => $task['is_overdue'],
                'is_blocked_by_dependency' => $task['is_blocked_by_dependency'],
            ];
            unset($member);
        }

        foreach ($members as &$member) {
            $activeTotal = $member['total_tasks'] - $member['cancelled'];
            $member['progress_percent'] = $activeTotal > 0
                ? round(($member['completed'] / $activeTotal) * 100, 2)
                : 0.0;
            $member['workload_share_percent'] = $openTotal > 0
                ? round(($member['open_tasks'] / $openTotal) * 100, 2)
                : 0.0;
            $member['estimated_hours'] = round($member['estimated_hours'], 2);
        }
        unset($member);

        $memberList = array_values($members);
        usort($memberList, fn (array $a, array $b) => $b['open_tasks'] <=> $a['open_tasks']);

        $bottlenecks = [];
        foreach ($payloads as $task) {
            if ($task['status'] === EventTask::STATUS_BLOCKED
                || $task['is_blocked_by_dependency']
                || $task['is_overdue']) {
                $bottlenecks[] = [
                    'task_id' => $task['id'],
                    'title' => $task['title'],
                    'assignee' => $task['assigned_to_name'],
                    'status' => $task['status'],
                    'is_overdue' => $task['is_overdue'],
                    'blocked_by_dependency' => $task['is_blocked_by_dependency'],
                    'blocked_dependencies' => $task['blocked_by_dependencies'],
                    'blocked_reason' => $task['blocked_reason'],
                    'due_at' => $task['due_at'],
                    'overdue_days' => $task['overdue_days'],
                ];
            }
        }

        $shares = array_column($memberList, 'workload_share_percent');
        $spread = $shares === [] ? 0.0 : round(max($shares) - min($shares), 2);

        return [
            'event_id' => $event->id,
            'overall_progress_percent' => $summary['progress_percent'],
            'summary' => $summary,
            'members' => $memberList,
            'workload_balance' => [
                'member_count' => count($memberList),
                'open_task_total' => $openTotal,
                'highest_share_percent' => $shares !== [] ? max($shares) : 0.0,
                'lowest_share_percent' => $shares !== [] ? min($shares) : 0.0,
                'share_spread_percent' => $spread,
                'is_balanced' => count($memberList) <= 1 || $spread <= 30.0,
            ],
            'bottlenecks' => $bottlenecks,
            'bottleneck_count' => count($bottlenecks),
        ];
    }

    public function notifyOverdueTasks(?string $tenantId = null): array
    {
        $query = EventTask::whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->whereIn('status', [EventTask::STATUS_NOT_STARTED, EventTask::STATUS_IN_PROGRESS, EventTask::STATUS_BLOCKED])
            ->whereNull('overdue_notified_at')
            ->with('event');

        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $notified = [];
        foreach ($query->get() as $task) {
            $event = $task->event;
            if (! $event) {
                continue;
            }

            $delayDays = max(1, (int) ceil(max(0, now()->timestamp - $task->due_at->timestamp) / 86400));
            $this->notifyAssigned($task, 'event.task.overdue', [
                'overdue_days' => (string) $delayDays,
                'message' => sprintf('Task "%s" for event "%s" is overdue by %d day(s).', $task->title, $event->name_en, $delayDays),
            ]);

            $task->update(['overdue_notified_at' => now()]);
            $notified[] = [
                'task_id' => $task->id,
                'event_id' => $event->id,
                'overdue_days' => $delayDays,
            ];
        }

        return [
            'notified_count' => count($notified),
            'notified' => $notified,
        ];
    }

    private function notifyAssigned(EventTask $task, string $eventKey, array $extra = []): void
    {
        $task->loadMissing('event');
        $event = $task->event;
        if (! $event) {
            return;
        }

        $context = [];
        if ($task->assigned_to_type === 'user' && $task->assigned_to_id) {
            $context['user_ids'] = [$task->assigned_to_id];
        }

        $variables = [
            'task_name' => $task->title,
            'event_name' => $event->name_en,
            'event_code' => $event->code,
            'assigned_to' => $task->assigned_to_name ?? 'Team Member',
            'priority' => $this->priorityLabel($task->priority),
            'status' => $this->statusLabel($task->status),
            'due_date' => $task->due_at?->format('d M Y, h:i A') ?? 'Not set',
            'estimated_hours' => $task->estimated_hours !== null ? (string) (float) $task->estimated_hours : '0',
            'blocked_reason' => (string) ($task->blocked_reason ?? ''),
            'overdue_days' => (string) ($extra['overdue_days'] ?? '0'),
            'message' => (string) ($extra['message'] ?? sprintf('Task "%s" updated for event "%s".', $task->title, $event->name_en)),
        ];

        try {
            $this->notifications->trigger((string) $event->tenant_id, $eventKey, $variables, $context);
        } catch (\Throwable $e) {
            // Notification failure must not block task operations.
        }
    }

    public function payload(EventTask $task): array
    {
        $task->loadMissing(['dependencies', 'dependents']);

        $deps = $task->dependencies;
        $blockedDeps = $deps->filter(fn (EventTask $dep) => ! in_array($dep->status, [EventTask::STATUS_COMPLETED, EventTask::STATUS_CANCELLED], true));

        $overdueDays = 0;
        if ($task->isOverdue()) {
            $overdueDays = max(1, (int) ceil(max(0, now()->timestamp - $task->due_at->timestamp) / 86400));
        }

        return [
            'id' => $task->id,
            'event_id' => $task->event_id,
            'title' => $task->title,
            'description' => $task->description,
            'category' => $task->category,
            'category_label' => EventTask::CATEGORIES[$task->category] ?? $task->category,
            'priority' => $task->priority,
            'priority_label' => $this->priorityLabel($task->priority),
            'assigned_to_type' => $task->assigned_to_type,
            'assigned_to_id' => $task->assigned_to_id,
            'assigned_to_name' => $task->assigned_to_name,
            'due_at' => $task->due_at?->toIso8601String(),
            'estimated_hours' => $task->estimated_hours !== null ? (float) $task->estimated_hours : null,
            'resources_needed' => $task->resources_needed,
            'budget_allocation' => (float) $task->budget_allocation,
            'status' => $task->status,
            'status_label' => $this->statusLabel($task->status),
            'blocked_reason' => $task->blocked_reason,
            'completed_at' => $task->completed_at?->toIso8601String(),
            'completed_by' => $task->completed_by,
            'evidence_path' => $task->evidence_path,
            'evidence_note' => $task->evidence_note,
            'sort_order' => $task->sort_order,
            'is_overdue' => $task->isOverdue(),
            'overdue_days' => $overdueDays,
            'is_blocked_by_dependency' => $blockedDeps->isNotEmpty(),
            'blocked_by_dependencies' => $blockedDeps->map(fn (EventTask $dep) => [
                'id' => $dep->id,
                'title' => $dep->title,
                'status' => $dep->status,
            ])->values()->all(),
            'dependencies' => $deps->map(fn (EventTask $dep) => [
                'id' => $dep->id,
                'title' => $dep->title,
                'status' => $dep->status,
            ])->values()->all(),
            'dependents' => $task->dependents->map(fn (EventTask $dep) => [
                'id' => $dep->id,
                'title' => $dep->title,
                'status' => $dep->status,
            ])->values()->all(),
            'created_at' => $task->created_at?->toIso8601String(),
            'updated_at' => $task->updated_at?->toIso8601String(),
        ];
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            EventTask::STATUS_NOT_STARTED => 'Not Started',
            EventTask::STATUS_IN_PROGRESS => 'In Progress',
            EventTask::STATUS_COMPLETED => 'Completed',
            EventTask::STATUS_BLOCKED => 'Blocked',
            EventTask::STATUS_CANCELLED => 'Cancelled',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    private function priorityLabel(string $priority): string
    {
        return EventTask::PRIORITIES[$priority] ?? ucfirst($priority);
    }
}
