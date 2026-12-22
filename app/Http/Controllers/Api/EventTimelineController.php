<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventMilestone;
use App\Models\EventSchedule;
use App\Services\Event\EventTimelineService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event timeline & schedule: milestones (venue booking confirmed, budget approved, invitations sent, registration closed, rehearsal done, event day, post-event report), Gantt data, critical path, downstream delay impact, printable timeline, event day minute-by-minute schedule with MC guide, printable schedule and real-time updates.', weight: 115)]
class EventTimelineController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventTimelineService $timeline
    ) {
    }

    public function timeline(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event timeline.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->timeline->timeline($event),
        ]);
    }

    public function printTimeline(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to print event timeline.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->timeline->printTimeline($event),
        ]);
    }

    public function delayImpact(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view delay impact.', 403);
        }

        $validated = $request->validate([
            'task_id' => ['nullable', 'uuid'],
            'milestone_id' => ['nullable', 'uuid'],
        ]);

        if (! empty($validated['task_id'])) {
            $exists = $event->tasks()->where('id', $validated['task_id'])->exists();
            if (! $exists) {
                return $this->eventError('Task not found in this event.', 404);
            }
        }
        if (! empty($validated['milestone_id'])) {
            $exists = $event->milestones()->where('id', $validated['milestone_id'])->exists();
            if (! $exists) {
                return $this->eventError('Milestone not found in this event.', 404);
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->timeline->delayImpact(
                $event,
                $validated['task_id'] ?? null,
                $validated['milestone_id'] ?? null
            ),
        ]);
    }

    public function indexMilestones(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event milestones.', 403);
        }

        $data = $this->timeline->timeline($event);

        return response()->json([
            'status' => 'success',
            'data' => $data['milestones'],
        ]);
    }

    private function milestoneRules(bool $creating): array
    {
        return [
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'],
            'milestone_type' => ['nullable', Rule::in(array_keys(EventMilestone::TYPES))],
            'description' => ['nullable', 'string'],
            'target_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(EventMilestone::STATUSES)],
            'is_critical_path' => ['nullable', 'boolean'],
            'depends_on_id' => ['nullable', 'uuid'],
            'sequence' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function storeMilestone(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event milestones.', 403);
        }

        $validated = $request->validate($this->milestoneRules(true));

        try {
            $milestone = $this->timeline->createMilestone($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Milestone created.',
            'data' => $milestone,
        ], 201);
    }

    public function updateMilestone(Request $request, Event $event, EventMilestone $milestone): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($milestone->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event milestones.', 403);
        }

        $validated = $request->validate($this->milestoneRules(false));

        try {
            $updated = $this->timeline->updateMilestone($milestone, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Milestone updated.',
            'data' => $updated,
        ]);
    }

    public function deleteMilestone(Request $request, Event $event, EventMilestone $milestone): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($milestone->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event milestones.', 403);
        }

        $this->timeline->deleteMilestone($milestone);

        return response()->json([
            'status' => 'success',
            'message' => 'Milestone deleted.',
        ]);
    }

    public function completeMilestone(Request $request, Event $event, EventMilestone $milestone): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($milestone->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event milestones.', 403);
        }

        $validated = $request->validate([
            'completed' => ['nullable', 'boolean'],
        ]);

        $updated = $this->timeline->completeMilestone(
            $milestone,
            $request->user(),
            $validated['completed'] ?? true
        );

        return response()->json([
            'status' => 'success',
            'message' => ($validated['completed'] ?? true) ? 'Milestone marked as completed.' : 'Milestone reopened.',
            'data' => $updated,
        ]);
    }

    // ── Event Day Schedule ───────────────────────────────────────────────

    public function scheduleIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event schedule.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->timeline->listSchedule($event),
        ]);
    }

    private function slotFieldRules(): array
    {
        return [
            'schedule_date' => ['nullable', 'date'],
            'start_time' => ['required', 'regex:/^\d{2}:\d{2}$/'],
            'end_time' => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'mc_guide' => ['nullable', 'string'],
            'location' => ['nullable', 'string', 'max:150'],
            'responsible_person' => ['nullable', 'string', 'max:150'],
            'duration_minutes' => ['nullable', 'integer', 'min:0'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function scheduleStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event schedule.', 403);
        }

        if ($request->has('slots')) {
            $rules = ['slots' => ['required', 'array', 'min:1']];
            foreach ($this->slotFieldRules() as $field => $fieldRules) {
                $rules['slots.*.'.$field] = $fieldRules;
            }
            $validated = $request->validate($rules);
            $slots = $validated['slots'];
        } else {
            $slots = [$request->validate($this->slotFieldRules())];
        }

        try {
            $created = $this->timeline->storeSlots($event, $request->user(), ['slots' => $slots]);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Schedule slots saved.',
            'data' => [
                'created_count' => $created->count(),
                'schedule' => $this->timeline->listSchedule($event),
            ],
        ], 201);
    }

    public function seedDefaultSchedule(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event schedule.', 403);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Default event day schedule processed.',
            'data' => $this->timeline->seedDefaultSchedule($event, $request->user()),
        ]);
    }

    public function scheduleReorder(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event schedule.', 403);
        }

        $validated = $request->validate([
            'ordered_ids' => ['required', 'array', 'min:1'],
            'ordered_ids.*' => ['uuid'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Schedule order updated.',
            'data' => $this->timeline->reorderSchedule($event, $request->user(), $validated['ordered_ids']),
        ]);
    }

    public function printSchedule(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to print event schedule.', 403);
        }

        $validated = $request->validate([
            'mode' => ['nullable', Rule::in(['full', 'mc_guide'])],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->timeline->printSchedule($event, $validated['mode'] ?? 'full'),
        ]);
    }

    public function scheduleUpdate(Request $request, Event $event, EventSchedule $slot): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($slot->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event schedule.', 403);
        }

        $rules = $this->slotFieldRules();
        $rules['title'] = ['sometimes', 'string', 'max:200'];
        $rules['start_time'] = ['sometimes', 'regex:/^\d{2}:\d{2}$/'];
        $validated = $request->validate($rules);

        $updated = $this->timeline->updateSlot($slot, $request->user(), $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Schedule slot updated.',
            'data' => $updated,
        ]);
    }

    public function scheduleDelete(Request $request, Event $event, EventSchedule $slot): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($slot->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event schedule.', 403);
        }

        $this->timeline->deleteSlot($slot);

        return response()->json([
            'status' => 'success',
            'message' => 'Schedule slot deleted.',
        ]);
    }
}
