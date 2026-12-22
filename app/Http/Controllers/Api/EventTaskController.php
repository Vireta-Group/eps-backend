<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventTask;
use App\Services\Event\EventTaskService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event task assignment: task CRUD, pre/during/post categories, priorities, staff/volunteer assignment, due dates, estimated hours, dependencies with cycle check, statuses, evidence on completion, kanban/list/calendar views, assignee notifications, blocked dependency alerts, overdue reminders and team dashboard.', weight: 115)]
class EventTaskController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventTaskService $tasks
    ) {
    }

    private function filterRules(): array
    {
        return [
            'status' => ['nullable', Rule::in(EventTask::STATUSES)],
            'category' => ['nullable', Rule::in(array_keys(EventTask::CATEGORIES))],
            'priority' => ['nullable', Rule::in(array_keys(EventTask::PRIORITIES))],
            'assigned_to_id' => ['nullable', 'uuid'],
            'assigned_to_type' => ['nullable', Rule::in(EventTask::ASSIGNEE_TYPES)],
            'search' => ['nullable', 'string', 'max:150'],
        ];
    }

    private function taskRules(bool $creating): array
    {
        return [
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'category' => ['nullable', Rule::in(array_keys(EventTask::CATEGORIES))],
            'priority' => ['nullable', Rule::in(array_keys(EventTask::PRIORITIES))],
            'assigned_to_type' => ['nullable', Rule::in(EventTask::ASSIGNEE_TYPES)],
            'assigned_to_id' => ['nullable', 'uuid'],
            'assigned_to_name' => ['nullable', 'string', 'max:150'],
            'due_at' => ['nullable', 'date'],
            'estimated_hours' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'resources_needed' => ['nullable', 'string'],
            'budget_allocation' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in(EventTask::STATUSES)],
            'blocked_reason' => ['nullable', 'string', 'max:2000'],
            'evidence_path' => ['nullable', 'string', 'max:500'],
            'evidence_note' => ['nullable', 'string', 'max:2000'],
            'dependency_ids' => ['nullable', 'array'],
            'dependency_ids.*' => ['uuid'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function index(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event tasks.', 403);
        }

        $validated = $request->validate($this->filterRules());

        return response()->json([
            'status' => 'success',
            'data' => $this->tasks->board($event, 'list', $validated),
        ]);
    }

    public function board(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event tasks.', 403);
        }

        $validated = $request->validate(array_merge([
            'view' => ['nullable', Rule::in(['kanban', 'list', 'calendar'])],
        ], $this->filterRules()));

        $view = $validated['view'] ?? 'kanban';

        return response()->json([
            'status' => 'success',
            'data' => $this->tasks->board($event, $view, $validated),
        ]);
    }

    public function teamDashboard(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view the event team dashboard.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->tasks->teamDashboard($event),
        ]);
    }

    public function store(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create event tasks.', 403);
        }

        $validated = $request->validate($this->taskRules(true));

        try {
            $task = $this->tasks->createTask($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Task created.',
            'data' => $this->tasks->show($task),
        ], 201);
    }

    public function show(Request $request, Event $event, EventTask $task): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($task->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event tasks.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->tasks->show($task),
        ]);
    }

    public function update(Request $request, Event $event, EventTask $task): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($task->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update event tasks.', 403);
        }

        $validated = $request->validate($this->taskRules(false));

        try {
            $updated = $this->tasks->updateTask($task, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, [
                'errors' => $e->errors(),
                'data' => $this->tasks->show($task->fresh()),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Task updated.',
            'data' => $this->tasks->show($updated),
        ]);
    }

    public function destroy(Request $request, Event $event, EventTask $task): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($task->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete event tasks.', 403);
        }

        $this->tasks->deleteTask($task);

        return response()->json([
            'status' => 'success',
            'message' => 'Task deleted.',
        ]);
    }

    public function updateStatus(Request $request, Event $event, EventTask $task): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($task->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update event task status.', 403);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(EventTask::STATUSES)],
            'blocked_reason' => ['nullable', 'string', 'max:2000'],
            'evidence_path' => ['nullable', 'string', 'max:500'],
            'evidence_note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->tasks->updateStatus($task, $request->user(), $validated['status'], $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, [
                'errors' => $e->errors(),
                'data' => $this->tasks->show($task->fresh()),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Task status updated.',
            'data' => $this->tasks->show($updated),
        ]);
    }

    public function complete(Request $request, Event $event, EventTask $task): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($task->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to complete event tasks.', 403);
        }

        $validated = $request->validate([
            'evidence_path' => ['nullable', 'string', 'max:500'],
            'evidence_note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->tasks->completeTask($task, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, [
                'errors' => $e->errors(),
                'data' => $this->tasks->show($task->fresh()),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Task marked as completed.',
            'data' => $this->tasks->show($updated),
        ]);
    }

    public function addDependencies(Request $request, Event $event, EventTask $task): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($task->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage task dependencies.', 403);
        }

        $validated = $request->validate([
            'dependency_ids' => ['required', 'array', 'min:1'],
            'dependency_ids.*' => ['uuid'],
        ]);

        try {
            $updated = $this->tasks->addDependencies($task, $validated['dependency_ids']);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Task dependencies updated.',
            'data' => $this->tasks->show($updated),
        ]);
    }

    public function removeDependency(Request $request, Event $event, EventTask $task, EventTask $dependency): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($task->event_id !== $event->id || $dependency->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage task dependencies.', 403);
        }

        $updated = $this->tasks->removeDependency($task, $dependency->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Task dependency removed.',
            'data' => $this->tasks->show($updated),
        ]);
    }
}
