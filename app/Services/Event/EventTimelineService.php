<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventMilestone;
use App\Models\EventSchedule;
use App\Models\EventTask;
use App\Models\EventTaskDependency;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventTimelineService
{
    public const DEFAULT_MILESTONES = [
        ['milestone_type' => 'venue_booking_confirmed', 'title' => 'Venue Booking Confirmed'],
        ['milestone_type' => 'budget_approved', 'title' => 'Budget Approved'],
        ['milestone_type' => 'invitations_sent', 'title' => 'Invitations Sent'],
        ['milestone_type' => 'registration_closed', 'title' => 'Registration Closed'],
        ['milestone_type' => 'rehearsal_done', 'title' => 'Rehearsal Done'],
        ['milestone_type' => 'event_day', 'title' => 'Event Day'],
        ['milestone_type' => 'post_event_report_submitted', 'title' => 'Post-event Report Submitted'],
    ];

    /**
     * Doc example event day minute-by-minute schedule.
     */
    public const DEFAULT_SCHEDULE = [
        ['start_time' => '09:00', 'end_time' => '09:30', 'title' => 'Guest Arrival & Registration', 'mc_guide' => 'Welcome guests at the reception desk, guide them to their seats and complete registration.'],
        ['start_time' => '09:30', 'end_time' => '09:45', 'title' => 'Inaugural Ceremony Begins', 'mc_guide' => 'Announce the start of the program and invite the chief guest to the stage.'],
        ['start_time' => '09:45', 'end_time' => '09:50', 'title' => 'National Anthem', 'mc_guide' => 'Request everyone to stand respectfully for the national anthem.'],
        ['start_time' => '09:50', 'end_time' => '10:00', 'title' => "Principal's Speech", 'mc_guide' => 'Invite the honorable principal to deliver the welcome speech.'],
        ['start_time' => '10:00', 'end_time' => '10:15', 'title' => "Chief Guest's Speech", 'mc_guide' => 'Invite the chief guest to address the audience.'],
        ['start_time' => '10:15', 'end_time' => '12:00', 'title' => 'Program Starts', 'mc_guide' => 'Announce the start of the main program and introduce participants.'],
        ['start_time' => '12:00', 'end_time' => '13:00', 'title' => 'Lunch Break', 'mc_guide' => 'Announce the lunch break and guide guests to the dining area.'],
        ['start_time' => '13:00', 'end_time' => '15:00', 'title' => 'Afternoon Session', 'mc_guide' => 'Welcome everyone back and continue the program.'],
        ['start_time' => '15:00', 'end_time' => '15:30', 'title' => 'Prize Distribution', 'mc_guide' => 'Call the names of winners and invite the chief guest to hand over prizes.'],
        ['start_time' => '15:30', 'end_time' => '16:00', 'title' => 'Vote of Thanks', 'mc_guide' => 'Invite the organizer or principal to give the vote of thanks.'],
        ['start_time' => '16:00', 'end_time' => null, 'title' => 'Event Ends', 'mc_guide' => 'Thank the audience and announce the closing of the event.'],
    ];

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    // ── Milestones ───────────────────────────────────────────────────────

    public function seedDefaultMilestones(Event $event): Collection
    {
        if (EventMilestone::where('event_id', $event->id)->exists()) {
            return EventMilestone::where('event_id', $event->id)->orderBy('sequence')->get();
        }

        $created = collect();
        foreach (self::DEFAULT_MILESTONES as $index => $definition) {
            $created->push(EventMilestone::create([
                'tenant_id' => $event->tenant_id,
                'event_id' => $event->id,
                'title' => $definition['title'],
                'milestone_type' => $definition['milestone_type'],
                'target_date' => $definition['milestone_type'] === 'event_day' ? $event->start_at : null,
                'status' => EventMilestone::STATUS_PENDING,
                'sequence' => $index + 1,
                'created_by' => $event->created_by,
            ]));
        }

        return $created;
    }

    public function createMilestone(Event $event, User $user, array $data): EventMilestone
    {
        if (empty($data['title'])) {
            $this->fail('title', 'Milestone title is required.');
        }
        $this->validateMilestoneType($data['milestone_type'] ?? 'custom');
        $this->validateMilestoneDependency($event, $data['depends_on_id'] ?? null, null);

        $sequence = $data['sequence'] ?? ((int) EventMilestone::where('event_id', $event->id)->max('sequence') + 1);

        return EventMilestone::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'title' => $data['title'],
            'milestone_type' => $data['milestone_type'] ?? 'custom',
            'description' => $data['description'] ?? null,
            'target_date' => $data['target_date'] ?? null,
            'status' => $data['status'] ?? EventMilestone::STATUS_PENDING,
            'is_critical_path' => (bool) ($data['is_critical_path'] ?? false),
            'depends_on_id' => $data['depends_on_id'] ?? null,
            'sequence' => $sequence,
            'created_by' => $user->id,
        ]);
    }

    public function updateMilestone(EventMilestone $milestone, array $data): EventMilestone
    {
        $updates = [];

        if (array_key_exists('title', $data) && $data['title'] !== null) {
            $updates['title'] = $data['title'];
        }
        if (array_key_exists('milestone_type', $data) && $data['milestone_type'] !== null) {
            $this->validateMilestoneType($data['milestone_type']);
            $updates['milestone_type'] = $data['milestone_type'];
        }
        if (array_key_exists('description', $data)) {
            $updates['description'] = $data['description'];
        }
        if (array_key_exists('target_date', $data)) {
            $updates['target_date'] = $data['target_date'];
        }
        if (array_key_exists('depends_on_id', $data)) {
            $this->validateMilestoneDependency(
                Event::findOrFail($milestone->event_id),
                $data['depends_on_id'],
                $milestone->id
            );
            $updates['depends_on_id'] = $data['depends_on_id'];
        }
        if (array_key_exists('sequence', $data) && $data['sequence'] !== null) {
            $updates['sequence'] = $data['sequence'];
        }
        if (array_key_exists('is_critical_path', $data)) {
            $updates['is_critical_path'] = (bool) $data['is_critical_path'];
        }
        if (array_key_exists('status', $data)) {
            if (! in_array($data['status'], EventMilestone::STATUSES, true)) {
                $this->fail('status', 'Invalid milestone status.');
            }
            $updates['status'] = $data['status'];
            $updates['completed_at'] = $data['status'] === EventMilestone::STATUS_COMPLETED
                ? ($milestone->completed_at ?? now())
                : null;
        }

        $milestone->update($updates);

        return $milestone->fresh();
    }

    public function completeMilestone(EventMilestone $milestone, User $user, bool $completed = true): EventMilestone
    {
        $milestone->update([
            'status' => $completed ? EventMilestone::STATUS_COMPLETED : EventMilestone::STATUS_PENDING,
            'completed_at' => $completed ? now() : null,
        ]);

        return $milestone->fresh();
    }

    public function deleteMilestone(EventMilestone $milestone): void
    {
        $milestone->delete();
    }

    private function validateMilestoneType(string $type): void
    {
        if (! array_key_exists($type, EventMilestone::TYPES)) {
            $this->fail('milestone_type', 'Invalid milestone type.');
        }
    }

    private function validateMilestoneDependency(Event $event, ?string $dependsOnId, ?string $selfId): void
    {
        if (! $dependsOnId) {
            return;
        }
        if ($selfId && $dependsOnId === $selfId) {
            $this->fail('depends_on_id', 'A milestone cannot depend on itself.');
        }
        $exists = EventMilestone::where('event_id', $event->id)->where('id', $dependsOnId)->exists();
        if (! $exists) {
            $this->fail('depends_on_id', 'Dependency milestone not found in this event.');
        }
    }

    // ── Timeline / Gantt / Critical Path / Delay Impact ──────────────────

    public function timeline(Event $event): array
    {
        $milestones = EventMilestone::where('event_id', $event->id)
            ->orderBy('sequence')
            ->orderBy('target_date')
            ->get();
        $tasks = EventTask::where('event_id', $event->id)
            ->with(['dependencies', 'dependents'])
            ->orderBy('due_at')
            ->orderBy('sort_order')
            ->get();

        $criticalPath = $this->computeCriticalPath($event, $milestones, $tasks);
        $delayed = $this->computeDelayImpact($event, $milestones, $tasks);

        $gantt = [];
        foreach ($tasks as $task) {
            $start = $task->created_at ?? $event->start_at ?? now();
            $hours = (float) ($task->estimated_hours ?? 0);
            $end = $task->due_at
                ?? ($task->completed_at ?? $start->copy()->addHours($hours > 0 ? $hours : 4));
            if ($end->lessThan($start)) {
                $end = $start->copy()->addHours(1);
            }
            $gantt[] = [
                'type' => 'task',
                'id' => $task->id,
                'title' => $task->title,
                'start' => $start->toIso8601String(),
                'end' => $end->toIso8601String(),
                'status' => $task->status,
                'category' => $task->category,
                'priority' => $task->priority,
                'is_critical' => in_array($task->id, $criticalPath['task_ids'], true),
                'is_overdue' => $task->isOverdue(),
            ];
        }
        foreach ($milestones as $milestone) {
            if (! $milestone->target_date) {
                continue;
            }
            $gantt[] = [
                'type' => 'milestone',
                'id' => $milestone->id,
                'title' => $milestone->title,
                'start' => $milestone->target_date->toIso8601String(),
                'end' => $milestone->target_date->toIso8601String(),
                'status' => $milestone->status,
                'milestone_type' => $milestone->milestone_type,
                'is_critical' => $milestone->is_critical_path
                    || in_array($milestone->id, $criticalPath['milestone_ids'], true),
                'is_delayed' => $milestone->isDelayed(),
            ];
        }
        usort($gantt, fn (array $a, array $b) => strcmp($a['start'], $b['start']));

        return [
            'event' => [
                'id' => $event->id,
                'code' => $event->code,
                'name_en' => $event->name_en,
                'name_bn' => $event->name_bn,
                'start_at' => $event->start_at?->toIso8601String(),
                'end_at' => $event->end_at?->toIso8601String(),
                'status' => $event->status,
            ],
            'milestones' => $milestones->map(fn (EventMilestone $m) => $this->milestonePayload($m))->values()->all(),
            'tasks' => $tasks->map(fn (EventTask $task) => [
                'id' => $task->id,
                'title' => $task->title,
                'category' => $task->category,
                'priority' => $task->priority,
                'status' => $task->status,
                'assigned_to_id' => $task->assigned_to_id,
                'assigned_to_name' => $task->assigned_to_name,
                'due_at' => $task->due_at?->toIso8601String(),
                'estimated_hours' => $task->estimated_hours !== null ? (float) $task->estimated_hours : null,
                'dependencies' => $task->dependencies->map(fn (EventTask $dep) => [
                    'id' => $dep->id,
                    'title' => $dep->title,
                    'status' => $dep->status,
                ])->values()->all(),
                'dependents' => $task->dependents->pluck('id')->values()->all(),
                'is_critical' => in_array($task->id, $criticalPath['task_ids'], true),
                'is_overdue' => $task->isOverdue(),
            ])->values()->all(),
            'gantt' => $gantt,
            'critical_path' => $criticalPath,
            'delayed_impact' => $delayed,
        ];
    }

    private function milestonePayload(EventMilestone $milestone): array
    {
        $delayedDays = 0;
        if ($milestone->isDelayed()) {
            $delayedDays = (int) ceil(max(0, now()->timestamp - $milestone->target_date->timestamp) / 86400);
        }

        return [
            'id' => $milestone->id,
            'event_id' => $milestone->event_id,
            'title' => $milestone->title,
            'milestone_type' => $milestone->milestone_type,
            'description' => $milestone->description,
            'target_date' => $milestone->target_date?->toIso8601String(),
            'completed_at' => $milestone->completed_at?->toIso8601String(),
            'status' => $milestone->status,
            'is_critical_path' => (bool) $milestone->is_critical_path,
            'depends_on_id' => $milestone->depends_on_id,
            'sequence' => $milestone->sequence,
            'is_delayed' => $milestone->isDelayed(),
            'delayed_days' => $delayedDays,
        ];
    }

    /**
     * @param  Collection<int, EventMilestone>  $milestones
     * @param  Collection<int, EventTask>  $tasks
     */
    private function computeCriticalPath(Event $event, Collection $milestones, Collection $tasks): array
    {
        $taskMap = $tasks->keyBy('id');
        $depMap = [];
        foreach ($tasks as $task) {
            $depMap[$task->id] = $task->dependencies->pluck('id')->all();
        }

        $memo = [];
        $visiting = [];
        $resolve = function (string $id) use (&$resolve, &$memo, &$visiting, $taskMap, $depMap): array {
            if (isset($memo[$id])) {
                return $memo[$id];
            }
            if (isset($visiting[$id])) {
                return ['ids' => [$id], 'weight' => 0.0];
            }
            $visiting[$id] = true;

            $hours = (float) ($taskMap[$id]->estimated_hours ?? 0);
            $weight = $hours > 0 ? $hours : 4.0;
            $best = ['ids' => [$id], 'weight' => $weight];

            foreach ($depMap[$id] ?? [] as $depId) {
                if (! isset($taskMap[$depId]) || $depId === $id) {
                    continue;
                }
                $sub = $resolve($depId);
                if ($sub['weight'] + $weight > $best['weight']) {
                    $best = [
                        'ids' => array_merge($sub['ids'], [$id]),
                        'weight' => round($sub['weight'] + $weight, 2),
                    ];
                }
            }

            unset($visiting[$id]);

            return $memo[$id] = $best;
        };

        $longest = ['ids' => [], 'weight' => 0.0];
        foreach (array_keys($depMap) as $id) {
            $path = $resolve((string) $id);
            if ($path['weight'] > $longest['weight']) {
                $longest = $path;
            }
        }

        $taskIds = $longest['ids'];

        $milestoneIds = [];
        $milestonesSorted = $milestones->sortBy([
            ['sequence', 'asc'],
            ['target_date', 'asc'],
        ]);
        foreach ($milestonesSorted as $milestone) {
            if ($milestone->is_critical_path) {
                $milestoneIds[] = $milestone->id;
                continue;
            }
            if ($milestone->milestone_type === 'event_day' && $milestone->status !== EventMilestone::STATUS_COMPLETED) {
                $milestoneIds[] = $milestone->id;
                continue;
            }
            if ($milestone->status !== EventMilestone::STATUS_COMPLETED
                && $milestone->target_date
                && $event->start_at
                && $milestone->target_date->lessThanOrEqualTo($event->start_at)) {
                $milestoneIds[] = $milestone->id;
            }
        }
        $milestoneIds = array_values(array_unique($milestoneIds));

        $taskNodes = [];
        $totalHours = 0.0;
        foreach ($taskIds as $id) {
            $task = $taskMap[$id] ?? null;
            if (! $task) {
                continue;
            }
            $hours = (float) ($task->estimated_hours ?? 4);
            $totalHours += $hours;
            $taskNodes[] = [
                'type' => 'task',
                'id' => $task->id,
                'title' => $task->title,
                'status' => $task->status,
                'due_at' => $task->due_at?->toIso8601String(),
                'estimated_hours' => $hours,
            ];
        }

        $milestoneMap = $milestones->keyBy('id');
        $milestoneNodes = [];
        foreach ($milestoneIds as $id) {
            $milestone = $milestoneMap[$id] ?? null;
            if (! $milestone) {
                continue;
            }
            $milestoneNodes[] = [
                'type' => 'milestone',
                'id' => $milestone->id,
                'title' => $milestone->title,
                'status' => $milestone->status,
                'target_date' => $milestone->target_date?->toIso8601String(),
            ];
        }

        $dates = [];
        foreach ($taskNodes as $node) {
            if ($node['due_at']) {
                $dates[] = $node['due_at'];
            }
        }
        foreach ($milestoneNodes as $node) {
            if ($node['target_date']) {
                $dates[] = $node['target_date'];
            }
        }
        sort($dates);

        $hasDelay = false;
        foreach ($taskNodes as $node) {
            $task = $taskMap[$node['id']] ?? null;
            if ($task && $task->isOverdue()) {
                $hasDelay = true;
            }
        }
        foreach ($milestoneNodes as $node) {
            $milestone = $milestoneMap[$node['id']] ?? null;
            if ($milestone && $milestone->isDelayed()) {
                $hasDelay = true;
            }
        }

        return [
            'task_ids' => $taskIds,
            'milestone_ids' => $milestoneIds,
            'tasks' => $taskNodes,
            'milestones' => $milestoneNodes,
            'total_estimated_hours' => round($totalHours, 2),
            'critical_end_date' => $dates !== [] ? end($dates) : null,
            'has_delay' => $hasDelay,
        ];
    }

    /**
     * @param  Collection<int, EventMilestone>  $milestones
     * @param  Collection<int, EventTask>  $tasks
     */
    private function computeDelayImpact(Event $event, Collection $milestones, Collection $tasks): array
    {
        $taskMap = $tasks->keyBy('id');
        $impact = [];

        foreach ($tasks as $task) {
            if (! $task->isOverdue()) {
                continue;
            }
            $delayDays = (int) ceil(max(0, now()->timestamp - $task->due_at->timestamp) / 86400);
            $delayDays = max(1, $delayDays);

            $downstream = [];
            $visited = [$task->id => true];
            $queue = $task->dependents->all();
            while ($queue !== []) {
                /** @var EventTask $dependent */
                $dependent = array_shift($queue);
                if (isset($visited[$dependent->id])) {
                    continue;
                }
                $visited[$dependent->id] = true;
                $projected = $dependent->due_at?->copy()->addDays($delayDays);
                $downstream[] = [
                    'type' => 'task',
                    'id' => $dependent->id,
                    'title' => $dependent->title,
                    'status' => $dependent->status,
                    'original_due_at' => $dependent->due_at?->toIso8601String(),
                    'projected_due_at' => $projected?->toIso8601String(),
                    'impact_days' => $delayDays,
                ];
                foreach ($dependent->dependents as $next) {
                    if (! isset($visited[$next->id])) {
                        $queue[] = $next;
                    }
                }
            }

            $impact[] = [
                'type' => 'task',
                'id' => $task->id,
                'title' => $task->title,
                'status' => $task->status,
                'target_date' => $task->due_at?->toIso8601String(),
                'delay_days' => $delayDays,
                'downstream' => $downstream,
                'downstream_count' => count($downstream),
                'summary' => $downstream === []
                    ? 'No downstream tasks depend on this task.'
                    : sprintf('Delayed by %d day(s); %d downstream task(s) affected.', $delayDays, count($downstream)),
            ];
        }

        foreach ($milestones as $milestone) {
            if (! $milestone->isDelayed()) {
                continue;
            }
            $delayDays = max(1, (int) ceil(max(0, now()->timestamp - $milestone->target_date->timestamp) / 86400));

            $downstream = [];
            $visited = [$milestone->id => true];
            foreach ($milestones as $candidate) {
                if (isset($visited[$candidate->id]) || $candidate->status === EventMilestone::STATUS_COMPLETED) {
                    continue;
                }
                $isDependency = $candidate->depends_on_id === $milestone->id;
                $isLater = $candidate->sequence > $milestone->sequence
                    && $candidate->target_date
                    && $candidate->target_date->greaterThan($milestone->target_date);
                if (! $isDependency && ! $isLater) {
                    continue;
                }
                $visited[$candidate->id] = true;
                $projected = $candidate->target_date?->copy()->addDays($delayDays);
                $downstream[] = [
                    'type' => 'milestone',
                    'id' => $candidate->id,
                    'title' => $candidate->title,
                    'status' => $candidate->status,
                    'original_target_date' => $candidate->target_date?->toIso8601String(),
                    'projected_target_date' => $projected?->toIso8601String(),
                    'impact_days' => $delayDays,
                ];
            }

            $projectedEventDate = $event->start_at?->copy()->addDays($delayDays);

            $impact[] = [
                'type' => 'milestone',
                'id' => $milestone->id,
                'title' => $milestone->title,
                'status' => $milestone->status,
                'target_date' => $milestone->target_date?->toIso8601String(),
                'delay_days' => $delayDays,
                'downstream' => $downstream,
                'downstream_count' => count($downstream),
                'projected_event_start' => $projectedEventDate?->toIso8601String(),
                'summary' => sprintf('Milestone delayed by %d day(s); %d downstream milestone(s) affected.', $delayDays, count($downstream)),
            ];
        }

        return $impact;
    }

    public function delayImpact(Event $event, ?string $taskId = null, ?string $milestoneId = null): array
    {
        $milestones = EventMilestone::where('event_id', $event->id)->orderBy('sequence')->get();
        $tasks = EventTask::where('event_id', $event->id)->with(['dependencies', 'dependents'])->get();
        $all = $this->computeDelayImpact($event, $milestones, $tasks);

        if ($taskId) {
            return array_values(array_filter($all, fn (array $item) => $item['type'] === 'task' && $item['id'] === $taskId));
        }
        if ($milestoneId) {
            return array_values(array_filter($all, fn (array $item) => $item['type'] === 'milestone' && $item['id'] === $milestoneId));
        }

        return $all;
    }

    // ── Event Day Schedule ───────────────────────────────────────────────

    public function listSchedule(Event $event): array
    {
        $slots = EventSchedule::where('event_id', $event->id)
            ->orderBy('schedule_date')
            ->orderBy('sort_order')
            ->orderBy('start_time')
            ->get();

        return [
            'event_id' => $event->id,
            'slots' => $slots->map(fn (EventSchedule $slot) => $this->slotPayload($slot))->values()->all(),
            'total_slots' => $slots->count(),
            'last_updated_at' => $slots->max('updated_at'),
        ];
    }

    private function slotPayload(EventSchedule $slot): array
    {
        return [
            'id' => $slot->id,
            'schedule_date' => $slot->schedule_date?->toDateString(),
            'start_time' => $slot->start_time,
            'end_time' => $slot->end_time,
            'time_range' => $slot->end_time ? $slot->start_time.' - '.$slot->end_time : $slot->start_time,
            'title' => $slot->title,
            'description' => $slot->description,
            'mc_guide' => $slot->mc_guide,
            'location' => $slot->location,
            'responsible_person' => $slot->responsible_person,
            'duration_minutes' => $slot->duration_minutes,
            'sort_order' => $slot->sort_order,
            'updated_at' => $slot->updated_at?->toIso8601String(),
        ];
    }

    public function storeSlots(Event $event, User $user, array $data): Collection
    {
        $slots = isset($data['slots']) && is_array($data['slots']) ? $data['slots'] : [$data];

        return DB::transaction(function () use ($event, $user, $slots) {
            $order = (int) EventSchedule::where('event_id', $event->id)->max('sort_order');
            $created = collect();

            foreach ($slots as $slot) {
                if (empty($slot['title']) || empty($slot['start_time'])) {
                    $this->fail('slots', 'Each schedule slot requires a title and start time.');
                }
                $created->push($this->createSlot($event, $user, $slot, ++$order));
            }

            return $created;
        });
    }

    private function createSlot(Event $event, User $user, array $slot, int $order): EventSchedule
    {
        $start = $slot['start_time'];
        $end = $slot['end_time'] ?? null;

        return EventSchedule::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'schedule_date' => $slot['schedule_date'] ?? ($event->start_at?->toDateString()),
            'start_time' => $start,
            'end_time' => $end,
            'title' => $slot['title'],
            'description' => $slot['description'] ?? null,
            'mc_guide' => $slot['mc_guide'] ?? null,
            'location' => $slot['location'] ?? null,
            'responsible_person' => $slot['responsible_person'] ?? null,
            'duration_minutes' => $slot['duration_minutes'] ?? $this->durationMinutes($start, $end),
            'sort_order' => $slot['sort_order'] ?? $order,
            'updated_by' => $user->id,
        ]);
    }

    private function durationMinutes(string $start, ?string $end): ?int
    {
        if (! $end) {
            return null;
        }
        $startParts = array_map('intval', explode(':', $start));
        $endParts = array_map('intval', explode(':', $end));
        if (count($startParts) < 2 || count($endParts) < 2) {
            return null;
        }
        $diff = ($endParts[0] * 60 + $endParts[1]) - ($startParts[0] * 60 + $startParts[1]);
        if ($diff < 0) {
            $diff += 1440;
        }

        return $diff;
    }

    public function updateSlot(EventSchedule $slot, User $user, array $data): EventSchedule
    {
        $updates = [];
        foreach (['schedule_date', 'start_time', 'end_time', 'title', 'description', 'mc_guide', 'location', 'responsible_person', 'duration_minutes', 'sort_order'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (isset($data['start_time']) || array_key_exists('end_time', $data)) {
            $start = $data['start_time'] ?? $slot->start_time;
            $end = array_key_exists('end_time', $data) ? $data['end_time'] : $slot->end_time;
            if (! array_key_exists('duration_minutes', $data)) {
                $updates['duration_minutes'] = $this->durationMinutes($start, $end);
            }
        }
        $updates['updated_by'] = $user->id;

        $slot->update($updates);

        return $slot->fresh();
    }

    public function deleteSlot(EventSchedule $slot): void
    {
        $slot->delete();
    }

    public function reorderSchedule(Event $event, User $user, array $orderedIds): array
    {
        DB::transaction(function () use ($event, $user, $orderedIds) {
            foreach (array_values($orderedIds) as $index => $id) {
                EventSchedule::where('event_id', $event->id)
                    ->where('id', $id)
                    ->update(['sort_order' => $index + 1, 'updated_by' => $user->id]);
            }
        });

        return $this->listSchedule($event)['slots'];
    }

    public function seedDefaultSchedule(Event $event, User $user): array
    {
        $existing = EventSchedule::where('event_id', $event->id)->count();
        if ($existing > 0) {
            return [
                'created' => false,
                'message' => 'Event day schedule already has slots. Delete existing slots first or add manually.',
                'slots' => $this->listSchedule($event)['slots'],
            ];
        }

        DB::transaction(function () use ($event, $user) {
            foreach (self::DEFAULT_SCHEDULE as $index => $slot) {
                $this->createSlot($event, $user, $slot, $index + 1);
            }
        });

        return [
            'created' => true,
            'message' => 'Default event day schedule created.',
            'slots' => $this->listSchedule($event)['slots'],
        ];
    }

    // ── Printable Payloads ───────────────────────────────────────────────

    public function printTimeline(Event $event): array
    {
        $data = $this->timeline($event);
        $rows = '';

        foreach ($data['milestones'] as $milestone) {
            $rows .= '<tr><td>Milestone</td><td>'.e($milestone['title']).'</td><td>'.e($milestone['target_date'] ?? '-').'</td><td>'.e($milestone['status']).'</td><td>'.($milestone['is_critical_path'] ? 'Critical' : '-').'</td></tr>';
        }
        foreach ($data['tasks'] as $task) {
            $rows .= '<tr><td>Task</td><td>'.e($task['title']).'</td><td>'.e($task['due_at'] ?? '-').'</td><td>'.e($task['status']).'</td><td>'.($task['is_critical'] ? 'Critical' : '-').'</td></tr>';
        }

        $body = '<h1>'.e($event->name_en).'</h1>'
            .'<p><strong>Event Code:</strong> '.e($event->code).' | <strong>Start:</strong> '.e($event->start_at?->format('d M Y, h:i A') ?? '-').' | <strong>End:</strong> '.e($event->end_at?->format('d M Y, h:i A') ?? '-').'</p>'
            .'<table><thead><tr><th>Type</th><th>Title</th><th>Date</th><th>Status</th><th>Critical Path</th></tr></thead><tbody>'.$rows.'</tbody></table>';

        return [
            'event' => $data['event'],
            'milestones' => $data['milestones'],
            'tasks' => $data['tasks'],
            'gantt' => $data['gantt'],
            'critical_path' => $data['critical_path'],
            'delayed_impact' => $data['delayed_impact'],
            'generated_at' => now()->toIso8601String(),
            'print_html' => $this->wrapPrintDocument('Event Timeline - '.$event->name_en, $body),
        ];
    }

    public function printSchedule(Event $event, string $mode = 'full'): array
    {
        $schedule = $this->listSchedule($event);
        $slots = $schedule['slots'];

        $rows = '';
        foreach ($slots as $slot) {
            $rows .= '<tr>'
                .'<td>'.e($slot['time_range']).'</td>'
                .'<td>'.e($slot['title']).'</td>'
                .($mode === 'mc_guide'
                    ? '<td>'.e($slot['mc_guide'] ?? '-').'</td>'
                    : '<td>'.e($slot['mc_guide'] ?? '-').'</td><td>'.e($slot['location'] ?? '-').'</td><td>'.e($slot['responsible_person'] ?? '-').'</td>')
                .'</tr>';
        }

        $headers = $mode === 'mc_guide'
            ? '<tr><th>Time</th><th>Activity</th><th>MC / Anchor Guide</th></tr>'
            : '<tr><th>Time</th><th>Activity</th><th>MC / Anchor Guide</th><th>Location</th><th>Responsible</th></tr>';

        $venue = $event->venue_type === 'school'
            ? trim(($event->venue_room ?? 'School Premises').' '.($event->venue_name ?? ''))
            : trim(($event->venue_name ?? '').' '.($event->venue_address ?? ''));

        $body = '<h1>'.e($event->name_en).' - Event Day Schedule</h1>'
            .'<p><strong>Date:</strong> '.e($event->start_at?->format('d M Y') ?? '-').' | <strong>Venue:</strong> '.e($venue ?: '-').'</p>'
            .'<table><thead>'.$headers.'</thead><tbody>'.$rows.'</tbody></table>';

        return [
            'event' => [
                'id' => $event->id,
                'code' => $event->code,
                'name_en' => $event->name_en,
                'name_bn' => $event->name_bn,
                'start_at' => $event->start_at?->toIso8601String(),
                'end_at' => $event->end_at?->toIso8601String(),
                'venue_type' => $event->venue_type,
                'venue' => $venue,
            ],
            'mode' => $mode,
            'slots' => $slots,
            'mc_guide' => array_map(fn (array $slot) => [
                'time' => $slot['time_range'],
                'activity' => $slot['title'],
                'guide' => $slot['mc_guide'],
            ], $slots),
            'generated_at' => now()->toIso8601String(),
            'print_html' => $this->wrapPrintDocument(($mode === 'mc_guide' ? 'MC Guide - ' : 'Event Schedule - ').$event->name_en, $body),
        ];
    }

    private function wrapPrintDocument(string $title, string $body): string
    {
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.e($title).'</title>'
            .'<style>body{font-family:Arial,sans-serif;color:#1f2937;margin:24px;}h1{font-size:20px;margin-bottom:8px;}'
            .'table{width:100%;border-collapse:collapse;margin-top:16px;font-size:13px;}'
            .'th,td{border:1px solid #cbd5e1;padding:8px;text-align:left;vertical-align:top;}'
            .'th{background:#f1f5f9;}p{font-size:13px;}@media print{body{margin:0;}}</style></head><body>'
            .$body.'</body></html>';
    }
}
