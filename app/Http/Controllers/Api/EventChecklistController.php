<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventChecklist;
use App\Models\EventChecklistItem;
use App\Models\EventChecklistTemplate;
use App\Services\Event\EventChecklistService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event checklists: default pre-event, event-day and post-event checklists, responsible person assignment, completion tracking with overall %, incomplete item alerts, custom checklists and reusable templates.', weight: 115)]
class EventChecklistController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventChecklistService $checklists
    ) {
    }

    private function itemRules(bool $creating): array
    {
        return [
            'section' => ['nullable', 'string', 'max:120'],
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'responsible_person_id' => ['nullable', 'uuid'],
            'responsible_person_name' => ['nullable', 'string', 'max:150'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function checklistIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event checklists.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->checklists->listChecklists($event),
        ]);
    }

    public function checklistSummary(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event checklists.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->checklists->summary($event),
        ]);
    }

    public function checklistStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create event checklists.', 403);
        }

        $validated = $request->validate(array_merge([
            'title' => ['nullable', 'string', 'max:200'],
            'checklist_type' => ['nullable', Rule::in(EventChecklist::TYPES)],
            'description' => ['nullable', 'string'],
            'template_id' => ['nullable', 'uuid'],
            'items' => ['nullable', 'array'],
            'items.*.section' => ['nullable', 'string', 'max:120'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string'],
            'items.*.responsible_person_id' => ['nullable', 'uuid'],
            'items.*.responsible_person_name' => ['nullable', 'string', 'max:150'],
            'items.*.due_date' => ['nullable', 'date'],
            'items.*.notes' => ['nullable', 'string', 'max:2000'],
            'items.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ]));

        try {
            $checklist = $this->checklists->createChecklist($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist created.',
            'data' => $checklist,
        ], 201);
    }

    public function checklistUpdate(Request $request, Event $event, EventChecklist $checklist): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($checklist->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update event checklists.', 403);
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'checklist_type' => ['nullable', Rule::in(EventChecklist::TYPES)],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist updated.',
            'data' => $this->checklists->updateChecklist($checklist, $validated),
        ]);
    }

    public function checklistDelete(Request $request, Event $event, EventChecklist $checklist): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($checklist->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete event checklists.', 403);
        }

        $this->checklists->deleteChecklist($checklist);

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist deleted.',
        ]);
    }

    public function itemStore(Request $request, Event $event, EventChecklist $checklist): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($checklist->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage checklist items.', 403);
        }

        $validated = $request->validate($this->itemRules(true));

        try {
            $item = $this->checklists->addItem($checklist, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist item added.',
            'data' => $item,
        ], 201);
    }

    public function itemUpdate(Request $request, Event $event, EventChecklist $checklist, EventChecklistItem $item): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($checklist->event_id !== $event->id || $item->checklist_id !== $checklist->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage checklist items.', 403);
        }

        $validated = $request->validate(array_merge($this->itemRules(false), [
            'is_completed' => ['nullable', 'boolean'],
        ]));

        try {
            $updated = $this->checklists->updateItem($item, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist item updated.',
            'data' => $updated,
        ]);
    }

    public function itemToggle(Request $request, Event $event, EventChecklist $checklist, EventChecklistItem $item): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($checklist->event_id !== $event->id || $item->checklist_id !== $checklist->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage checklist items.', 403);
        }

        $validated = $request->validate([
            'is_completed' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = $this->checklists->toggleItem(
            $item,
            $request->user(),
            isset($validated['is_completed']) ? (bool) $validated['is_completed'] : null,
            $validated['notes'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'message' => $updated->is_completed ? 'Checklist item completed.' : 'Checklist item reopened.',
            'data' => $updated,
        ]);
    }

    public function itemDelete(Request $request, Event $event, EventChecklist $checklist, EventChecklistItem $item): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($checklist->event_id !== $event->id || $item->checklist_id !== $checklist->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage checklist items.', 403);
        }

        $this->checklists->deleteItem($item);

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist item deleted.',
        ]);
    }

    public function saveChecklistTemplate(Request $request, Event $event, EventChecklist $checklist): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($checklist->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to save checklist templates.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'checklist_type' => ['nullable', Rule::in(EventChecklist::TYPES)],
            'description' => ['nullable', 'string'],
        ]);

        try {
            $template = $this->checklists->saveAsTemplate($checklist, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist saved as template.',
            'data' => $template,
        ], 201);
    }

    public function applyChecklistTemplate(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create event checklists.', 403);
        }

        $validated = $request->validate([
            'template_id' => ['required', 'uuid'],
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
        ]);

        $exists = EventChecklistTemplate::where('tenant_id', $event->tenant_id)
            ->where('id', $validated['template_id'])
            ->exists();
        if (! $exists) {
            return $this->eventError('Checklist template not found.', 422, [
                'errors' => ['template_id' => ['Checklist template not found.']],
            ]);
        }

        try {
            $checklist = $this->checklists->createChecklist($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist created from template.',
            'data' => $checklist,
        ], 201);
    }

    public function sendIncompleteAlert(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to send checklist alerts.', 403);
        }

        $alerts = $this->checklists->notifyIncompleteForEvent($event, true);

        return response()->json([
            'status' => 'success',
            'message' => $alerts === [] ? 'No incomplete checklists found.' : 'Incomplete checklist alerts sent.',
            'data' => [
                'event_id' => $event->id,
                'alerted_checklists' => $alerts,
                'alert_count' => count($alerts),
            ],
        ]);
    }

    // ── Checklist Templates ──────────────────────────────────────────────

    public function templatesIndex(Request $request): JsonResponse
    {
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view checklist templates.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->checklists->listTemplates($request->user()->tenant_id),
        ]);
    }

    private function templateRules(bool $creating): array
    {
        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'],
            'checklist_type' => ['nullable', Rule::in(EventChecklist::TYPES)],
            'description' => ['nullable', 'string'],
            'items' => ['nullable', 'array'],
            'items.*.section' => ['nullable', 'string', 'max:120'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string'],
            'items.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function templatesStore(Request $request): JsonResponse
    {
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create checklist templates.', 403);
        }

        $validated = $request->validate($this->templateRules(true));

        try {
            $template = $this->checklists->createTemplate($request->user()->tenant_id, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist template created.',
            'data' => $template,
        ], 201);
    }

    public function templatesUpdate(Request $request, EventChecklistTemplate $template): JsonResponse
    {
        $this->ensureEventTenant($request, $template->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update checklist templates.', 403);
        }

        $validated = $request->validate($this->templateRules(false));

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist template updated.',
            'data' => $this->checklists->updateTemplate($template, $validated),
        ]);
    }

    public function templatesDelete(Request $request, EventChecklistTemplate $template): JsonResponse
    {
        $this->ensureEventTenant($request, $template->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete checklist templates.', 403);
        }

        $this->checklists->deleteTemplate($template);

        return response()->json([
            'status' => 'success',
            'message' => 'Checklist template deleted.',
        ]);
    }
}
