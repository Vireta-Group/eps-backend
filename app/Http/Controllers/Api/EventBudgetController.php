<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventBudgetRevision;
use App\Services\Event\EventBudgetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event budget planning: estimated budget categories & sub-items, contingency 5-10%, submit/review/negotiate/approve workflow, locked approved budget, mid-event revisions with history, category breakdown, available vs used and 90% over-budget warning.', weight: 115)]
class EventBudgetController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventBudgetService $budgets
    ) {
    }

    private function itemRules(bool $required = false): array
    {
        return [
            'items' => $required ? ['required', 'array', 'min:1'] : ['nullable', 'array'],
            'items.*.id' => ['nullable', 'uuid'],
            'items.*.category' => ['required', Rule::in(array_keys(EventBudgetService::DEFAULT_STRUCTURE))],
            'items.*.sub_item_name' => ['required', 'string', 'max:150'],
            'items.*.description' => ['nullable', 'string'],
            'items.*.estimated_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.approved_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.actual_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
            'items.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }

    private function budgetRules(): array
    {
        return array_merge([
            'title' => ['nullable', 'string', 'max:200'],
            'currency' => ['nullable', 'string', 'max:8'],
            'contingency_percent' => ['nullable', 'numeric', 'min:5', 'max:10'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'use_default_structure' => ['nullable', 'boolean'],
        ], $this->itemRules(false));
    }

    public function showBudget(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event budgets.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->budgets->showBudget($event),
        ]);
    }

    public function saveBudget(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event budgets.', 403);
        }

        $validated = $request->validate($this->budgetRules());

        try {
            $budget = $this->budgets->saveBudget($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event budget saved.',
            'data' => [
                'budget' => $budget,
                'overview' => $this->budgets->buildOverview($event, $budget),
            ],
        ]);
    }

    public function updateBudget(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to manage event budgets.', 403);
        }

        $validated = $request->validate($this->budgetRules());

        try {
            $budget = $this->budgets->saveBudget($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event budget updated.',
            'data' => [
                'budget' => $budget,
                'overview' => $this->budgets->buildOverview($event, $budget),
            ],
        ]);
    }

    public function submitBudget(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to submit event budgets.', 403);
        }

        try {
            $budget = $this->budgets->submitBudget($event, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event budget submitted for admin review.',
            'data' => $budget,
        ]);
    }

    public function reviewBudget(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->isEventAdmin($request->user())) {
            return $this->eventError('Only admin can review or negotiate event budgets.', 403);
        }

        $validated = $request->validate([
            'review_notes' => ['nullable', 'string', 'max:2000'],
            'comments' => ['nullable', 'string', 'max:2000'],
            'items' => ['nullable', 'array'],
            'items.*.id' => ['required', 'uuid'],
            'items.*.approved_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.estimated_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $budget = $this->budgets->reviewBudget($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event budget review updated.',
            'data' => [
                'budget' => $budget,
                'overview' => $this->budgets->buildOverview($event, $budget),
            ],
        ]);
    }

    public function approveBudget(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->isEventAdmin($request->user())) {
            return $this->eventError('Only admin can approve event budgets.', 403);
        }

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $budget = $this->budgets->approveBudget($event, $request->user(), $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event budget approved and locked.',
            'data' => [
                'budget' => $budget,
                'overview' => $this->budgets->buildOverview($event, $budget),
            ],
        ]);
    }

    public function rejectBudget(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->isEventAdmin($request->user())) {
            return $this->eventError('Only admin can reject event budgets.', 403);
        }

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $budget = $this->budgets->rejectBudget($event, $request->user(), $validated['rejection_reason']);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event budget rejected and returned for modification.',
            'data' => $budget,
        ]);
    }

    public function overview(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event budget overview.', 403);
        }

        try {
            $overview = $this->budgets->overview($event);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $overview,
        ]);
    }

    public function revisions(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event budget revisions.', 403);
        }

        try {
            $revisions = $this->budgets->revisions($event);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $revisions,
        ]);
    }

    public function storeRevision(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to request event budget revisions.', 403);
        }

        $validated = $request->validate(array_merge([
            'reason' => ['required', 'string', 'max:2000'],
            'change_summary' => ['nullable', 'string', 'max:2000'],
        ], $this->itemRules(true)));

        try {
            $revision = $this->budgets->requestRevision($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget revision requested for extra approval.',
            'data' => $revision,
        ], 201);
    }

    public function approveRevision(Request $request, Event $event, EventBudgetRevision $revision): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($revision->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->isEventAdmin($request->user())) {
            return $this->eventError('Only admin can approve budget revisions.', 403);
        }

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->budgets->approveRevision($event, $revision, $request->user(), $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget revision approved and applied.',
            'data' => $updated,
        ]);
    }

    public function rejectRevision(Request $request, Event $event, EventBudgetRevision $revision): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if ($revision->event_id !== $event->id) {
            abort(404);
        }

        if (! $this->isEventAdmin($request->user())) {
            return $this->eventError('Only admin can reject budget revisions.', 403);
        }

        $validated = $request->validate([
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->budgets->rejectRevision($event, $revision, $request->user(), $validated['comments'] ?? null);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Budget revision rejected.',
            'data' => $updated,
        ]);
    }
}
